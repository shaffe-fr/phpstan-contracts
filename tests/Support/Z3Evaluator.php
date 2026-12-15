<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support;

use PhpstanContracts\Smt\SExpr;
use PhpstanContracts\Solver\ScriptRenderer;
use ReflectionClassConstant;
use RuntimeException;

/**
 * Asks Z3 to evaluate closed terms, with the same prelude as the real scripts.
 * Used to compare the SMT meaning of an operation with what PHP computes.
 *
 * Keeps one persistent Z3 process per binary, resetting it between evaluations with `(reset)`
 * so tests avoid spawning hundreds of Z3 processes while staying isolated.
 */
final class Z3Evaluator
{
    private const END_MARKER = '@@END';

    private const MAX_OUTPUT_BYTES = 32 * 1024 * 1024;

    /**
     * @var array<string, array{proc: resource, stdin: resource, outHandle: resource, outFile: string, errFile: string, scriptFile: string, outOffset: int}>
     */
    private static array $sessions = [];

    private static bool $shutdownRegistered = false;

    public function __construct(private readonly string $binary)
    {
    }

    /**
     * @param list<string> $terms closed SMT-LIB terms
     * @param list<string> $declarations datatype declarations the terms need, as ScriptRenderer::declarations() writes them
     * @return list<string|list<mixed>> the simplified value of each term, in order
     */
    public function evaluate(array $terms, array $declarations = []): array
    {
        $body = implode("\n", $declarations) . "\n" . implode("\n", array_map(static fn (string $term): string => '(simplify ' . $term . ')', $terms)) . "\n";
        $output = $this->ask($body);

        $values = SExpr::parse($output);
        if (count($values) !== count($terms)) {
            throw new RuntimeException(sprintf(
                "Z3 returned %d values for %d terms.\n%s",
                count($values),
                count($terms),
                substr($output, 0, 600),
            ));
        }

        return $values;
    }

    /**
     * Whether each closed formula is valid, which is its negation being unsatisfiable. Terms with
     * quantifiers and unconstrained constants are not reduced by `simplify`, but they can be decided.
     *
     * @param list<string> $formulas closed boolean SMT-LIB terms
     * @param list<string> $declarations datatypes as ScriptRenderer::declarations() writes them, then any constants the formulas hold for
     * @param list<string> $afterPrelude definitions that use the functions of the prelude
     * @return list<bool>
     */
    public function holds(array $formulas, array $declarations = [], array $afterPrelude = []): array
    {
        $checks = array_map(static fn (string $formula): string => "(push 1)\n(assert (not " . $formula . "))\n(check-sat)\n(pop 1)", $formulas);
        $body = implode("\n", $declarations) . "\n" . implode("\n", $afterPrelude) . "\n" . implode("\n", $checks) . "\n";
        $output = $this->ask($body);

        $answers = preg_split('/\s+/', trim($output)) ?: [];
        if (count($answers) !== count($formulas)) {
            throw new RuntimeException(sprintf(
                "Z3 returned %d answers for %d formulas.\n%s",
                count($answers),
                count($formulas),
                substr($output, 0, 600),
            ));
        }

        return array_map(static fn (string $answer): bool => $answer === 'unsat', $answers);
    }

    private function ask(string $body): string
    {
        $session = &self::session($this->binary);
        if ($session['outOffset'] > self::MAX_OUTPUT_BYTES || !proc_get_status($session['proc'])['running']) {
            self::destroySession($this->binary);
            $session = &self::session($this->binary);
        }

        $prelude = (string) (new ReflectionClassConstant(ScriptRenderer::class, 'PRELUDE'))->getValue();
        $script = $prelude . "\n" . $body;
        if (file_put_contents($session['scriptFile'], $script) !== strlen($script)) {
            self::destroySession($this->binary);
            throw new RuntimeException('Could not write the Z3Evaluator script.');
        }

        $includePath = str_replace('\\', '/', $session['scriptFile']);
        $pending = "(reset)\n"
            . '(include "' . str_replace('"', '""', $includePath) . '")' . "\n"
            . '(echo "' . self::END_MARKER . '")' . "\n";

        $started = hrtime(true);
        $deadline = $started + 120_000_000_000;
        $output = '';
        for (;;) {
            if ($pending !== '') {
                $n = @fwrite($session['stdin'], $pending);
                if ($n !== false && $n > 0) {
                    $pending = substr($pending, $n);
                }
            }

            $chunk = stream_get_contents($session['outHandle'], -1, $session['outOffset']);
            if (is_string($chunk) && $chunk !== '') {
                $session['outOffset'] += strlen($chunk);
                $output .= $chunk;
            }

            if (preg_match('/^' . self::END_MARKER . '\r?\n/m', $output, $marker, PREG_OFFSET_CAPTURE) === 1) {
                return substr($output, 0, $marker[0][1]);
            }

            if (!proc_get_status($session['proc'])['running']) {
                self::destroySession($this->binary);
                throw new RuntimeException('Z3Evaluator process exited unexpectedly: ' . substr($output, 0, 600));
            }

            if (hrtime(true) >= $deadline) {
                self::destroySession($this->binary);
                throw new RuntimeException('Z3Evaluator timed out after 120 s.');
            }

            $elapsed = hrtime(true) - $started;
            if (PHP_OS_FAMILY === 'Windows') {
                if ($elapsed >= 3_000_000) {
                    usleep(1000);
                }
            } else {
                usleep($elapsed < 20_000_000 ? 200 : 1000);
            }
        }
    }

    /**
     * @return array{proc: resource, stdin: resource, outHandle: resource, outFile: string, errFile: string, scriptFile: string, outOffset: int}
     */
    private static function &session(string $binary): array
    {
        if (isset(self::$sessions[$binary])) {
            return self::$sessions[$binary];
        }

        $outFile = tempnam(sys_get_temp_dir(), 'z3eval-out-');
        $errFile = tempnam(sys_get_temp_dir(), 'z3eval-err-');
        $scriptFile = tempnam(sys_get_temp_dir(), 'z3eval-in-');
        if ($outFile === false || $errFile === false || $scriptFile === false) {
            foreach ([$outFile, $errFile, $scriptFile] as $file) {
                if ($file !== false) {
                    @unlink($file);
                }
            }
            throw new RuntimeException('Could not create temporary files for Z3Evaluator.');
        }

        $proc = proc_open(
            [$binary, '-in', '-smt2'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $outFile, 'w'],
                2 => ['file', $errFile, 'w'],
            ],
            $pipes,
        );
        if (!is_resource($proc)) {
            @unlink($outFile);
            @unlink($errFile);
            @unlink($scriptFile);
            throw new RuntimeException('Could not start Z3Evaluator process.');
        }

        $outHandle = fopen($outFile, 'r');
        if (!is_resource($outHandle)) {
            fclose($pipes[0]);
            proc_terminate($proc);
            proc_close($proc);
            @unlink($outFile);
            @unlink($errFile);
            @unlink($scriptFile);
            throw new RuntimeException('Could not open Z3Evaluator output file.');
        }

        self::$sessions[$binary] = [
            'proc' => $proc,
            'stdin' => $pipes[0],
            'outHandle' => $outHandle,
            'outFile' => $outFile,
            'errFile' => $errFile,
            'scriptFile' => $scriptFile,
            'outOffset' => 0,
        ];

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                foreach (array_keys(self::$sessions) as $key) {
                    self::destroySession($key);
                }
            });
        }

        return self::$sessions[$binary];
    }

    private static function destroySession(string $binary): void
    {
        if (!isset(self::$sessions[$binary])) {
            return;
        }
        $session = self::$sessions[$binary];
        unset(self::$sessions[$binary]);

        fclose($session['stdin']);
        if (proc_get_status($session['proc'])['running']) {
            proc_terminate($session['proc']);
        }
        proc_close($session['proc']);
        fclose($session['outHandle']);
        @unlink($session['outFile']);
        @unlink($session['errFile']);
        @unlink($session['scriptFile']);
    }

    /**
     * @param string|list<mixed> $value
     */
    public static function integer(string|array $value): string
    {
        if (is_array($value) && count($value) === 2 && $value[0] === '-' && is_string($value[1])) {
            return '-' . $value[1];
        }

        return is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * The bit pattern of an SMT floating-point value, as hexadecimal, with one pattern for every NaN.
     *
     * @param string|list<mixed> $value
     */
    public static function floatBits(string|array $value): string
    {
        if (is_array($value) && ($value[0] ?? null) === '_') {
            return match ($value[1] ?? null) {
                'NaN' => 'nan',
                '+oo' => bin2hex(pack('E', INF)),
                '-oo' => bin2hex(pack('E', -INF)),
                '+zero' => bin2hex(pack('E', 0.0)),
                '-zero' => bin2hex(pack('E', -0.0)),
                default => throw new RuntimeException('Unknown float value ' . json_encode($value)),
            };
        }

        if (is_array($value) && ($value[0] ?? null) === 'fp') {
            $bits = static fn (string $literal): int => str_starts_with($literal, '#b')
                ? (int) bindec(substr($literal, 2))
                : (int) hexdec(substr($literal, 2));

            return bin2hex(pack('J', ($bits((string) $value[1]) << 63) | ($bits((string) $value[2]) << 52) | $bits((string) $value[3])));
        }

        throw new RuntimeException('Not a float value: ' . json_encode($value));
    }

    public static function phpFloatBits(float $value): string
    {
        return is_nan($value) ? 'nan' : bin2hex(pack('E', $value));
    }
}
