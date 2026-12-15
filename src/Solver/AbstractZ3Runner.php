<?php

declare(strict_types=1);

namespace PhpstanContracts\Solver;

use InvalidArgumentException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * What every Z3 runner shares: the limits, the budget, the proof cache, and the split,
 * whose cases always run in disposable parallel processes.
 *
 * The two concrete runners differ only in how the plain `run()` scripts reach Z3:
 * {@see Z3Runner} starts a process for each one, {@see PersistentZ3Runner} asks a single
 * process that stays alive, a `(reset)` between the scripts.
 */
abstract class AbstractZ3Runner implements CheckRunner
{
    protected const MAXIMUM_TIMEOUT_MS = 86_400_000;

    protected const MAXIMUM_CHECKS = 100_000;

    protected const MAXIMUM_PARALLELISM = 1000;

    /** Z3 processes per case of a split, each with its own random seed: the time Z3 takes has a heavy tail. */
    public const SEEDS = 2;

    /** Z3 options of a case of a split. The first only changes how Z3 searches a non-linear problem, never what an answer means. */
    protected const SPLIT_OPTIONS = ['smt.arith.nl.horner=false'];

    protected Z3OutputParser $parser;

    private ?string $resolvedBinary = null;

    /** @var int<1, 86400000> */
    protected readonly int $timeoutMs;

    /** @var int<1, 1000> */
    protected readonly int $parallelism;

    /**
     * @param int|null $parallelism the most Z3 processes that run at once for the cases of a split, `min(4, CPU cores)` when null
     */
    public function __construct(
        protected readonly string $binary = 'z3',
        int $timeoutMs = 10000,
        protected readonly ProofCache $cache = new ProofCache(null),
        ?int $parallelism = null,
        protected readonly Clock $clock = new SystemClock(),
        protected readonly RunBudget $runBudget = new RunBudget(),
    ) {
        if ($timeoutMs < 1 || $timeoutMs > self::MAXIMUM_TIMEOUT_MS) {
            throw new InvalidArgumentException(sprintf('The solver timeout must be between 1 and %d milliseconds, %d given.', self::MAXIMUM_TIMEOUT_MS, $timeoutMs));
        }
        $parallelism ??= min(4, CpuCores::count());
        if ($parallelism < 1 || $parallelism > self::MAXIMUM_PARALLELISM) {
            throw new InvalidArgumentException(sprintf('The parallelism must be between 1 and %d, %d given.', self::MAXIMUM_PARALLELISM, $parallelism));
        }

        $this->timeoutMs = $timeoutMs;
        $this->parallelism = $parallelism;
        $this->parser = new Z3OutputParser();
    }

    public function runSplit(string $original, array $cases, array $scripts, ?int $deadlineMs = null): SplitOutcome
    {
        if ($cases === [] || count($cases) !== count($scripts)) {
            throw new InvalidArgumentException('A split needs one script per case.');
        }

        $binary = $this->locate();
        $this->assertRunBudget();
        $started = $this->clock->nowMs();
        try {
            [$answers, $cut] = $this->race($binary, $scripts, $deadlineMs);
        } finally {
            $this->runBudget->spend($this->clock->nowMs() - $started);
        }
        $outcome = SplitOutcome::combine($cases, $answers, $cut);

        if ($outcome->result->verdict !== Verdict::Unknown && $this->cache->isEnabled()) {
            $this->cache->put($this->cache->key($binary, $original), [$outcome->result]);
        }

        return $outcome;
    }

    /**
     * @param list<string> $scripts
     * @return array{array<int, SolverResult>, bool} the decided cases by position, and whether the deadline left a case without an answer it could have had
     */
    private function race(string $binary, array $scripts, ?int $deadlineMs): array
    {
        // Every case gets its first seed before any case gets its second, so a low parallelism
        // spends its processes on the cases rather than on a second try of the first one.
        $queue = [];
        for ($seed = 0; $seed < self::SEEDS; ++$seed) {
            foreach (array_keys($scripts) as $case) {
                $queue[] = [$case, $seed];
            }
        }

        /** @var array<int, string> $inputFiles one script file per case, shared across seeds */
        $inputFiles = [];
        /** @var array<int, SolverResult> $answers */
        $answers = [];
        /** @var array<int, true> $cutCases the cases that the deadline kept from a full try */
        $cutCases = [];
        /** @var array<int, array{resource, string, string, int, bool, bool, int}> $running proc, outFile, errFile, case, capped, cutByBudget, killAtNs */
        $running = [];
        $pollStarted = hrtime(true);
        try {
            while ($queue !== [] || $running !== []) {
                while ($queue !== [] && count($running) < $this->parallelism) {
                    [$case, $seed] = array_shift($queue);
                    if (isset($answers[$case])) {
                        continue;
                    }
                    $remaining = $this->remaining($deadlineMs);
                    if ($remaining !== null && $remaining <= 0) {
                        $cutCases[$case] = true;
                        continue;
                    }
                    $limit = $remaining === null ? $this->timeoutMs : min($this->timeoutMs, $remaining);
                    $full = TimeLimits::processSeconds($limit, 1) * 1000;
                    $killMs = $remaining === null ? $full : TimeLimits::killMs($limit, 1, min($remaining, self::MAXIMUM_TIMEOUT_MS));

                    if (!isset($inputFiles[$case])) {
                        $inputFiles[$case] = $this->writeTempFile('contracts-z3-in-', $scripts[$case]);
                    }
                    $outFile = $this->createTempFile('contracts-z3-out-');
                    $errFile = $this->createTempFile('contracts-z3-err-');
                    $command = [
                        $binary, '-in', '-smt2', '-t:' . $limit, ...self::SPLIT_OPTIONS,
                        'smt.random_seed=' . $seed, 'sat.random_seed=' . $seed,
                    ];
                    $proc = $this->spawnDisposable($command, $inputFiles[$case], $outFile, $errFile);
                    $running[] = [$proc, $outFile, $errFile, $case, $limit < $this->timeoutMs, $killMs < $full, hrtime(true) + $killMs * 1_000_000];
                    $pollStarted = hrtime(true);
                }

                $now = hrtime(true);
                foreach ($running as $position => [$proc, $outFile, $errFile, $case, $capped, $cutByBudget, $killAt]) {
                    if (isset($answers[$case])) {
                        self::stopDisposable($proc, $outFile, $errFile);
                        unset($running[$position]);
                        continue;
                    }
                    if (!proc_get_status($proc)['running']) {
                        proc_close($proc);
                        $output = (string) @file_get_contents($outFile);
                        @unlink($outFile);
                        @unlink($errFile);
                        unset($running[$position]);
                        try {
                            $result = $this->parser->parse($output, 1)[0];
                        } catch (SolverFailure) {
                            continue;
                        }
                        if ($result->verdict === Verdict::Unknown) {
                            if ($capped) {
                                $cutCases[$case] = true;
                            }
                            continue;
                        }
                        $answers[$case] = $result;
                        if ($result->verdict === Verdict::Sat) {
                            return [$answers, false];
                        }
                        continue;
                    }
                    if ($now >= $killAt) {
                        self::stopDisposable($proc, $outFile, $errFile);
                        unset($running[$position]);
                        if ($cutByBudget) {
                            $cutCases[$case] = true;
                        }
                    }
                }

                if ($running !== []) {
                    self::pause($pollStarted);
                }
            }
        } finally {
            foreach ($running as [$proc, $outFile, $errFile]) {
                self::stopDisposable($proc, $outFile, $errFile);
            }
            foreach ($inputFiles as $file) {
                @unlink($file);
            }
        }

        return [$answers, array_diff_key($cutCases, $answers) !== []];
    }

    /**
     * Runs one disposable Z3 process directly via `proc_open` with file redirection on stdin,
     * stdout and stderr — avoiding `cmd.exe` on Windows and pipe deadlocks everywhere.
     *
     * @param list<string> $command
     * @return array{string, bool} stdout and whether the process was killed at `$killMs`
     */
    protected function runDisposable(array $command, string $script, int $killMs): array
    {
        $inFile = $this->writeTempFile('contracts-z3-in-', $script);
        $outFile = $this->createTempFile('contracts-z3-out-');
        $errFile = $this->createTempFile('contracts-z3-err-');
        $proc = null;
        try {
            $proc = $this->spawnDisposable($command, $inFile, $outFile, $errFile);
            $started = hrtime(true);
            $killAt = $started + $killMs * 1_000_000;
            $timedOut = false;

            while (proc_get_status($proc)['running']) {
                if (hrtime(true) >= $killAt) {
                    proc_terminate($proc);
                    $timedOut = true;
                    break;
                }
                self::pause($started);
            }

            proc_close($proc);
            $proc = null;

            return [(string) @file_get_contents($outFile), $timedOut];
        } finally {
            if ($proc !== null) {
                if (proc_get_status($proc)['running']) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
            @unlink($inFile);
            @unlink($outFile);
            @unlink($errFile);
        }
    }

    /**
     * Adaptive wait between file/process polls: avoids paying the ~15.6 ms Windows timer tick on
     * answers that arrive within a few milliseconds, then sleeps 1 ms for longer queries.
     */
    protected static function pause(int $startedNs): void
    {
        $elapsedNs = hrtime(true) - $startedNs;
        if (PHP_OS_FAMILY === 'Windows') {
            if ($elapsedNs < 3_000_000) {
                return;
            }
            usleep(1000);

            return;
        }

        usleep($elapsedNs < 20_000_000 ? 200 : 1000);
    }

    /**
     * @param list<string> $command
     * @return resource
     */
    private function spawnDisposable(array $command, string $inFile, string $outFile, string $errFile)
    {
        $proc = proc_open(
            $command,
            [
                0 => ['file', $inFile, 'r'],
                1 => ['file', $outFile, 'w'],
                2 => ['file', $errFile, 'w'],
            ],
            $pipes,
        );
        if (!is_resource($proc)) {
            @unlink($outFile);
            @unlink($errFile);
            throw new SolverFailure('The Z3 process could not be started.');
        }

        return $proc;
    }

    /**
     * @param resource $proc
     */
    private static function stopDisposable($proc, string $outFile, string $errFile): void
    {
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc);
        }
        proc_close($proc);
        @unlink($outFile);
        @unlink($errFile);
    }

    private function createTempFile(string $prefix): string
    {
        $file = tempnam(sys_get_temp_dir(), $prefix);
        if ($file === false) {
            throw new SolverFailure('A temporary file for the Z3 process could not be created.');
        }

        return $file;
    }

    private function writeTempFile(string $prefix, string $contents): string
    {
        $file = $this->createTempFile($prefix);
        if (file_put_contents($file, $contents) !== strlen($contents)) {
            @unlink($file);
            throw new SolverFailure('The script for the Z3 process could not be written.');
        }

        return $file;
    }

    protected function locate(): string
    {
        if ($this->resolvedBinary !== null) {
            return $this->resolvedBinary;
        }

        if (is_file($this->binary)) {
            return $this->resolvedBinary = $this->binary;
        }

        if ($this->binary === 'z3' && ($installed = Z3Installer::installedBinary()) !== null) {
            return $this->resolvedBinary = $installed;
        }

        return $this->resolvedBinary = (new ExecutableFinder())->find($this->binary)
            ?? throw new SolverFailure(sprintf(
                'Z3 executable "%s" not found. Run vendor/bin/phpstan-contracts-install-z3, install Z3 yourself, or set parameters.contracts.z3Binary.',
                $this->binary,
            ));
    }

    public function cacheEnabled(): bool
    {
        return $this->cache->isEnabled();
    }

    public function cached(string $script, int $checkCount): ?array
    {
        if (!$this->cache->isEnabled()) {
            return null;
        }

        return $this->cache->get($this->cache->key($this->locate(), $script), $checkCount);
    }

    public function isRemembered(string $script, int $methodBudgetMs): bool
    {
        return $this->cache->isEnabled()
            && $this->cache->isUndecided($this->cache->undecidedKey($this->locate(), $script, $this->timeoutMs, $methodBudgetMs));
    }

    public function remember(string $script, int $methodBudgetMs): void
    {
        if ($this->cache->isEnabled()) {
            $this->cache->markUndecided($this->cache->undecidedKey($this->locate(), $script, $this->timeoutMs, $methodBudgetMs));
        }
    }

    /**
     * @param list<int> $skipped
     * @return list<SolverResult> every check is `unknown`: remembered for the skipped ones, cut by the budget for the others
     */
    protected function unanswered(int $checkCount, array $skipped): array
    {
        $results = [];
        for ($index = 0; $index < $checkCount; ++$index) {
            $results[] = new SolverResult(Verdict::Unknown, [], in_array($index, $skipped, true) ? UnknownReason::Remembered : UnknownReason::Budget);
        }

        return $results;
    }

    protected function remaining(?int $deadlineMs): ?int
    {
        return $deadlineMs === null ? null : $deadlineMs - $this->clock->nowMs();
    }

    protected function assertRunBudget(): void
    {
        if ($this->runBudget->isExhausted()) {
            throw new RunBudgetExhausted($this->runBudget->spentMs(), $this->runBudget->limitMs);
        }
    }
}
