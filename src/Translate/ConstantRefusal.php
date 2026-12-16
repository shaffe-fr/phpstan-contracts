<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use Exception;

/**
 * A refusal of {@see ConstantEvaluator}. It is never changed once built: an escalation or a wrapper
 * builds a new refusal around it, so a memoized refusal stays what it was when a later request wraps it.
 */
final class ConstantRefusal extends Exception
{
    /**
     * @param bool $escalated the file check made it fail the file, whatever its rule says
     * @param bool $overApproximated the model requires more than PHP does here (a whole enum load PHP does not perform, a file check)
     * @param bool $memoizable false only for the stack guard of the budget and for a cycle, whose messages depend on where the evaluation started, and for what they caused
     * @param ConstantRefusal|null $wrapped the refusal this one wraps, with its own flags, so that the differential test can check what the inner one claims about PHP
     */
    public function __construct(
        public readonly RefusalRule $rule,
        string $message,
        public readonly bool $escalated = false,
        public readonly bool $overApproximated = false,
        public readonly bool $memoizable = true,
        public readonly ?ConstantRefusal $wrapped = null,
    ) {
        parent::__construct($message);
    }

    public function failure(): Failure
    {
        return $this->escalated ? Failure::CompileTime : $this->rule->failure();
    }

    /**
     * A new refusal whose message is $prefix followed by this one's, with this one's rule and flags.
     */
    public function wrap(string $prefix, bool $escalate = false, bool $overApproximate = false): self
    {
        return new self(
            $this->rule,
            $prefix . $this->getMessage(),
            $this->escalated || $escalate,
            $this->overApproximated || $overApproximate,
            $this->memoizable,
            $this,
        );
    }
}
