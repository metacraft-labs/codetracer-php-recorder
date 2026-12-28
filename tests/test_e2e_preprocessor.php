<?php
/**
 * E2E test for the preprocessor path:
 * Instrument PHP files -> run instrumented code -> verify trace events.
 */

require_once __DIR__ . '/../src/instrumenter.php';

$testCount = 0;
$passCount = 0;
$failCount = 0;

function assert_true($val, $msg) {
    global $testCount, $passCount, $failCount;
    $testCount++;
    if ($val) { $passCount++; }
    else { $failCount++; echo "  FAIL: $msg\n"; }
}

echo "test_e2e_preprocessor:\n";

// Create a test PHP program
$source = '<?php
function fibonacci($n) {
    if ($n <= 1) return $n;
    return fibonacci($n - 1) + fibonacci($n - 2);
}

$result = fibonacci(6);
echo "fib(6) = $result\n";
';

// Instrument it
$instrumenter = new CodeTracerInstrumenter();
$instrumented = $instrumenter->instrumentSource($source);

// Write instrumented code with runtime include
$tmpDir = sys_get_temp_dir() . '/ct_e2e_preproc_' . getmypid();
@mkdir($tmpDir, 0755, true);
$traceDir = "$tmpDir/traces";
@mkdir($traceDir, 0755, true);

$runtimePath = realpath(__DIR__ . '/../src/ct_runtime.php');
$testFile = "$tmpDir/test.php";
$code = "<?php\nrequire_once '$runtimePath';\n" . substr($instrumented, 5);
file_put_contents($testFile, $code);

// Run with tracing enabled
$output = [];
$exitCode = 0;
exec("CODETRACER_ENABLED=1 CODETRACER_TRACE_DIR=$traceDir php $testFile 2>&1", $output, $exitCode);

assert_true($exitCode === 0, "instrumented code should execute without errors");
assert_true(implode("\n", $output) === 'fib(6) = 8', "output should be 'fib(6) = 8'");

// Check trace events file
$eventsFile = "$traceDir/trace_events.jsonl";
if (file_exists($eventsFile)) {
    $lines = file($eventsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    assert_true(count($lines) > 0, "trace events should be non-empty");

    // Check for call events
    $callEvents = 0;
    $returnEvents = 0;
    $stepEvents = 0;
    foreach ($lines as $line) {
        $event = json_decode($line, true);
        if ($event['type'] === 'call') $callEvents++;
        if ($event['type'] === 'return') $returnEvents++;
        if ($event['type'] === 'step') $stepEvents++;
    }
    // fibonacci(6) makes 25 calls, and every one of them leaves through an
    // explicit `return`, so each must record exactly one return event.
    assert_true($callEvents === 25, "should have 25 call events (got $callEvents)");
    assert_true($returnEvents === 25, "every call should record a return event (got $returnEvents returns for $callEvents calls)");
    assert_true($stepEvents > 0, "should have step events (got $stepEvents)");
    echo "  Events: $callEvents calls, $returnEvents returns, $stepEvents steps\n";

    // Check fibonacci function appears
    $hasFib = false;
    foreach ($lines as $line) {
        $event = json_decode($line, true);
        if (($event['type'] ?? '') === 'call' && ($event['function'] ?? '') === 'fibonacci') {
            $hasFib = true;
            break;
        }
    }
    assert_true($hasFib, "fibonacci function should appear in call events");
} else {
    assert_true(false, "trace events file should exist at $eventsFile");
    $testCount += 4;
}

// Cleanup
exec("rm -rf " . escapeshellarg($tmpDir));

echo "  PASS\n";

// ---------------------------------------------------------------------------
// The runtime (src/ct_runtime.php) on its own: when it records, where it
// writes, and what each event carries.
// ---------------------------------------------------------------------------

function assert_same($want, $got, $msg) {
    assert_true($want === $got, "$msg\n    want: " . var_export($want, true) . "\n    got:  " . var_export($got, true));
}

/**
 * Run the PHP file `$program` with the runtime loaded through
 * auto_prepend_file and `$env` (NAME => value, null = unset) in the
 * environment.  Returns [exit code, stdout+stderr].
 */
function run_with_runtime(string $program, array $env): array {
    $runtimePath = realpath(__DIR__ . '/../src/ct_runtime.php');
    $prefix = 'env -u CODETRACER_ENABLED -u CODETRACER_TRACE_DIR';
    foreach ($env as $name => $value) {
        if ($value !== null) $prefix .= ' ' . $name . '=' . escapeshellarg($value);
    }
    $output = [];
    $exitCode = 0;
    exec($prefix . ' php -d auto_prepend_file=' . escapeshellarg($runtimePath)
        . ' ' . escapeshellarg($program) . ' 2>&1', $output, $exitCode);
    return [$exitCode, implode("\n", $output)];
}

/** Decode a trace_events.jsonl file, [] when it does not exist. */
function read_events(string $path): array {
    if (!file_exists($path)) return [];
    return array_map(fn($l) => json_decode($l, true),
        file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
}

$rtDir = sys_get_temp_dir() . '/ct_e2e_runtime_' . getmypid();
exec('rm -rf ' . escapeshellarg($rtDir));
mkdir($rtDir, 0755, true);
// Instrumented with the line numbers kept: the runtime is prepended, not
// pasted into the file.
$prog = "$rtDir/prog.php";
file_put_contents($prog, $instrumenter->instrumentSource('<?php
function square($n) {
    return $n * $n;
}
echo square(4);
'));

echo "\ntest_runtime_records_only_when_enabled:\n";
foreach (['unset' => null, '0' => '0', 'true' => 'true'] as $label => $value) {
    $traces = "$rtDir/off_$label";
    mkdir($traces);
    [$rc, $out] = run_with_runtime($prog, ['CODETRACER_ENABLED' => $value, 'CODETRACER_TRACE_DIR' => $traces]);
    assert_same(0, $rc, "CODETRACER_ENABLED=$label: exit code ($out)");
    assert_same('16', $out, "CODETRACER_ENABLED=$label: output");
    assert_same([], glob("$traces/*"), "CODETRACER_ENABLED=$label: nothing recorded");
}
echo "  PASS\n";

echo "\ntest_runtime_creates_missing_trace_dir:\n";
$traces = "$rtDir/not/yet/there";
[$rc, $out] = run_with_runtime($prog, ['CODETRACER_ENABLED' => '1', 'CODETRACER_TRACE_DIR' => $traces]);
assert_same(0, $rc, "missing trace dir: exit code ($out)");
assert_true(count(read_events("$traces/trace_events.jsonl")) > 0, "missing trace dir: created and written");
echo "  PASS\n";

echo "\ntest_runtime_default_trace_dir:\n";
// Without CODETRACER_TRACE_DIR the events go to
// /tmp/codetracer_instrumented_trace.  The file is shared, so only this
// run's own events (those naming this run's program) are looked at.
$defaultEvents = '/tmp/codetracer_instrumented_trace/trace_events.jsonl';
[$rc, $out] = run_with_runtime($prog, ['CODETRACER_ENABLED' => '1']);
assert_same(0, $rc, "default trace dir: exit code ($out)");
$mine = array_filter(read_events($defaultEvents), fn($e) => ($e['file'] ?? '') === $prog);
assert_true(count($mine) > 0, "default trace dir: events written to $defaultEvents");
echo "  PASS\n";

echo "\ntest_runtime_event_fields:\n";
$traces = "$rtDir/fields";
mkdir($traces);
[$rc, $out] = run_with_runtime($prog, ['CODETRACER_ENABLED' => '1', 'CODETRACER_TRACE_DIR' => $traces]);
assert_same(0, $rc, "event fields: exit code ($out)");
assert_same([
    ['type' => 'step', 'file' => $prog, 'line' => 2],
    ['type' => 'step', 'file' => $prog, 'line' => 5],
    ['type' => 'call', 'function' => 'square', 'file' => $prog, 'line' => 2, 'depth' => 1],
    ['type' => 'step', 'file' => $prog, 'line' => 3],
    ['type' => 'return', 'depth' => 1],
], read_events("$traces/trace_events.jsonl"), "event fields: the step / call / return records");
echo "  PASS\n";

echo "\ntest_runtime_appends_across_runs:\n";
// A second recording into the same directory adds to the file.
[$rc, $out] = run_with_runtime($prog, ['CODETRACER_ENABLED' => '1', 'CODETRACER_TRACE_DIR' => $traces]);
assert_same(0, $rc, "append: exit code ($out)");
assert_same(10, count(read_events("$traces/trace_events.jsonl")), "append: both runs' events kept");
echo "  PASS\n";

echo "\ntest_runtime_explicit_flush_does_not_repeat_events:\n";
$traces = "$rtDir/flush";
mkdir($traces);
file_put_contents("$rtDir/flush.php", '<?php
__ct_step(__FILE__, 2);
__CodeTracerRuntime::getInstance()->flush();
__ct_step(__FILE__, 4);
');
[$rc, $out] = run_with_runtime("$rtDir/flush.php", ['CODETRACER_ENABLED' => '1', 'CODETRACER_TRACE_DIR' => $traces]);
assert_same(0, $rc, "flush: exit code ($out)");
assert_same([2, 4], array_column(read_events("$traces/trace_events.jsonl"), 'line'),
    "flush: each event written once");
echo "  PASS\n";

echo "\ntest_runtime_variable_values:\n";
// __ct_var records the name, a short text form of the value and its type.
$traces = "$rtDir/vars";
mkdir($traces);
file_put_contents("$rtDir/vars.php", '<?php
__ct_var("n", null);
__ct_var("t", true);
__ct_var("f", false);
__ct_var("i", 42);
__ct_var("d", 1.5);
__ct_var("s", "plain/text");
__ct_var("s100", str_repeat("a", 100));
__ct_var("s101", str_repeat("b", 101));
__ct_var("a", [1, 2, 3]);
__ct_var("o", new ArrayObject());
');
[$rc, $out] = run_with_runtime("$rtDir/vars.php", ['CODETRACER_ENABLED' => '1', 'CODETRACER_TRACE_DIR' => $traces]);
assert_same(0, $rc, "variables: exit code ($out)");
$v = fn($name, $value, $type) => ['type' => 'variable', 'name' => $name, 'value' => $value, 'value_type' => $type];
assert_same([
    $v('n', 'null', 'NULL'),
    $v('t', 'true', 'boolean'),
    $v('f', 'false', 'boolean'),
    $v('i', '42', 'integer'),
    $v('d', '1.5', 'double'),
    $v('s', 'plain/text', 'string'),
    $v('s100', str_repeat('a', 100), 'string'),
    $v('s101', str_repeat('b', 100) . '...', 'string'),
    $v('a', 'Array(3)', 'array'),
    $v('o', 'ArrayObject {}', 'object'),
], read_events("$traces/trace_events.jsonl"), "variables: one record per value");
echo "  PASS\n";

exec('rm -rf ' . escapeshellarg($rtDir));

echo "\n" . str_repeat("=", 40) . "\n";
echo "Tests: $testCount, Passed: $passCount, Failed: $failCount\n";
if ($failCount > 0) exit(1);
echo "ALL TESTS PASSED\n";
