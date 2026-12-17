<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * The systems the proofs cover, from the `contracts.platforms` setting: a map of the platform ids to
 * booleans, merged key by key by PHPStan, so each key means what it says and `macos: false` turns one
 * system off whatever an included file sets.
 *
 * PHPStan's schema rejects an unknown key and a value that is not a boolean at startup, so there is no
 * error path here. A key that is missing counts as on, the default. All three off is accepted: the rule
 * reports it on every method that has a contract.
 */
final class Platforms
{
    /**
     * @param array<string, bool> $platforms platform id => whether the proofs cover it
     */
    public function __construct(private readonly array $platforms = [])
    {
    }

    /**
     * The platforms that are on, in canonical order. Empty when all are off.
     *
     * @return list<Platform>
     */
    public function targets(): array
    {
        return array_values(array_filter(Platform::cases(), fn (Platform $platform): bool => $this->isOn($platform)));
    }

    /**
     * The platforms that are off, in canonical order.
     *
     * @return list<Platform>
     */
    public function turnedOff(): array
    {
        return array_values(array_filter(Platform::cases(), fn (Platform $platform): bool => !$this->isOn($platform)));
    }

    /**
     * The names of platforms for a message, in canonical order, joined with commas and `and`:
     * `Linux`, `Linux and macOS`, `Linux, macOS and Windows`.
     *
     * @param list<Platform> $platforms
     */
    public function describe(array $platforms): string
    {
        return self::join(array_map(static fn (Platform $platform): string => $platform->label(), self::canonical($platforms)));
    }

    /**
     * The settings that turn platforms on or off, for a hint: `contracts.platforms.windows`, or
     * `contracts.platforms.linux and contracts.platforms.macos`, in canonical order.
     *
     * @param list<Platform> $platforms
     */
    public function settings(array $platforms): string
    {
        return self::join(array_map(static fn (Platform $platform): string => 'contracts.platforms.' . $platform->value, self::canonical($platforms)));
    }

    /**
     * The ids of the platforms that are on, joined with commas (`linux,macos,windows`), and the empty
     * string when all are off. PHPStan keeps it with the result of every method that has a contract, so a
     * change of the set re-analyses them.
     */
    public function cacheValue(): string
    {
        return implode(',', array_map(static fn (Platform $platform): string => $platform->value, $this->targets()));
    }

    private function isOn(Platform $platform): bool
    {
        return ($this->platforms[$platform->value] ?? true) !== false;
    }

    /**
     * @param list<Platform> $platforms
     * @return list<Platform>
     */
    private static function canonical(array $platforms): array
    {
        return array_values(array_filter(Platform::cases(), static fn (Platform $platform): bool => in_array($platform, $platforms, true)));
    }

    /**
     * @param list<string> $items
     */
    private static function join(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' and ' . $last;
    }
}
