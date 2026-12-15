<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\InstanceCheck;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use UnitEnum;

interface InstanceShape
{
}

interface InstanceSized
{
}

final class InstanceFinal implements InstanceShape
{
}

class InstanceOpen implements InstanceShape
{
}

class InstanceOpenChild extends InstanceOpen implements InstanceSized
{
}

final class InstanceOpenGrandChild extends InstanceOpenChild
{
}

class InstancePlain
{
}

final class InstancePlainChild extends InstancePlain implements InstanceSized
{
}

final class InstancePlainShaped extends InstancePlain implements InstanceShape
{
}

final class InstanceOther
{
}

enum InstanceEnum implements InstanceShape
{
    case One;
}

/**
 * `instanceof` is accepted on a member of a union only when the answer is the same for every value
 * the type allows, subclasses included. This runs `instanceof` in PHP on an instance of the member and of
 * every subclass of the corpus: a class that is decided `Always` must be an instance everywhere, `Never`
 * must be one nowhere, and `Undecided` must be a case where PHP gives different answers.
 */
final class InstanceCheckTest extends TestCase
{
    /** @var list<class-string> */
    private const CLASSES = [
        InstanceFinal::class,
        InstanceOpen::class,
        InstanceOpenChild::class,
        InstanceOpenGrandChild::class,
        InstancePlain::class,
        InstancePlainChild::class,
        InstancePlainShaped::class,
        InstanceOther::class,
        InstanceEnum::class,
    ];

    /** @var list<class-string> */
    private const TARGETS = [
        InstanceShape::class,
        InstanceSized::class,
        InstanceFinal::class,
        InstanceOpen::class,
        InstanceOpenChild::class,
        InstanceOpenGrandChild::class,
        InstancePlain::class,
        InstancePlainChild::class,
        InstancePlainShaped::class,
        InstanceOther::class,
        InstanceEnum::class,
        UnitEnum::class,
    ];

    public function testTheDecisionMatchesInstanceofOnEverySubclass(): void
    {
        $decided = [InstanceCheck::Always => 0, InstanceCheck::Never => 0, InstanceCheck::Undecided => 0];
        foreach (self::CLASSES as $member) {
            $values = [];
            foreach (self::CLASSES as $candidate) {
                if ($candidate === $member || (new ReflectionClass($candidate))->isSubclassOf($member)) {
                    $values[$candidate] = $this->instanceOf($candidate);
                }
            }
            foreach (self::TARGETS as $target) {
                $answers = array_map(static fn (object $value): bool => $value instanceof $target, $values);
                $reflection = new ReflectionClass($member);
                $decision = InstanceCheck::decide(
                    $member === $target || $reflection->isSubclassOf($target),
                    $reflection->isFinal() || $reflection->isEnum(),
                    InstanceCheck::isImplementable($target, interface_exists($target)),
                    $target !== $member && (new ReflectionClass($target))->isSubclassOf($member),
                );
                ++$decided[$decision];
                $label = sprintf('%s instanceof %s', $member, $target);
                switch ($decision) {
                    case InstanceCheck::Always:
                        self::assertNotContains(false, $answers, $label . ' is decided true, but a subclass is not a ' . $target);
                        break;
                    case InstanceCheck::Never:
                        self::assertNotContains(true, $answers, $label . ' is decided false, but a subclass is a ' . $target);
                        break;
                    default:
                        self::assertGreaterThan(1, count(array_unique($answers, SORT_REGULAR)), $label . ' is undecided, but PHP gives the same answer everywhere');
                }
            }
        }
        foreach ($decided as $decision => $count) {
            self::assertGreaterThan(0, $count, 'The corpus has no case decided ' . $decision);
        }
    }

    /**
     * @param class-string $class
     */
    private function instanceOf(string $class): object
    {
        $reflection = new ReflectionClass($class);
        if ($reflection->isEnum()) {
            /** @var class-string<UnitEnum> $class */
            return $class::cases()[0];
        }

        return $reflection->newInstanceWithoutConstructor();
    }
}
