<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpstanContracts\Tests\Support\MalformedUnicodeEscape;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\LoadedFiles;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\SourceFiles;
use PHPStan\Testing\PHPStanTestCase;

/**
 * The outcome of a request to {@see ConstantEvaluator} (a value, or a refusal with its message) does not
 * depend on the requests made before it: the memoized members, enum loads and file checks give the same
 * answers in any order.
 */
final class ConstantEvaluatorOrderTest extends PHPStanTestCase
{
    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../../extension.neon'];
    }

    public function testOutcomesDoNotDependOnTheOrderOfRequests(): void
    {
        $requests = self::requests();
        self::assertGreaterThan(50, count($requests));

        $forward = $this->outcomes($requests);
        $accepted = array_filter($forward, static fn (string $outcome): bool => str_starts_with($outcome, 'ok '));
        self::assertGreaterThan(20, count($accepted));
        self::assertGreaterThan(20, count($forward) - count($accepted));
        $mixed = $requests;
        uksort($mixed, static fn (string $a, string $b): int => crc32($a) <=> crc32($b));

        self::assertSame($forward, $this->outcomes(array_reverse($requests, true)));
        self::assertSame($forward, $this->outcomes($mixed));
    }

    /**
     * @param array<string, array{string, string}> $requests
     * @return array<string, string>
     */
    private function outcomes(array $requests): array
    {
        $container = self::getContainer();
        $lookups = new Lookups($container->getByType(\PHPStan\Reflection\ReflectionProvider::class));
        $evaluator = new ConstantEvaluator($lookups, new SourceFiles($lookups));
        $outcomes = [];
        foreach ($requests as $key => [$class, $name]) {
            try {
                $outcomes[$key] = 'ok ' . PhpValues::canonical($evaluator->classConstant($class, $name, LoadedFiles::none()));
            } catch (ConstantRefusal $refusal) {
                $outcomes[$key] = $refusal->rule->value . ' ' . $refusal->getMessage();
            }
        }
        ksort($outcomes);

        return $outcomes;
    }

    /**
     * Every public constant and case of the class-likes of the constant evaluation fixtures.
     *
     * @return array<string, array{string, string}>
     */
    private static function requests(): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $requests = [];
        foreach (glob(__DIR__ . '/../../Fixtures/ConstantEvaluation/*.php') ?: [] as $path) {
            /** @var list<Stmt\ClassLike> $classLikes */
            // Read with the malformed escapes removed, so that the requests are the same whether the parser rejects them or not.
            $classLikes = (new NodeFinder())->findInstanceOf($parser->parse(MalformedUnicodeEscape::neutralised((string) file_get_contents($path))) ?? [], Stmt\ClassLike::class);
            foreach ($classLikes as $classLike) {
                if ($classLike->name === null || $classLike instanceof Stmt\Trait_) {
                    continue;
                }
                $class = 'PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\' . $classLike->name->toString();
                foreach ($classLike->stmts as $statement) {
                    $names = match (true) {
                        $statement instanceof Stmt\ClassConst && $statement->isPublic() => array_map(static fn ($const): string => $const->name->toString(), $statement->consts),
                        $statement instanceof Stmt\EnumCase => [$statement->name->toString()],
                        default => [],
                    };
                    foreach ($names as $name) {
                        $requests[$class . '::' . $name] = [$class, $name];
                    }
                }
            }
        }
        ksort($requests);

        return $requests;
    }
}
