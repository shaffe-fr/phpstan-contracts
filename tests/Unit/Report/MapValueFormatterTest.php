<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Report;

use PhpstanContracts\Report\CounterexampleFormatter;
use PhpstanContracts\Report\ValueFormatter;
use PhpstanContracts\Smt\SExpr;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\ProbePlanner;
use PHPUnit\Framework\TestCase;

final class MapValueFormatterTest extends TestCase
{
    private ValueFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new ValueFormatter();
    }

    /**
     * @param list<string|list<mixed>> $keys
     * @param list<string|list<mixed>> $values
     * @return array<string, string|list<mixed>>
     */
    private static function probes(Sort $sort, string $term, array $keys, array $values): array
    {
        $probes = [];
        foreach ($keys as $index => $key) {
            $keyTerm = sprintf('(select (%s_keys %s) %d)', $sort->smt, $term, $index);
            $probes[$keyTerm] = $key;
            $probes[sprintf('(select (%s_vals %s) %s)', $sort->smt, $term, $keyTerm)] = $values[$index];
        }

        return $probes;
    }

    public function testAMapIsPrintedAsThePhpLiteralInInsertionOrder(): void
    {
        $sort = Sort::map(Sort::string(), Sort::float());
        $raw = SExpr::parse('(mk_Map_S_Float64 2 a b c)')[0];
        $probes = self::probes($sort, 'm@1', ['"kg"', '"g"'], [
            SExpr::parse('(fp #b0 #x3ff #x0000000000000)')[0],
            SExpr::parse('(fp #b0 #x3f5 #x0624dd2f1a9fc)')[0],
        ]);

        self::assertSame("['kg' => 1.0, 'g' => 0.001]", $this->formatter->format($sort, $raw, 'm@1', $probes));
    }

    public function testAnIntKeyedMapPrintsItsKeysAsInts(): void
    {
        $sort = Sort::map(Sort::int(), Sort::string());
        $raw = SExpr::parse('(mk_Map_I_String 2 a b c)')[0];
        $probes = self::probes($sort, 'm@1', ['5', ['-', '1']], ['"a"', '"b"']);

        self::assertSame("[5 => 'a', -1 => 'b']", $this->formatter->format($sort, $raw, 'm@1', $probes));
    }

    public function testAStringKeyThatPhpTurnsIntoAnIntIsPrintedAsTheIntPhpHolds(): void
    {
        $sort = Sort::map(Sort::string(), Sort::int());
        $raw = SExpr::parse('(mk_Map_S_Int 5 a b c)')[0];
        $probes = self::probes($sort, 'm@1', ['"1"', '"01"', '"-0"', '"-5"', '"9223372036854775808"'], ['1', '2', '3', '4', '5']);

        self::assertSame("[1 => 1, '01' => 2, '-0' => 3, -5 => 4, '9223372036854775808' => 5]", $this->formatter->format($sort, $raw, 'm@1', $probes));
    }

    public function testAKeyWithBytesOutsidePrintableAsciiUsesTheDoubleQuotedForm(): void
    {
        $sort = Sort::map(Sort::string(), Sort::int());
        $raw = SExpr::parse('(mk_Map_S_Int 1 a b c)')[0];
        $probes = self::probes($sort, 'm@1', ['"\u{0}$"'], ['0']);

        self::assertSame('["\x00\$" => 0]', $this->formatter->format($sort, $raw, 'm@1', $probes));
    }

    public function testValuesAreFormattedByTheirOwnSort(): void
    {
        $sort = Sort::map(Sort::string(), Sort::nullable(Sort::int()));
        $raw = SExpr::parse('(mk_Map_S_Opt_Int 2 a b c)')[0];
        $probes = self::probes($sort, 'm@1', ['"a"', '"b"'], [SExpr::parse('(some_Opt_Int (- 3))')[0], 'none_Opt_Int']);

        self::assertSame("['a' => -3, 'b' => null]", $this->formatter->format($sort, $raw, 'm@1', $probes));
    }

    public function testAnEmptyMapAndAMapWithoutProbes(): void
    {
        $sort = Sort::map(Sort::string(), Sort::int());
        $empty = SExpr::parse('(mk_Map_S_Int 0 a b c)')[0];
        $two = SExpr::parse('(mk_Map_S_Int 2 a b c)')[0];

        self::assertSame('[]', $this->formatter->format($sort, $empty, 'm@1', []));
        self::assertSame('[]', $this->formatter->format($sort, $empty));
        self::assertSame('[any => any, any => any]', $this->formatter->format($sort, $two, 'm@1', []));
        self::assertSame('array<string, int>', $this->formatter->format($sort, $two));
    }

    public function testAMapInsideANullableIsPrintedOrIsNull(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $nullable = Sort::nullable($map);
        $raw = SExpr::parse('(some_Opt_Map_S_Int (mk_Map_S_Int 1 a b c))')[0];
        $probes = self::probes($map, '(val_Opt_Map_S_Int m@1)', ['"a"'], ['7']);

        self::assertSame("['a' => 7]", $this->formatter->format($nullable, $raw, 'm@1', $probes));
        self::assertSame('null', $this->formatter->format($nullable, 'none_Opt_Map_S_Int', 'm@1', []));
    }

    public function testAMapLongerThanTheProbesIsDescribedInsteadOfPrintedAndTheFormatterRecognisesIt(): void
    {
        $sort = Sort::map(Sort::string(), Sort::int());
        $raw = SExpr::parse('(mk_Map_S_Int 28224 a b c)')[0];
        $keys = [];
        $values = [];
        for ($index = 0; $index < ProbePlanner::MAX_ELEMENTS; ++$index) {
            $keys[] = sprintf('"k%d"', $index);
            $values[] = '1';
        }
        $text = $this->formatter->format($sort, $raw, 'm@1', self::probes($sort, 'm@1', $keys, $values));

        self::assertStringStartsWith("an array of 28224 entries starting with ['k0' => 1, 'k1' => 1, ", $text);
        self::assertStringEndsWith("'k9' => 1]", $text);
        self::assertTrue((new CounterexampleFormatter($this->formatter))->isTruncated($text));
        self::assertFalse((new CounterexampleFormatter($this->formatter))->isTruncated("['a' => 1]"));
    }

    public function testAMapInputIsPrintedInACounterexample(): void
    {
        $sort = Sort::map(Sort::string(), Sort::int());
        $encoding = new Encoding();
        $encoding->declareInput('rates', $sort);
        $values = [
            'rates@1' => SExpr::parse('(mk_Map_S_Int 1 a b c)')[0],
            '(select (Map_S_Int_keys rates@1) 0)' => '"oz"',
            '(select (Map_S_Int_vals rates@1) (select (Map_S_Int_keys rates@1) 0))' => '3',
        ];

        self::assertSame("\$rates = ['oz' => 3]", (new CounterexampleFormatter($this->formatter))->format($encoding, $values, false));
    }
}
