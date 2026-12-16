<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\EnumSort;
use PhpstanContracts\Smt\SmtName;

/**
 * The enum sorts, built from the cases and backing values that {@see ConstantEvaluator} computes. A backed
 * enum whose load PHP fails, or that the evaluator cannot evaluate, gets no backing type: its cases stay
 * usable with `->name`, `match` and `===`, and `->value`, `from()` and `tryFrom()` are refused with the reason.
 */
final class EnumRegistry
{
    /** @var array<string, array{EnumSort|null, Dependencies}> class name => its enum, null when it is not one, and what finding it read */
    private array $cache = [];

    public function __construct(
        private readonly Lookups $lookups,
        private readonly ConstantEvaluator $evaluator,
    ) {
    }

    public function evaluator(): ConstantEvaluator
    {
        return $this->evaluator;
    }

    public function find(string $className): ?EnumSort
    {
        if (array_key_exists($className, $this->cache)) {
            [$enum, $dependencies] = $this->cache[$className];
            $this->lookups->replay($dependencies);

            return $enum;
        }

        $this->cache[$className] = $this->lookups->capture(fn (): ?EnumSort => $this->load($className));

        return $this->cache[$className][0];
    }

    private function load(string $className): ?EnumSort
    {
        if (!$this->lookups->hasClass($className)) {
            return null;
        }

        $class = $this->lookups->getClass($className);
        if (!$class->isEnum()) {
            return null;
        }

        $names = array_keys($class->getEnumCases());
        if ($names === []) {
            return null;
        }
        $cases = array_fill_keys($names, null);
        $backingType = null;
        $unmodelled = null;
        if ($class->isBackedEnum()) {
            try {
                $cases = $this->evaluator->enum($class->getName());
                $backingType = $this->evaluator->backingType($class);
            } catch (ConstantRefusal $refusal) {
                $unmodelled = $refusal->getMessage();
            }
        }

        return new EnumSort(
            $class->getName(),
            'E_' . SmtName::of($class->getName()),
            $cases,
            $backingType,
            $unmodelled,
        );
    }
}
