<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

/**
 * One check of a method, interpreted from the answer of the solver for one group of platforms.
 *
 * The identity of a check is its identifier, its line and its description (the sentence that precedes
 * `Counterexample:`). It is the same whatever the verdict, so that the answers of several groups for
 * the same check can be put side by side ({@see PlatformReport}). Every verdict carries it, the proven
 * ones too, since "proven on Linux" is a statement about a check.
 */
final readonly class Finding
{
    private function __construct(
        public FindingVerdict $verdict,
        public string $identifier,
        public int $line,
        public string $description,
        public ?string $counterexample,
        public ?string $message,
    ) {
    }

    /**
     * @param string $identifier the identifier the check is reported under when it is refuted
     */
    public static function proven(string $identifier, int $line, string $description): self
    {
        return new self(FindingVerdict::Proven, $identifier, $line, $description, null, null);
    }

    /**
     * @param string $identifier the identifier the check is reported under
     * @param string $counterexample the values of the counterexample, as printed after `Counterexample:`
     */
    public static function refuted(string $identifier, int $line, string $description, string $counterexample): self
    {
        return new self(FindingVerdict::Refuted, $identifier, $line, $description, $counterexample, null);
    }

    /**
     * @param string $identifier the identifier the check is reported under when it is refuted
     * @param string $message the whole message of the `contracts.unknown` error, which starts with `Not proven:`
     */
    public static function unknown(string $identifier, int $line, string $description, string $message): self
    {
        return new self(FindingVerdict::Unknown, $identifier, $line, $description, null, $message);
    }

    public static function contradictory(int $line): self
    {
        return new self(FindingVerdict::Contradictory, 'contracts.contradictoryRequires', $line, 'The assumptions of the method have no solution.', null, null);
    }

    /**
     * The identity of the check, the same for every verdict.
     */
    public function key(): string
    {
        return $this->identifier . "\0" . $this->line . "\0" . $this->description;
    }
}
