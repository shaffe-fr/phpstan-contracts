<?php

declare(strict_types=1);

namespace PhpstanContracts\Rule;

use Closure;
use PhpParser\Node\Name;
use PhpstanContracts\Contract\ContractClause;
use PhpstanContracts\Contract\MethodContract;
use PhpstanContracts\Exception\InvariantViolation;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\GlobalNames;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\MethodEncoder;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformCondition;
use PhpstanContracts\Translate\Platforms;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;

/**
 * One proof per platform. A method is encoded for each target platform with that platform's values of the
 * constants that differ between systems, and the platforms whose encodings render the same script share one
 * proof, so Z3 is asked one question for all of them.
 *
 * The loop:
 * 1. A platform on which a #[Requires] of the method is a platform condition that is false is excluded: no
 *    call can satisfy the preconditions there ({@see PlatformCondition}). When no platform is left, nothing
 *    is encoded and the method is reported.
 * 2. The method is encoded for the first platform left, recording what the encoding read.
 * 3. It is platform-dependent when that encoding read a platform value, or when a platform was excluded. An
 *    encoding that read no platform value is the same on every platform, since the platform enters the
 *    translation only through {@see Lookups::platformConstant()}: then it is the one proof of every platform.
 * 4. Otherwise the method is encoded for every other platform, and the platforms are grouped by identical
 *    script, or by identical refusal, in the canonical order of their first platform.
 *
 * The independence check, for the test suite only (`contracts.checkPlatformIndependence`), encodes the method
 * again with the memos of a new container and requires the same results: for a method that read no platform
 * value, under each other platform; for one that did, under the platforms in another order.
 */
final class PlatformProofs
{
    public function __construct(
        private readonly MethodEncoder $encoder,
        private readonly ScriptRenderer $renderer,
        private readonly Lookups $lookups,
        private readonly Platforms $platforms,
        private readonly bool $checkIndependence = false,
    ) {
    }

    /**
     * @param list<Platform> $targets the platforms to prove the method on
     */
    public function encode(InClassMethodNode $node, Scope $scope, MethodContract $contract, array $targets): PlatformEncodings
    {
        $method = ($scope->getClassReflection()?->getName() ?? '') . '::' . $node->getOriginalNode()->name->toString();

        return $this->groupEncodings(
            $targets,
            fn (): Encoding => $this->encoder->encode($node, $scope, $contract),
            $contract->requires,
            $scope->getNamespace(),
            $method,
        );
    }

    /**
     * The loop, with the encoding of the method for the current platform given as a closure.
     *
     * @param list<Platform> $targets the platforms to prove the method on
     * @param Closure(): Encoding $encodeOnce encodes the method for the platform of the encoding in progress
     * @param list<ContractClause> $requires the #[Requires] of the method, which can exclude platforms
     * @param string|null $namespace the namespace of the method, where the names of the #[Requires] are read
     * @param string $method the method, for the message of the independence check
     */
    public function groupEncodings(array $targets, Closure $encodeOnce, array $requires = [], ?string $namespace = null, string $method = 'the method'): PlatformEncodings
    {
        [$exclusions, $satisfiedOff] = $this->exclusions($requires, $targets, $namespace);
        $excluded = self::canonical(array_merge([], ...array_map(static fn (array $exclusion): array => $exclusion[1], $exclusions)));
        $remaining = array_values(array_filter($targets, static fn (Platform $platform): bool => !in_array($platform, $excluded, true)));
        if ($remaining === []) {
            return new PlatformEncodings([], true, $excluded, $exclusions, $this->everyPlatformExcluded($exclusions, $satisfiedOff));
        }

        [$first, $readsPlatform] = $this->encodeOn($remaining[0], $encodeOnce);
        $dependent = $readsPlatform || $excluded !== [];
        if (!$dependent) {
            $groups = [self::group(self::canonical($remaining), $first, null)];
        } else {
            $outcomes = [$remaining[0]->value => $first];
            foreach (array_slice($remaining, 1) as $platform) {
                $outcomes[$platform->value] = $this->encodeOn($platform, $encodeOnce)[0];
            }
            $groups = $this->grouped($outcomes);
        }

        $encodings = new PlatformEncodings($groups, $dependent, $excluded, $exclusions);
        if ($this->checkIndependence) {
            $this->checkIndependence($encodings, $remaining, $readsPlatform, $encodeOnce, $method);
        }

        return $encodings;
    }

    /**
     * Which #[Requires] exclude which target platforms, and the platforms that contracts.platforms turns off
     * on which every platform condition of the method is true (for the advice when every target is excluded).
     *
     * @param list<ContractClause> $requires
     * @param list<Platform> $targets
     * @return array{list<array{string, list<Platform>}>, list<Platform>}
     */
    private function exclusions(array $requires, array $targets, ?string $namespace): array
    {
        $keyword = static fn (Name $name): ?string => GlobalNames::keyword($name, $namespace);
        $constant = fn (Name $name): ?string => GlobalNames::isGlobalConstant($this->lookups, $namespace, $name) ? GlobalNames::globalName($name, $namespace) : null;
        $function = fn (Name $name): ?string => GlobalNames::globalFunction($this->lookups, $namespace, $name);

        $off = array_values(array_filter($this->platforms->turnedOff(), static fn (Platform $platform): bool => !in_array($platform, $targets, true)));
        $satisfiedOff = $off;
        $exclusions = [];
        foreach ($requires as $clause) {
            $falseOn = [];
            foreach ($targets as $platform) {
                if (PlatformCondition::truthOn($clause->expression, $platform, $keyword, $constant, $function) === false) {
                    $falseOn[] = $platform;
                }
            }
            if ($falseOn !== []) {
                $exclusions[] = [$clause->source, self::canonical($falseOn)];
            }
            $satisfiedOff = array_values(array_filter(
                $satisfiedOff,
                static fn (Platform $platform): bool => PlatformCondition::truthOn($clause->expression, $platform, $keyword, $constant, $function) !== false,
            ));
        }

        return [$exclusions, $satisfiedOff];
    }

    /**
     * The message of a method whose preconditions exclude every target platform.
     *
     * @param list<array{string, list<Platform>}> $exclusions
     * @param list<Platform> $satisfiedOff the platforms turned off on which every platform condition is true
     */
    private function everyPlatformExcluded(array $exclusions, array $satisfiedOff): string
    {
        $clauses = array_map(
            fn (array $exclusion): string => sprintf('#[Requires(\'%s\')] is false on %s', $exclusion[0], $this->platforms->describe($exclusion[1])),
            $exclusions,
        );
        $advice = $satisfiedOff === []
            ? 'No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs.'
            : sprintf(
                'If the code runs on %s, set %s to true. Otherwise remove the #[Requires] that excludes the system it runs on.',
                $this->platforms->describe($satisfiedOff),
                $this->platforms->settings($satisfiedOff),
            );

        return sprintf('The preconditions exclude every system the proofs cover: %s, so no call can satisfy them. %s', implode('; ', $clauses), $advice);
    }

    /**
     * The encoding of the method for one platform, or the refusal of the encoder, and whether it read a
     * platform value.
     *
     * @param Closure(): Encoding $encodeOnce
     * @return array{Encoding|VerificationRejected, bool}
     */
    private function encodeOn(Platform $platform, Closure $encodeOnce): array
    {
        [$outcome, $dependencies] = $this->lookups->capture(fn (): Encoding|VerificationRejected => $this->lookups->onPlatform(
            $platform,
            static function () use ($encodeOnce): Encoding|VerificationRejected {
                try {
                    return $encodeOnce();
                } catch (VerificationRejected $rejected) {
                    return $rejected;
                }
            },
        ));

        return [$outcome, $dependencies->readsPlatform()];
    }

    /**
     * The groups of platforms with the same script or the same refusal, ordered by their first platform in
     * canonical order.
     *
     * @param array<string, Encoding|VerificationRejected> $outcomes by platform id
     * @return list<PlatformGroup>
     */
    private function grouped(array $outcomes): array
    {
        /** @var array<string, array{non-empty-list<Platform>, Encoding|VerificationRejected, string|null}> $groups */
        $groups = [];
        foreach (Platform::cases() as $platform) {
            $outcome = $outcomes[$platform->value] ?? null;
            if ($outcome === null) {
                continue;
            }
            $script = $outcome instanceof Encoding ? $this->script($outcome) : null;
            $key = $script ?? "\0refused\0" . self::refusal($outcome);
            if (isset($groups[$key])) {
                $groups[$key][0][] = $platform;
            } else {
                $groups[$key] = [[$platform], $outcome, $script];
            }
        }

        return array_values(array_map(static fn (array $group): PlatformGroup => self::group(...$group), $groups));
    }

    /**
     * @param list<Platform> $platforms
     */
    private static function group(array $platforms, Encoding|VerificationRejected $outcome, ?string $script): PlatformGroup
    {
        return $outcome instanceof Encoding
            ? new PlatformGroup($platforms, $outcome, null, $script)
            : new PlatformGroup($platforms, null, $outcome, null);
    }

    /**
     * Encodes the method again with fresh memos and requires the results of the analysis: a difference is
     * a bug of the translation, a memo that is not keyed by platform or an encoding that is not deterministic.
     *
     * @param non-empty-list<Platform> $encoded the platforms the method was encoded for, in the order they were encoded
     * @param Closure(): Encoding $encodeOnce
     */
    private function checkIndependence(PlatformEncodings $encodings, array $encoded, bool $readsPlatform, Closure $encodeOnce, string $method): void
    {
        /** @var array<string, string> $expected the result of each platform, by platform id */
        $expected = [];
        foreach ($encodings->groups as $group) {
            $result = $group->encoding !== null ? ($group->script ?? $this->script($group->encoding)) : "\0refused\0" . self::refusal($group->rejection);
            foreach ($group->platforms as $platform) {
                $expected[$platform->value] = $result;
            }
        }

        if ($encodings->platformDependent) {
            // The last platform first, so that every memo is filled by another platform than in the analysis.
            $order = [$encoded[count($encoded) - 1], ...array_slice($encoded, 0, -1)];
            $context = sprintf('with fresh memos and the platforms in the order %s', implode(', ', array_map(static fn (Platform $platform): string => $platform->label(), $order)));
        } else {
            // One encoding stands for every platform: each other platform must give the same.
            $order = count($encoded) > 1 ? array_slice($encoded, 1) : $encoded;
            $context = sprintf('with fresh memos, where the analysis encoded it once, for %s, and read no platform value', $encoded[0]->label());
        }

        $this->lookups->withFreshMemos(function () use ($order, $expected, $readsPlatform, $encodeOnce, $method, $context): void {
            foreach ($order as $platform) {
                [$outcome, $reads] = $this->encodeOn($platform, $encodeOnce);
                if ($reads !== $readsPlatform) {
                    throw new InvariantViolation(sprintf(
                        'Platform independence check: %s, encoded again for %s %s, %s a platform value, while the analysis %s.',
                        $method,
                        $platform->label(),
                        $context,
                        $reads ? 'reads' : 'reads no',
                        $readsPlatform ? 'read one' : 'read none',
                    ));
                }
                $actual = $outcome instanceof Encoding ? $this->script($outcome) : "\0refused\0" . self::refusal($outcome);
                if ($actual !== $expected[$platform->value]) {
                    throw new InvariantViolation(sprintf(
                        'Platform independence check: %s, encoded again for %s %s, differs from the analysis: %s.',
                        $method,
                        $platform->label(),
                        $context,
                        self::difference($expected[$platform->value], $actual),
                    ));
                }
            }
        });
    }

    /**
     * What tells two encodings apart: the script, and the one for lists of any length.
     */
    private function script(Encoding $encoding): string
    {
        return $this->renderer->render($encoding) . ($encoding->anyLength === null ? '' : $this->renderer->render($encoding->anyLength));
    }

    /**
     * What tells two refusals apart.
     */
    private static function refusal(?VerificationRejected $rejected): string
    {
        return $rejected === null ? '' : $rejected->identifier . "\0" . $rejected->errorLine . "\0" . $rejected->getMessage();
    }

    /**
     * The first difference between the result of the analysis and the one of the check, for the message.
     */
    private static function difference(string $expected, string $actual): string
    {
        $refused = "\0refused\0";
        if (str_starts_with($expected, $refused) || str_starts_with($actual, $refused)) {
            return sprintf('the analysis gave %s, the check gave %s', self::describe($expected), self::describe($actual));
        }
        $expectedLines = explode("\n", $expected);
        $actualLines = explode("\n", $actual);
        foreach ($expectedLines as $index => $line) {
            if (($actualLines[$index] ?? null) !== $line) {
                return sprintf('the scripts differ first at line %d: "%s" in the analysis, "%s" in the check', $index + 1, self::shorten($line), self::shorten($actualLines[$index] ?? '(end of script)'));
            }
        }

        return sprintf('the script of the check goes on after line %d: "%s"', count($expectedLines), self::shorten($actualLines[count($expectedLines)] ?? ''));
    }

    private static function describe(string $result): string
    {
        $refused = "\0refused\0";
        if (!str_starts_with($result, $refused)) {
            return 'a script';
        }
        $parts = explode("\0", substr($result, strlen($refused)), 3);

        return sprintf('the refusal "%s" (%s, line %s)', self::shorten($parts[2] ?? ''), $parts[0], $parts[1] ?? '?');
    }

    private static function shorten(string $text): string
    {
        return strlen($text) > 300 ? substr($text, 0, 300) . '...' : $text;
    }

    /**
     * @param list<Platform> $platforms
     * @return list<Platform>
     */
    private static function canonical(array $platforms): array
    {
        return array_values(array_filter(Platform::cases(), static fn (Platform $platform): bool => in_array($platform, $platforms, true)));
    }
}
