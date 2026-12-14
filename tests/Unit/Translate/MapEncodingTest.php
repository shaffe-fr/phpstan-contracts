<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use LogicException;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Translate\DomainBuilder;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\EnsuresCheck;
use PhpstanContracts\Translate\MapKeys;
use PhpstanContracts\Translate\ProbePlanner;
use PhpstanContracts\Translate\VarSpec;
use PHPUnit\Framework\TestCase;

final class MapEncodingTest extends TestCase
{
    private const POSITIONS = '(forall ((k!0 Int)) (! (or (not (and (<= 0 k!0) (< k!0 (Map_S_Int_len m@1)))) %s) :pattern ((select (Map_S_Int_keys m@1) k!0))))';

    private static function stringMap(): Sort
    {
        return Sort::map(Sort::string(), Sort::int());
    }

    private static function inputSpec(bool $nonEmpty = false): VarSpec
    {
        return new VarSpec(
            self::stringMap(),
            nonEmpty: $nonEmpty,
            element: new VarSpec(Sort::int(), 0, 100),
            key: new VarSpec(Sort::string(), nonEmpty: true),
        );
    }

    public function testTheDatatypeHoldsTheCountTheKeysTheirPositionsAndTheValues(): void
    {
        $encoding = new Encoding();
        $encoding->registerSort(self::stringMap());
        $encoding->registerSort(Sort::map(Sort::int(), Sort::nullable(Sort::float())));

        self::assertSame([
            '(declare-datatypes ((Map_S_Int 0)) (((mk_Map_S_Int (Map_S_Int_len Int) (Map_S_Int_keys (Array Int String)) (Map_S_Int_pos (Array String Int)) (Map_S_Int_vals (Array String Int))))))',
            '(declare-datatypes ((Opt_Float64 0)) (((none_Opt_Float64) (some_Opt_Float64 (val_Opt_Float64 Float64)))))',
            '(declare-datatypes ((Map_I_Opt_Float64 0)) (((mk_Map_I_Opt_Float64 (Map_I_Opt_Float64_len Int) (Map_I_Opt_Float64_keys (Array Int Int)) (Map_I_Opt_Float64_pos (Array Int Int)) (Map_I_Opt_Float64_vals (Array Int Opt_Float64))))))',
        ], (new ScriptRenderer())->declarations($encoding));
    }

    public function testTheValueSortIsDeclaredBeforeTheMap(): void
    {
        $encoding = new Encoding();
        $encoding->registerSort(Sort::map(Sort::string(), Sort::nullable(Sort::int())));
        $encoding->registerSort(Sort::map(Sort::string(), Sort::nullable(Sort::int())));

        self::assertSame(['Opt_Int', 'Map_S_Opt_Int'], array_map(static fn (Sort $sort): string => $sort->smt, $encoding->datatypes()));
    }

    public function testAMapInputHasABoundedCountAndEveryEntryIsInTheDomainOfItsKeyAndValue(): void
    {
        $domain = (new DomainBuilder())->constraint(self::inputSpec(true), Smt::symbol('m@1', self::stringMap()), true)->smt;

        self::assertStringStartsWith('(and (and (>= (Map_S_Int_len m@1) 0) (<= (Map_S_Int_len m@1) 1073741824)) (>= (Map_S_Int_len m@1) 1) ', $domain);
        self::assertStringContainsString(sprintf(
            self::POSITIONS,
            '(and (= (select (Map_S_Int_pos m@1) (select (Map_S_Int_keys m@1) k!0)) k!0) (> (str.len (select (Map_S_Int_keys m@1) k!0)) 0) (and (>= (select (Map_S_Int_vals m@1) (select (Map_S_Int_keys m@1) k!0)) 0) (<= (select (Map_S_Int_vals m@1) (select (Map_S_Int_keys m@1) k!0)) 100)))',
        ), $domain);
    }

    public function testTheKeysAMapInputPrintsAreBytesWhichNoQuantifierSays(): void
    {
        $domain = (new DomainBuilder())->constraint(self::inputSpec(), Smt::symbol('m@1', self::stringMap()), true)->smt;

        for ($index = 0; $index < ProbePlanner::MAX_ELEMENTS; ++$index) {
            self::assertStringContainsString(sprintf('(or (not (< %1$d (Map_S_Int_len m@1))) (str.in_re (select (Map_S_Int_keys m@1) %1$d) (re.* (re.range "\u{0}" "\u{ff}"))))', $index), $domain);
        }
        // The quantified part has no byte constraint on the keys: that is what Z3 does not decide.
        $quantified = substr($domain, (int) strpos($domain, '(forall'), (int) strpos($domain, ':pattern'));
        self::assertStringNotContainsString('re.range', $quantified);
    }

    public function testAnIntKeyedMapNeedsNoByteConstraint(): void
    {
        $map = Sort::map(Sort::int(), Sort::int());
        $spec = new VarSpec($map, element: new VarSpec(Sort::int(), 0, 10), key: new VarSpec(Sort::int(), 1, 5));
        $domain = (new DomainBuilder())->constraint($spec, Smt::symbol('m@1', $map), true)->smt;

        self::assertStringNotContainsString('str.in_re', $domain);
        self::assertStringContainsString('(and (>= (select (Map_I_Int_keys m@1) k!0) 1) (<= (select (Map_I_Int_keys m@1) k!0) 5))', $domain);
    }

    public function testAMapResultOnlyChecksWhatItsTypeStates(): void
    {
        $term = Smt::symbol('m@1', self::stringMap());
        $domains = new DomainBuilder();

        self::assertSame(
            sprintf('(and (>= (Map_S_Int_len m@1) 1) ' . self::POSITIONS . ')', '(and (> (str.len (select (Map_S_Int_keys m@1) k!0)) 0) (and (>= (select (Map_S_Int_vals m@1) (select (Map_S_Int_keys m@1) k!0)) 0) (<= (select (Map_S_Int_vals m@1) (select (Map_S_Int_keys m@1) k!0)) 100)))'),
            $domains->constraint(self::inputSpec(true), $term, false)->smt,
        );
        $unconstrained = new VarSpec(self::stringMap(), element: new VarSpec(Sort::int()), key: new VarSpec(Sort::string()));
        self::assertTrue($domains->constraint($unconstrained, $term, false)->isTrue(), 'a map of plain ints and strings has nothing to check');
    }

    public function testAKeyDomainReadsLiteralAlternativesAndAccessoryFacts(): void
    {
        $key = Smt::symbol('k', Sort::string());
        $domains = new DomainBuilder();
        $literals = new VarSpec(Sort::string(), alternatives: [
            new VarSpec(Sort::string(), constant: 'kg'),
            new VarSpec(Sort::string(), constant: 'g'),
        ]);

        self::assertSame('(or (= k "kg") (= k "g"))', $domains->keyConstraint($literals, $key, true)->smt);
        self::assertSame(
            '(not (php_int_like k))',
            $domains->keyConstraint(new VarSpec(Sort::string(), facts: [\PhpstanContracts\Translate\StringFact::NonDecimalInt]), $key, true)->smt,
        );
        self::assertTrue($domains->keyConstraint(new VarSpec(Sort::string()), $key, true)->isTrue(), 'no byte constraint on a key');
    }

    public function testAnIntKeyDomainIsTheSixtyFourBitRange(): void
    {
        self::assertSame(
            '(and (>= k (- 9223372036854775808)) (<= k 9223372036854775807))',
            (new DomainBuilder())->keyConstraint(new VarSpec(Sort::int()), Smt::symbol('k', Sort::int()), true)->smt,
        );
    }

    public function testEachMapIsPairedWithEachKeyOnceWhateverTheOrderTheyAreRegisteredIn(): void
    {
        $keys = new MapKeys(new DomainBuilder());
        $first = Smt::symbol('a', self::stringMap());
        $second = Smt::symbol('b', self::stringMap());
        $key = Smt::symbol('k', Sort::string());
        $other = Smt::symbol('j', Sort::string());

        self::assertSame([], $keys->addMap($first));
        self::assertCount(1, $keys->addKey($key));
        self::assertCount(1, $keys->addMap($second), 'the new map is linked to the key already known');
        self::assertCount(2, $keys->addKey($other), 'the new key is linked to both maps');
        self::assertSame([], $keys->addKey($key), 'a key is registered once');
        self::assertSame([], $keys->addMap($first), 'a map is registered once');
    }

    public function testAKeyIsOnlyPairedWithMapsOfTheSameKeySort(): void
    {
        $keys = new MapKeys(new DomainBuilder());
        $keys->addMap(Smt::symbol('s', self::stringMap()));
        $keys->addMap(Smt::symbol('i', Sort::map(Sort::int(), Sort::int())));

        self::assertCount(1, $keys->addKey(Smt::symbol('k', Sort::string())));
        self::assertCount(1, $keys->addKey(Smt::symbol('n', Sort::int())));
        self::assertSame('"1"', Smt::stringLiteral('1')->smt);
        self::assertCount(1, $keys->addKey(Smt::stringLiteral('1')), 'the string "1" and the int 1 are different terms of different sorts');
        self::assertCount(1, $keys->addKey(Smt::int(1)));
    }

    public function testAKeyInstanceSaysThatAPresentKeySitsAtAPositionBelowTheCountThatHoldsIt(): void
    {
        $keys = new MapKeys(new DomainBuilder());
        $keys->addMap(Smt::symbol('m', self::stringMap()));

        self::assertSame(
            ['(or (not (>= (select (Map_S_Int_pos m) k) 0)) (and (< (select (Map_S_Int_pos m) k) (Map_S_Int_len m)) (= (select (Map_S_Int_keys m) (select (Map_S_Int_pos m) k)) k)))'],
            array_map(static fn ($term): string => $term->smt, $keys->addKey(Smt::symbol('k', Sort::string()))),
        );
    }

    public function testAnInputMapAlsoGetsItsDomainsAtEveryKeyAndAGuardRestrictsThem(): void
    {
        $keys = new MapKeys(new DomainBuilder());
        $map = Smt::symbol('m', self::stringMap());
        $key = Smt::symbol('k', Sort::string());
        $guard = Smt::symbol('set', Sort::bool());
        $keys->addKey($key);

        $instances = array_map(static fn ($term): string => $term->smt, $keys->addMap($map, self::inputSpec(), $guard));

        self::assertCount(2, $instances);
        self::assertSame(
            '(or (not (and set (>= (select (Map_S_Int_pos m) k) 0))) (and (> (str.len k) 0) (and (>= (select (Map_S_Int_vals m) k) 0) (<= (select (Map_S_Int_vals m) k) 100))))',
            $instances[1],
        );
    }

    public function testAMapRegisteredWithItsTypeAfterItsDeclarationAddsTheDomainsWithoutRepeatingTheLink(): void
    {
        $encoding = new Encoding();
        $map = $encoding->declareInput('m', self::stringMap());
        $key = $encoding->fresh('k', Sort::string());
        $encoding->registerKey($key);
        $linked = count($encoding->commands());
        $encoding->registerMap($map, self::inputSpec());
        $encoding->registerKey($key);

        self::assertSame($linked + 1, count($encoding->commands()), 'one new assertion: the domains at k');
        self::assertStringContainsString('(<= (select (Map_S_Int_vals m@1) k@2) 100)', $encoding->commands()[$linked]);
    }

    public function testDeclaringAMapLinksItToTheKeysThatAreAlreadyKnown(): void
    {
        $encoding = new Encoding();
        $key = $encoding->fresh('k', Sort::string());
        $encoding->registerKey($key);
        $encoding->declareInput('m', self::stringMap());

        self::assertCount(3, $encoding->commands(), 'two declarations and the link');
        self::assertStringStartsWith('(assert (or (not (>= (select (Map_S_Int_pos m@2) k@1) 0))', $encoding->commands()[2]);
    }

    public function testAKeyThatIsNotAnIntOrAStringIsRefused(): void
    {
        $this->expectException(LogicException::class);
        (new Encoding())->registerKey(Smt::symbol('f', Sort::float()));
    }

    public function testAMapProbeAsksForTheCountThenEachKeyAndTheValueUnderIt(): void
    {
        $map = self::stringMap();
        $probes = (new ProbePlanner())->probes('m@1', $map);

        self::assertCount(1 + 2 * ProbePlanner::MAX_ELEMENTS, $probes);
        self::assertSame('(Map_S_Int_len m@1)', $probes[0]);
        self::assertSame('(select (Map_S_Int_keys m@1) 0)', $probes[1]);
        self::assertSame('(select (Map_S_Int_vals m@1) (select (Map_S_Int_keys m@1) 0))', $probes[2]);
        self::assertSame('(select (Map_S_Int_vals m@1) (select (Map_S_Int_keys m@1) 9))', end($probes));
    }

    public function testProbesFollowAMapToTheListsInsideItsValuesAndStopTwoLevelsDown(): void
    {
        $inner = Sort::list(Sort::int());
        $map = Sort::map(Sort::string(), Sort::shape(\PhpstanContracts\Smt\ShapeSort::of(['tags' => $inner])));
        $planner = new ProbePlanner();

        self::assertCount(1 + ProbePlanner::MAX_ELEMENTS * (2 + 1 + ProbePlanner::MAX_ELEMENTS), $planner->probes('m@1', $map));
        self::assertSame([], $planner->probes('m@1', $map, 2));
    }

    public function testTheLengthOfAMapIsAnObservedLengthSoThatTheRerunCanBoundIt(): void
    {
        $encoding = new Encoding();
        $encoding->declareInput('rates', self::stringMap());
        $encoding->declareInput('items', Sort::list(Sort::int()));

        self::assertSame(['(Map_S_Int_len rates@1)', '(List_Int_len items@2)'], $encoding->lengthProbes());
        self::assertTrue(ProbePlanner::isLength('(Map_S_Opt_Int_len x)'));
        self::assertFalse(ProbePlanner::isLength('(Map_S_Int_keys x)'));
    }

    public function testTheBoundedRerunKeepsTheCountOfAMapShort(): void
    {
        $encoding = new Encoding();
        $map = $encoding->declareInput('rates', self::stringMap());
        $encoding->endAssumptions();
        $encoding->ensures[] = new EnsuresCheck('count($rates) < 20', 3, Smt::compare('<', Smt::mapLength($map), Smt::int(20)));

        $script = (new ScriptRenderer())->renderBoundedCheck($encoding, 1, 10);

        self::assertStringContainsString("(assert (<= (Map_S_Int_len rates@1) 10))\n(check-sat)", str_replace("\r\n", "\n", $script));
    }
}
