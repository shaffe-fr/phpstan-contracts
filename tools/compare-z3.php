#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Compares two Z3 binaries on the questions this package really asks.
 *
 * The scripts are captured by analysing examples/ and tests/Fixtures/ with a stand-in `z3` that records what it
 * receives before handing it to the reference binary. Both binaries then answer every script, one process at a
 * time. See docs/testing.md.
 */

use PhpstanContracts\Solver\Z3Installer;

require __DIR__ . '/../vendor/autoload.php';

const USAGE = <<<'TXT'
    Usage: php tools/compare-z3.php <candidate-z3> [options]

      --reference=<z3>   the binary to compare with (default: the installed Z3)
      --scripts=<dir>    ask the *.smt2 files of this directory instead of capturing them
      --work=<dir>       where scripts and binaries are copied (default: the temporary directory)
      --timeout=<ms>     limit of one check (default: 10000)
      --limit=<n>        only the first n scripts, to try the tool

    Run it on a machine that does nothing else: the report says when the speed of the machine varied.
    The exit code is 1 when the candidate contradicts the reference or stably loses a check.

    TXT;

/** The wall-clock limit of a whole script, in seconds: Z3 enforces it itself, so nothing has to poll. */
const SCRIPT_SECONDS = 60;

/** How often a changed verdict is asked again before it is believed. */
const REPLAYS = 3;

/** A question that costs some hundred milliseconds of pure CPU: how long it takes tells how fast the machine is. */
const CALIBRATION = <<<'SMT'
    (declare-const x (_ BitVec 18))
    (declare-const y (_ BitVec 18))
    (assert (= (bvmul ((_ zero_extend 18) x) ((_ zero_extend 18) y)) (_ bv68718952447 36)))
    (assert (bvugt x (_ bv1 18)))
    (assert (bvugt y (_ bv1 18)))
    (check-sat)
    SMT;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}

function directory(string $path): string
{
    if (!is_dir($path) && !mkdir($path, 0o777, true) && !is_dir($path)) {
        fail('Cannot create ' . $path);
    }

    return $path;
}

/**
 * Copies a binary and the libraries beside it, so that both sides start from the same kind of place.
 */
function localCopy(string $binary, string $into): string
{
    if (!is_file($binary)) {
        fail('No such Z3 binary: ' . $binary);
    }
    directory($into);
    $libraries = preg_grep('/\.(dll|dylib|so(\.[0-9.]+)?)$/i', scandir(dirname($binary)) ?: []) ?: [];
    foreach ([basename($binary), ...$libraries] as $file) {
        if (!@copy(dirname($binary) . '/' . $file, $into . '/' . $file)) {
            fail('Cannot copy ' . $file . ' into ' . $into . ': is another comparison running?');
        }
    }
    $copy = $into . '/' . basename($binary);
    chmod($copy, 0o755);

    return $copy;
}

/**
 * Analyses the examples and the fixtures, and records every script that reaches the solver.
 */
function capture(string $root, string $work, string $reference): string
{
    $scripts = directory($work . '/scripts');
    array_map(unlink(...), glob($scripts . '/*.smt2') ?: []);

    $proxy = $work . '/proxy.php';
    file_put_contents($proxy, sprintf(<<<'PHP'
        <?php
        $script = stream_get_contents(STDIN);
        $file = %s . '/' . md5($script) . '.smt2';
        file_put_contents($file, $script, LOCK_EX);
        $process = proc_open([%s, ...array_slice($argv, 1)], [0 => ['file', $file, 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        exit(is_resource($process) ? proc_close($process) : 1);
        PHP, var_export($scripts, true), var_export($reference, true)));

    if (PHP_OS_FAMILY === 'Windows') {
        $standIn = $work . '/z3-recorder.cmd';
        file_put_contents($standIn, sprintf("@\"%s\" \"%s\" %%*\r\n", PHP_BINARY, $proxy));
    } else {
        $standIn = $work . '/z3-recorder';
        file_put_contents($standIn, sprintf("#!/bin/sh\nexec %s %s \"\$@\"\n", escapeshellarg(PHP_BINARY), escapeshellarg($proxy)));
        chmod($standIn, 0o755);
    }

    // NEON reads forward slashes on every system.
    $path = static fn (string $file): string => "'" . str_replace('\\', '/', $file) . "'";
    $config = $work . '/capture.neon';
    file_put_contents($config, implode("\n", [
        'includes:',
        '    - ' . $path($root . '/extension.neon'),
        'parameters:',
        '    level: 0',
        '    tmpDir: ' . $path($work . '/phpstan'),
        '    resultCachePath: ' . $path($work . '/phpstan/result-cache.php'),
        '    paths:',
        '        - ' . $path($root . '/examples'),
        '        - ' . $path($root . '/tests/Fixtures'),
        '    contracts:',
        '        z3Binary: ' . $path($standIn),
        '        persistentSolver: false',
        '        cacheDirectory: null',
        '        rememberUndecided: false',
        '',
    ]));
    if (is_file($work . '/phpstan/result-cache.php')) {
        unlink($work . '/phpstan/result-cache.php');
    }

    echo "Capturing the scripts: a full analysis of examples/ and tests/Fixtures/, this takes a while.\n";
    $log = $work . '/capture.log';
    $process = proc_open(
        [PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '-c', $config, '--no-progress', '--no-ansi', '--error-format=raw', '--memory-limit=2G'],
        [1 => ['file', $log, 'w'], 2 => ['file', $work . '/capture.errors.log', 'w']],
        $pipes,
        $root,
    );
    // The fixtures hold errors on purpose, so the exit code says nothing: what counts is what was recorded.
    if (!is_resource($process)) {
        fail('PHPStan could not be started.');
    }
    proc_close($process);
    if ((glob($scripts . '/*.smt2') ?: []) === []) {
        fail('Nothing was captured, see ' . $log);
    }

    return $scripts;
}

/**
 * @return array{seconds: float, verdicts: array<int, string>}
 */
function ask(string $binary, string $script, int $timeoutMs, string $work): array
{
    $in = $work . '/in.smt2';
    $out = $work . '/out.txt';
    file_put_contents($in, $script);

    $started = hrtime(true);
    $process = proc_open(
        [$binary, '-smt2', '-t:' . $timeoutMs, '-T:' . SCRIPT_SECONDS, $in],
        // Z3 reports its errors on stdout, as `(error ...)` lines.
        [1 => ['file', $out, 'w'], 2 => ['file', $work . '/err.txt', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        fail('Cannot start ' . $binary);
    }
    proc_close($process);
    $seconds = (hrtime(true) - $started) / 1e9;

    $verdicts = [];
    $check = null;
    foreach (file($out, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if (preg_match('/^@@(\d+)$/', $line, $marker) === 1) {
            $check = (int) $marker[1];
            $verdicts[$check] = 'none';
        } elseif ($check !== null && $verdicts[$check] === 'none' && in_array($line, ['sat', 'unsat', 'unknown', 'timeout'], true)) {
            $verdicts[$check] = $line === 'timeout' ? 'unknown' : $line;
        }
    }

    return ['seconds' => $seconds, 'verdicts' => $verdicts];
}

function decided(?string $verdict): bool
{
    return $verdict === 'sat' || $verdict === 'unsat';
}

/**
 * @param non-empty-list<float> $values
 */
function median(array $values): float
{
    sort($values);

    return $values[intdiv(count($values), 2)];
}

$arguments = array_slice($argv ?? [], 1);
$options = [];
$candidate = null;
foreach ($arguments as $argument) {
    if (preg_match('/^--(reference|scripts|work|timeout|limit)=(.+)$/', $argument, $match) === 1) {
        $options[$match[1]] = $match[2];
    } elseif ($candidate === null && !str_starts_with($argument, '-')) {
        $candidate = $argument;
    } else {
        fail(USAGE);
    }
}
if ($candidate === null) {
    fail(USAGE);
}

$root = dirname(__DIR__);
$work = directory($options['work'] ?? sys_get_temp_dir() . '/phpstan-contracts-z3-compare');
$installed = $options['reference'] ?? Z3Installer::installedBinary() ?? fail('No installed Z3: run bin/phpstan-contracts-install-z3, or pass --reference.');
$timeoutMs = max(1, (int) ($options['timeout'] ?? 10000));

$binaries = ['reference' => localCopy($installed, $work . '/reference'), 'candidate' => localCopy($candidate, $work . '/candidate')];
foreach ($binaries as $side => $binary) {
    echo str_pad($side, 10), trim((string) shell_exec(escapeshellarg($binary) . ' --version 2>&1')), "\n";
}

$directory = $options['scripts'] ?? capture($root, $work, $binaries['reference']);
$files = glob($directory . '/*.smt2') ?: [];
if (isset($options['limit'])) {
    $files = array_slice($files, 0, max(1, (int) $options['limit']));
}
if ($files === []) {
    fail('No *.smt2 file in ' . $directory);
}

$read = static fn (string $file): string => (string) preg_replace('/^\(set-option :timeout \d+\)\R/', '', (string) file_get_contents($file));
$calibrate = static fn (): float => median(array_map(
    static fn (): float => ask($binaries['reference'], CALIBRATION, 60000, $work)['seconds'],
    range(1, 5),
));

$results = [];
$speeds = [$calibrate()];
foreach ($files as $position => $file) {
    $script = $read($file);
    // Alternate which side goes first, so that neither always pays for a cold cache.
    foreach ($position % 2 === 0 ? ['reference', 'candidate'] : ['candidate', 'reference'] as $side) {
        $results[$file][$side] = ask($binaries[$side], $script, $timeoutMs, $work);
    }
    if (($position + 1) % 50 === 0 || $position + 1 === count($files)) {
        $speeds[] = $calibrate();
        printf("%d / %d\n", $position + 1, count($files));
    }
}

$checks = 0;
$decidedBy = ['reference' => 0, 'candidate' => 0];
$changed = [];
$contradictions = [];
foreach ($results as $file => $sides) {
    foreach ($sides['reference']['verdicts'] + $sides['candidate']['verdicts'] as $check => $unused) {
        $reference = $sides['reference']['verdicts'][$check] ?? null;
        $new = $sides['candidate']['verdicts'][$check] ?? null;
        ++$checks;
        $decidedBy['reference'] += (int) decided($reference);
        $decidedBy['candidate'] += (int) decided($new);
        if (decided($reference) && decided($new) && $reference !== $new) {
            $contradictions[] = sprintf('%s check %d: %s, candidate says %s', basename($file), $check, $reference, $new);
        } elseif (decided($reference) !== decided($new)) {
            $changed[$file][] = $check;
        }
    }
}

$stable = ['lost' => [], 'gained' => []];
$unstable = 0;
foreach ($changed as $file => $positions) {
    $script = $read($file);
    $replays = [];
    foreach ($binaries as $side => $binary) {
        for ($i = 0; $i < REPLAYS; ++$i) {
            $replays[$side][] = ask($binary, $script, $timeoutMs, $work)['verdicts'];
        }
    }
    foreach ($positions as $check) {
        $count = array_map(
            static fn (array $runs): int => count(array_filter($runs, static fn (array $verdicts): bool => decided($verdicts[$check] ?? null))),
            $replays,
        );
        $label = sprintf('%s check %d', basename($file), $check);
        if ($count['reference'] === REPLAYS && $count['candidate'] === 0) {
            $stable['lost'][] = $label;
        } elseif ($count['candidate'] === REPLAYS && $count['reference'] === 0) {
            $stable['gained'][] = $label;
        } else {
            ++$unstable;
        }
    }
}

$seconds = static fn (string $side): array => array_values(array_map(static fn (array $sides): float => $sides[$side]['seconds'], $results));
$ratios = array_values(array_map(static fn (array $sides): float => $sides['candidate']['seconds'] / $sides['reference']['seconds'], $results));
$extra = array_map(static fn (array $sides): float => $sides['candidate']['seconds'] - $sides['reference']['seconds'], $results);
arsort($extra);

printf("\n%d scripts, %d checks, scripts in %s\n", count($results), $checks, $directory);
foreach ($decidedBy as $side => $count) {
    printf("%-10s decided %d, %.0f s in total, median %.0f ms\n", $side, $count, array_sum($seconds($side)), median($seconds($side)) * 1000);
}
printf("median of candidate / reference per script: %.3f\n", median($ratios));
printf("contradictions: %d, stably lost: %d, stably gained: %d, changed but unstable: %d\n", count($contradictions), count($stable['lost']), count($stable['gained']), $unstable);
foreach (['CONTRADICTION' => $contradictions, 'lost' => $stable['lost'], 'gained' => $stable['gained']] as $label => $lines) {
    foreach ($lines as $line) {
        printf("  %s %s\n", $label, $line);
    }
}
echo "largest slowdowns:\n";
foreach (array_slice($extra, 0, 5, true) as $file => $difference) {
    printf("  %s %.1f s -> %.1f s\n", basename($file), $results[$file]['reference']['seconds'], $results[$file]['candidate']['seconds']);
}
// One short spike does not spoil a run of this length: warn when more than one calibration in ten was slow.
$fastest = min($speeds);
$slow = count(array_filter($speeds, static fn (float $speed): bool => $speed > 1.25 * $fastest));
if ($slow > count($speeds) / 10) {
    printf("\nWARNING: %d of %d calibrations were more than 25%% slower than the fastest, do not trust the times.\n", $slow, count($speeds));
}

exit($contradictions === [] && $stable['lost'] === [] ? 0 : 1);
