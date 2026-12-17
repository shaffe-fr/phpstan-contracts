<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Exception\InvariantViolation;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Tests\Fixtures\FileEdges\EdgeHolder;
use PhpstanContracts\Tests\Fixtures\Lookups\LookupForms;
use PhpstanContracts\Translate\CompiledFile;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\FileCheck;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\PhpDocFold;
use PhpstanContracts\Translate\PhpDocReads;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\RefusalRule;
use PhpstanContracts\Translate\SourceFiles;
use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Type;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * A failed bug check is never turned into a refusal: each broad `catch` of the translation rethrows it,
 * so it reaches PHPStan as an internal error instead of becoming a verdict that a memo could keep.
 * Any other throwable keeps the handling it has.
 */
final class InvariantViolationTest extends PHPStanTestCase
{
    private Lookups $lookups;

    private SourceFiles $sources;

    private ConstantEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new Lookups(self::createReflectionProvider());
        $this->sources = new SourceFiles($this->lookups);
        $this->evaluator = new ConstantEvaluator($this->lookups, $this->sources);
    }

    public function testTheGuardOfTheEvaluatorRethrowsAViolation(): void
    {
        $violation = new InvariantViolation('a bug check');

        self::assertSame($violation, self::thrown(fn (): mixed => $this->guarded(static fn (): never => throw $violation)));

        $refusal = self::thrown(fn (): mixed => $this->guarded(static fn (): never => throw new RuntimeException('a host failure')));
        self::assertInstanceOf(ConstantRefusal::class, $refusal);
        self::assertSame(RefusalRule::HostUnexpected, $refusal->rule);
    }

    public function testAViolationInAMemoizedEvaluationIsNotKept(): void
    {
        $violation = new InvariantViolation('a bug check');
        $runs = 0;
        $compute = static function () use ($violation, &$runs): never {
            ++$runs;
            throw $violation;
        };

        foreach ([1, 2] as $attempt) {
            self::assertSame($violation, self::thrown(fn (): mixed => $this->evaluator->member('Some\Holder', 'const', 'A', $compute)));
            self::assertSame($attempt, $runs, 'nothing was stored, so each read evaluates again');
        }
    }

    public function testAPlatformValueAskedOfTheEvaluatorOutsideAnEncodingIsAViolation(): void
    {
        self::assertInstanceOf(InvariantViolation::class, self::thrown(fn (): string => $this->evaluator->platformConstant('PHP_EOL')));
    }

    public function testTheChecksOfEachClassLikeRethrowAViolation(): void
    {
        $file = $this->evaluator->file((string) (new ReflectionClass(EdgeHolder::class))->getFileName());
        self::assertInstanceOf(CompiledFile::class, $file);
        $violation = new InvariantViolation('a bug check');

        self::assertSame($violation, self::thrown(fn (): mixed => $this->forEachClassLike($file, static fn (): never => throw $violation)));

        $refusal = $this->forEachClassLike($file, static fn (): never => throw new RuntimeException('a reflection failure'));
        self::assertInstanceOf(ConstantRefusal::class, $refusal);
        self::assertSame(RefusalRule::Unresolved, $refusal->rule);
    }

    public function testAHostOperationRethrowsAViolation(): void
    {
        $violation = new InvariantViolation('a bug check');

        self::assertSame($violation, self::thrown(static fn (): mixed => PhpValues::host(static fn (): never => throw $violation, 'The initializer')));

        $refusal = self::thrown(static fn (): mixed => PhpValues::host(static fn (): never => throw new RuntimeException('a host failure'), 'The initializer'));
        self::assertInstanceOf(ConstantRefusal::class, $refusal);
        self::assertSame(RefusalRule::HostUnexpected, $refusal->rule);
    }

    public function testAnotherExtensionResolvingAPhpDocTypeRethrowsAViolation(): void
    {
        $violation = new InvariantViolation('a bug check');
        $forms = self::createReflectionProvider()->getClass(LookupForms::class);

        self::assertSame($violation, self::thrown(function () use ($violation, $forms): void {
            $this->phpDocReads(self::throwingExtension($violation))->record($forms, 3);
        }));

        // Another extension's own failure keeps today's reading: it could answer for the real scope.
        $rejected = self::thrown(function () use ($forms): void {
            $this->phpDocReads(self::throwingExtension(new RuntimeException('not this scope')))->record($forms, 3);
        });
        self::assertInstanceOf(VerificationRejected::class, $rejected);
        self::assertStringContainsString('is resolved by the PHPStan extension', $rejected->getMessage());
    }

    /**
     * @param callable(): mixed $call
     */
    private static function thrown(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $thrown) {
            return $thrown;
        }
        self::fail('The call throws.');
    }

    /**
     * @param callable(): mixed $compute
     */
    private function guarded(callable $compute): mixed
    {
        return (new ReflectionMethod(ConstantEvaluator::class, 'guarded'))->invoke($this->evaluator, $compute);
    }

    /**
     * @param callable(): ?ConstantRefusal $check
     */
    private function forEachClassLike(CompiledFile $file, callable $check): ?ConstantRefusal
    {
        $failure = (new ReflectionMethod(FileCheck::class, 'forEachClassLike'))->invoke($this->evaluator->fileCheck(), $file, $check);
        self::assertTrue($failure === null || $failure instanceof ConstantRefusal);

        return $failure;
    }

    private static function throwingExtension(Throwable $throwable): TypeNodeResolverExtension
    {
        return new class ($throwable) implements TypeNodeResolverExtension {
            public function __construct(private readonly Throwable $throwable)
            {
            }

            public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
            {
                throw $this->throwable;
            }
        };
    }

    private function phpDocReads(TypeNodeResolverExtension $extension): PhpDocReads
    {
        return new PhpDocReads(
            $this->lookups,
            $this->sources,
            $this->evaluator,
            new PhpDocFold(self::getContainer()->getByType(InitializerExprTypeResolver::class)),
            self::getContainer()->getByType(Lexer::class),
            self::getContainer()->getByType(PhpDocParser::class),
            typeExtensions: [$extension],
        );
    }
}
