<?php
/**
 * Smoke-test the CodeTracer PHP extension: it loads, this run writes a
 * recording, and that recording names the functions the recorded program
 * actually called.
 *
 * The previous checks accepted any leftover directory in the output folder
 * and counted skipped checks as passed, so a run that recorded nothing still
 * reported success.  This file records a child process into a directory of
 * its own, then decodes that child's container.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/ct_harness.php';

echo "test_extension_loads:\n";
ct_assert_true(extension_loaded('codetracer'),
    'codetracer extension should be loaded');

echo "\ntest_minimal_trace_produced:\n";
ct_assert_true(getenv('CODETRACER_ENABLED') === '1',
    'CODETRACER_ENABLED=1 so this run is a recording the user asked for',
    'CODETRACER_ENABLED is not 1');

$program = sys_get_temp_dir() . '/ct_php_ext_smoke_' . bin2hex(random_bytes(6)) . '.php';
file_put_contents($program, <<<'PHP'
<?php
function fibonacci($n) {
    if ($n <= 1) return $n;
    return fibonacci($n - 1) + fibonacci($n - 2);
}
function greet($name) {
    return "Hello, $name!";
}
$result = fibonacci(5);
$greeting = greet("World");
$sum = array_sum([1, 2, 3, 4, 5]);
echo "fib=$result greet=$greeting sum=$sum\n";
PHP);

$rec = ct_record($program);
ct_assert_eq(0, $rec['status'], 'recorded child php exit status');
ct_assert_eq("fib=5 greet=Hello, World! sum=15\n", $rec['stdout'],
    'recorded child produced the expected output');

$cts = glob($rec['traceDir'] . '/*.ct') ?: [];
ct_assert_eq(1, count($cts),
    'this run wrote exactly one .ct container in its own trace directory');

echo "\ntest_function_names_in_trace:\n";
if (count($cts) === 1) {
    $events = ct_decode_events($rec['traceDir']);
    $proj = ct_project($events);
    $fnames = array_map(fn($f) => $f['name'], $proj['Function'] ?? []);
    ct_assert_true(in_array('fibonacci', $fnames, true),
        'decoded recording names fibonacci',
        'functions=' . json_encode($fnames));
    ct_assert_true(in_array('greet', $fnames, true),
        'decoded recording names greet',
        'functions=' . json_encode($fnames));
} else {
    ct_fail('decoded recording names fibonacci', 'no container from this run');
    ct_fail('decoded recording names greet', 'no container from this run');
}

@unlink($program);

echo "\n" . str_repeat("=", 40) . "\n";
$total = $GLOBALS['__ct_tests'];
$pass  = $GLOBALS['__ct_passed'];
$fail  = $GLOBALS['__ct_failed'];
$skip  = $GLOBALS['__ct_skipped'];
echo "Tests: $total, Passed: $pass, Failed: $fail, Skipped: $skip\n";
if ($fail > 0 || $skip > 0) {
    if ($fail > 0) {
        echo "\nFailures:\n";
        foreach ($GLOBALS['__ct_failures'] as $f) {
            echo "  - $f\n";
        }
    }
    exit(1);
}
echo "ALL TESTS PASSED\n";
