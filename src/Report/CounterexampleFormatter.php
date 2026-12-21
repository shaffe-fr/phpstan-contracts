<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\PhpRound;

final class CounterexampleFormatter
{
    public function __construct(private readonly ValueFormatter $values)
    {
    }

    /**
     * Whether a counterexample holds a list or a map too long to print, in the form that is not a PHP literal.
     */
    public function isTruncated(string $text): bool
    {
        return str_contains($text, ValueFormatter::LONG_LIST) || str_contains($text, ValueFormatter::LONG_MAP);
    }

    /**
     * @param array<string, string|list<mixed>> $values
     */
    public function format(Encoding $encoding, array $values, bool $withResult): string
    {
        // The inputs print only the fields the proof reads: the others can hold any value of their type.
        $eliding = $this->values->eliding($encoding->fieldReads());
        $inputs = array_map(
            fn ($input): string => sprintf('$%s = %s', $input->phpName, $eliding->format($input->sort, $values[$input->smtName] ?? null, $input->smtName, $values)),
            $encoding->inputs,
        );

        $text = $inputs === [] ? 'no parameters' : implode(', ', $inputs);
        $round = $encoding->roundAlgorithm === null ? null : PhpRound::describe((int) $this->values->format($encoding->roundAlgorithm->sort, $values[$encoding->roundAlgorithm->smtName] ?? null));
        if ($round !== null) {
            $text .= ', on ' . $round;
        }

        if (!$withResult || $encoding->result === null) {
            return $text;
        }

        $text .= sprintf(' => $result = %s', $this->values->format($encoding->result->sort, $values[$encoding->result->smtName] ?? null, $encoding->result->smtName, $values));

        foreach ($encoding->returnMarkers as $marker) {
            if (($values[$marker->smtName] ?? null) === 'true') {
                $text .= sprintf(' (return at line %d)', $marker->line);
            }
        }

        return $text;
    }
}
