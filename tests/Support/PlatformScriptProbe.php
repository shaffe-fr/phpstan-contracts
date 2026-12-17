<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support;

use PhpParser\Node;
use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Rule\PlatformProofs;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Translate\Platform;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\Rule;

/**
 * A rule for the tests that encodes each method with a contract for every platform, as the rule does, and
 * keeps the script that each group of platforms would send to Z3 in {@see $scripts}. It reports nothing.
 *
 * @implements Rule<InClassMethodNode>
 */
final class PlatformScriptProbe implements Rule
{
    /** @var array<string, list<array{list<string>, string}>> method name => for each group, its platform ids and its script */
    public static array $scripts = [];

    /**
     * @return array<string, list<array{list<string>, string}>>
     */
    public static function collected(): array
    {
        return self::$scripts;
    }

    public static function forget(): void
    {
        self::$scripts = [];
    }

    public function __construct(
        private readonly ContractReader $contracts,
        private readonly PlatformProofs $proofs,
        private readonly ScriptRenderer $renderer,
    ) {
    }

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $contract = $this->contracts->read($node->getOriginalNode());
        if ($contract->isEmpty()) {
            return [];
        }
        foreach ($this->proofs->encode($node, $scope, $contract, Platform::cases())->groups as $group) {
            if ($group->encoding === null) {
                continue;
            }
            self::$scripts[$node->getOriginalNode()->name->toString()][] = [
                array_map(static fn (Platform $platform): string => $platform->value, $group->platforms),
                $group->script ?? $this->renderer->render($group->encoding),
            ];
        }

        return [];
    }
}
