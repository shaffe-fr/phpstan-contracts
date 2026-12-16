<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Unit\Translate;
use PhpstanContracts\Tests\Fixtures\Lookups\LookupCode;
use PhpstanContracts\Tests\Fixtures\Lookups\LookupLabel;
use PhpstanContracts\Tests\Fixtures\Lookups\LookupRate;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\EnumRegistry;
use PhpstanContracts\Translate\LoadedFiles;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\SourceFiles;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionClass;
/**
 * A refusal that depends on another file records that file, so that fixing it refreshes the refusal.
 */
final class RefusalDependenciesTest extends PHPStanTestCase
{
    private Lookups $lookups;
    private ConstantEvaluator $evaluator;
    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new Lookups(self::createReflectionProvider());
        $this->evaluator = new ConstantEvaluator($this->lookups, new SourceFiles($this->lookups));
    }
    public function testAConversionRefusalRecordsTheFileOfTheConstantWhoseValueCausedIt(): void
    {
        $this->lookups->drain();
        try {
            $this->evaluator->classConstant(LookupLabel::class, 'LABEL', LoadedFiles::none());
            self::fail('The concatenation of a float is refused.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame(
                'The initializer of ' . LookupLabel::class . '::LABEL converts a float to a string, whose digits depend on the precision ini setting, which is not modelled. Write the string as a literal.',
                $refusal->getMessage(),
            );
        }
        self::assertContains(self::fileOf(LookupRate::class), $this->lookups->drain()->files);
    }
    public function testARefusedMemoizedValueRecordsItsFilesAgain(): void
    {
        try {
            $this->evaluator->classConstant(LookupLabel::class, 'LABEL', LoadedFiles::none());
        } catch (ConstantRefusal) {
        }
        $this->lookups->drain();
        try {
            $this->evaluator->classConstant(LookupLabel::class, 'LABEL', LoadedFiles::none());
        } catch (ConstantRefusal) {
        }
        self::assertContains(self::fileOf(LookupRate::class), $this->lookups->drain()->files);
    }
    public function testAnUnresolvedBackingValueRecordsTheMissingClassItReads(): void
    {
        $enum = (new EnumRegistry($this->lookups, $this->evaluator))->find(LookupCode::class);
        self::assertNotNull($enum);
        self::assertSame(
            'Enum ' . LookupCode::class . ' evaluates all its cases and constants when one is read, and its case A is refused: The value of case ' . LookupCode::class . '::A reads PhpstanContracts\Tests\Fixtures\Lookups\Nowhere::X, which cannot be resolved, so PHP throws an Error. Fix the name, or let PHPStan see the file that declares it.',
            $enum->unmodelledBacking,
        );
        $dependencies = $this->lookups->drain();
        self::assertSame(['PhpstanContracts\Tests\Fixtures\Lookups\Nowhere'], $dependencies->missingClasses);
        self::assertContains(self::fileOf(LookupCode::class), $dependencies->files);
    }
    /**
     * @param class-string $class
     */
    private static function fileOf(string $class): string
    {
        return (string) realpath((string) (new ReflectionClass($class))->getFileName());
    }
}
