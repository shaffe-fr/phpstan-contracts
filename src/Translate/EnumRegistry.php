<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\EnumSort;
use PhpstanContracts\Smt\SmtName;

/**
 * The enum sorts, built from the cases and backing values that {@see ConstantEvaluator} computes. A backed
 * enum whose load PHP fails, or that the evaluator cannot evaluate, gets no backing type: its cases stay
 * usable with `->name`, `match` and `===`, and `->value`, `from()` and `tryFrom()` are refused with the reason.
 * An enum whose cases cannot be modelled at all (none, or not the ones PHPStan reports) has no sort, and
 * {@see refusal()} says why.
 */
final class EnumRegistry
{
    /** @var array<string, array{array{EnumSort|null, string|null}, Dependencies}> class name => [its enum, or null with why an enum is refused], and what finding it read */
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

    /**
     * The sort of an enum, null for a class that is not an enum and for an enum that is refused.
     */
    public function find(string $className): ?EnumSort
    {
        return $this->entry($className)[0];
    }

    /**
     * Why an enum cannot be used in verified code at all; null for a modelled enum and for any other class.
     */
    public function refusal(string $className): ?string
    {
        return $this->entry($className)[1];
    }

    /**
     * @return array{EnumSort|null, string|null}
     */
    private function entry(string $className): array
    {
        if (array_key_exists($className, $this->cache)) {
            [$entry, $dependencies] = $this->cache[$className];
            $this->lookups->replay($dependencies);

            return $entry;
        }

        $this->cache[$className] = $this->lookups->capture(fn (): array => $this->load($className));

        return $this->cache[$className][0];
    }

    /**
     * @return array{EnumSort|null, string|null}
     */
    private function load(string $className): array
    {
        if (!$this->lookups->hasClass($className)) {
            return [null, null];
        }

        $class = $this->lookups->getClass($className);
        if (!$class->isEnum()) {
            return [null, null];
        }

        try {
            $names = $this->evaluator->caseNames($class);
        } catch (ConstantRefusal $refusal) {
            return [null, $refusal->getMessage()];
        }
        if ($names === []) {
            return [null, sprintf(
                'Enum %s has no cases, so no value of it exists, and the extension models an enum through its cases. Add a case to %s, or keep it out of verified code.',
                $class->getDisplayName(),
                $class->getDisplayName(),
            )];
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

        return [new EnumSort(
            $class->getName(),
            'E_' . SmtName::of($class->getName()),
            $cases,
            $backingType,
            $unmodelled,
        ), null];
    }
}
