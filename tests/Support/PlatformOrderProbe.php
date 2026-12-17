<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support;

use PhpParser\Node;
use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Rule\PlatformProofs;
use PhpstanContracts\Translate\Platform;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A rule for the tests that encodes each method with a contract for the platforms of {@see $targets}, in
 * that order, and reports one error per group of platforms: `{platforms}: encoded`, or `{platforms}:
 * rejected: {message}`. It shows what each platform's encoding is, whichever order fills the memos.
 *
 * @implements Rule<InClassMethodNode>
 */
final class PlatformOrderProbe implements Rule
{
    /** @var list<Platform> the platforms to encode for, in the order of the encodings */
    public static array $targets = [Platform::Linux, Platform::MacOs, Platform::Windows];

    public function __construct(private readonly ContractReader $contracts, private readonly PlatformProofs $proofs)
    {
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
        $errors = [];
        foreach ($this->proofs->encode($node, $scope, $contract, self::$targets)->groups as $group) {
            $platforms = implode(', ', array_map(static fn (Platform $platform): string => $platform->value, $group->platforms));
            $errors[] = RuleErrorBuilder::message($group->rejection === null ? $platforms . ': encoded' : $platforms . ': rejected: ' . $group->rejection->getMessage())
                ->identifier('contracts.probe')
                ->line($node->getStartLine())
                ->build();
        }

        return $errors;
    }
}
