<?php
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

function assert_contains($needle, $haystack, $msg) {
    global $testCount, $passCount, $failCount;
    $testCount++;
    if (str_contains($haystack, $needle)) { $passCount++; }
    else { $failCount++; echo "  FAIL: $msg (needle '$needle' not found)\n"; }
}

$instrumenter = new CodeTracerInstrumenter();

// Test 1: Instrumented code is valid PHP
echo "test_instrumenter_produces_valid_php:\n";
$source = '<?php
function add($a, $b) {
    return $a + $b;
}
$result = add(3, 7);
echo $result;
';
$instrumented = $instrumenter->instrumentSource($source);
assert_true(strlen($instrumented) > strlen($source), "instrumented should be longer");
// Verify it's valid PHP by checking it doesn't cause a parse error
$tmpFile = tempnam(sys_get_temp_dir(), 'ct_inst_');
file_put_contents($tmpFile, $instrumented);
$output = [];
$exitCode = 0;
exec("php -l $tmpFile 2>&1", $output, $exitCode);
assert_true($exitCode === 0, "instrumented code should be valid PHP (got: " . implode(' ', $output) . ")");
unlink($tmpFile);
echo "  PASS\n";

// Test 2: Instrumented code contains tracing calls
echo "\ntest_instrumented_contains_tracing_calls:\n";
assert_contains('__ct_step(', $instrumented, "should contain step calls");
assert_contains('__ct_call(', $instrumented, "should contain call instrumentation");
assert_contains('__ct_return()', $instrumented, "should contain return instrumentation");
echo "  PASS\n";

// Test 3: Instrumented code executes correctly
echo "\ntest_instrumented_executes_correctly:\n";
// Include the runtime and run the instrumented code
$runtimePath = __DIR__ . '/../src/ct_runtime.php';
$testCode = "<?php\nrequire_once '$runtimePath';\n" . substr($instrumented, 5); // strip <?php
$tmpFile = tempnam(sys_get_temp_dir(), 'ct_run_');
file_put_contents($tmpFile, $testCode);
$output = [];
exec("php $tmpFile 2>&1", $output, $exitCode);
assert_true($exitCode === 0, "instrumented code should execute without errors");
assert_true(implode('', $output) === '10', "add(3,7) should output 10");
unlink($tmpFile);
echo "  PASS\n";

// Test 4: Directory instrumentation
echo "\ntest_directory_instrumentation:\n";
$tmpInputDir = sys_get_temp_dir() . '/ct_inst_input_' . getmypid();
$tmpOutputDir = sys_get_temp_dir() . '/ct_inst_output_' . getmypid();
@mkdir($tmpInputDir, 0755, true);

file_put_contents("$tmpInputDir/main.php", '<?php echo "hello";');
file_put_contents("$tmpInputDir/helper.php", '<?php function helper() { return 42; }');

$count = $instrumenter->instrumentDirectory($tmpInputDir, $tmpOutputDir);
assert_true($count === 2, "should instrument 2 files, got $count");
assert_true(file_exists("$tmpOutputDir/main.php"), "main.php should exist in output");
assert_true(file_exists("$tmpOutputDir/helper.php"), "helper.php should exist in output");

// Verify instrumented files are valid
exec("php -l $tmpOutputDir/main.php 2>&1", $output, $exitCode);
assert_true($exitCode === 0, "instrumented main.php should be valid");
exec("php -l $tmpOutputDir/helper.php 2>&1", $output, $exitCode);
assert_true($exitCode === 0, "instrumented helper.php should be valid");

// Cleanup
array_map('unlink', glob("$tmpInputDir/*"));
array_map('unlink', glob("$tmpOutputDir/*"));
@rmdir($tmpInputDir);
@rmdir($tmpOutputDir);
echo "  PASS\n";

// ---------------------------------------------------------------------------
// Call/return balance.
//
// Every recorded `call` must be matched by exactly one `return` from the same
// frame, whichever way the frame leaves: an explicit `return EXPR;`, a bare
// `return;`, or falling off the closing brace.  A frame that leaves through an
// explicit return used to record no `return` event at all, because the only
// `__ct_return()` the instrumenter inserted sat before the closing brace,
// which an explicit return never reaches.
// ---------------------------------------------------------------------------

/**
 * Instrument `$source`, run it with the runtime and recording enabled, and
 * return [exit code, stdout+stderr, decoded events].
 */
function run_instrumented(CodeTracerInstrumenter $instrumenter, string $source): array {
    $dir = sys_get_temp_dir() . '/ct_inst_run_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir("$dir/traces", 0755, true);
    $runtimePath = realpath(__DIR__ . '/../src/ct_runtime.php');
    // The runtime is loaded through auto_prepend_file, so the program keeps
    // its own first statement (`declare(strict_types=1)`, `namespace`).
    file_put_contents("$dir/prog.php", $instrumenter->instrumentSource($source));
    $output = [];
    $exitCode = 0;
    exec('CODETRACER_ENABLED=1 CODETRACER_TRACE_DIR=' . escapeshellarg("$dir/traces")
        . ' php -d auto_prepend_file=' . escapeshellarg($runtimePath)
        . ' ' . escapeshellarg("$dir/prog.php") . ' 2>&1', $output, $exitCode);
    $events = [];
    $eventsFile = "$dir/traces/trace_events.jsonl";
    if (file_exists($eventsFile)) {
        foreach (file($eventsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $events[] = json_decode($line, true);
        }
    }
    exec('rm -rf ' . escapeshellarg($dir));
    return [$exitCode, implode("\n", $output), $events];
}

/** The `call`/`return` events reduced to "call:<fn>" / "return:<depth>". */
function call_return_shape(array $events): array {
    $shape = [];
    foreach ($events as $e) {
        if ($e['type'] === 'call') $shape[] = "call:{$e['function']}@{$e['depth']}";
        if ($e['type'] === 'return') $shape[] = "return@{$e['depth']}";
    }
    return $shape;
}

function assert_same($want, $got, $msg) {
    assert_true($want === $got, "$msg\n    want: " . var_export($want, true) . "\n    got:  " . var_export($got, true));
}

echo "\ntest_explicit_return_records_return_event:\n";
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
function add($a, $b) {
    return $a + $b;
}
echo add(3, 7);
');
assert_same(0, $rc, "explicit return: exit code ($out)");
assert_same('10', $out, "explicit return: output");
assert_same(['call:add@1', 'return@1'], call_return_shape($ev), "explicit return: one call, one return");
echo "  PASS\n";

echo "\ntest_return_event_follows_the_calls_in_its_expression:\n";
// The return value is computed before the frame is left, so the nested
// calls the return expression makes come first.
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
function fib($n) {
    if ($n <= 1) return $n;
    return fib($n - 1) + fib($n - 2);
}
echo fib(3);
');
assert_same(0, $rc, "recursive return: exit code ($out)");
assert_same('2', $out, "recursive return: output");
assert_same([
    'call:fib@1',
      'call:fib@2',
        'call:fib@3', 'return@3',
        'call:fib@3', 'return@3',
      'return@2',
      'call:fib@2', 'return@2',
    'return@1',
], call_return_shape($ev), "recursive return: properly nested call/return sequence");
echo "  PASS\n";

echo "\ntest_bare_return_and_fall_through:\n";
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
declare(strict_types=1);
function early(int $x): void {
    if ($x > 0) return;
    echo "neg";
}
function falls(): void {
    echo "f";
}
early(1);
early(-1);
falls();
');
assert_same(0, $rc, "bare return: exit code ($out)");
assert_same('negf', $out, "bare return: output");
assert_same(['call:early@1', 'return@1', 'call:early@1', 'return@1', 'call:falls@1', 'return@1'],
    call_return_shape($ev), "bare return and fall-through: one return per call");
echo "  PASS\n";

echo "\ntest_methods_closures_and_interpolation:\n";
// A method, a closure returned from a function, a closure with its own
// return inside a return expression, a by-reference function (whose caller
// must get the variable itself, so assigning through it changes $items), an
// interface method declaration (no body), and `{$var}` interpolation (whose closing brace must not be taken
// for the end of the function body).
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
interface Named { public function name(): string; }
class Greeter implements Named {
    public function name(): string {
        $who = "Bob";
        return "Hi {$who}";
    }
}
function make_adder($k) {
    return function ($v) use ($k) { return $v + $k; };
}
function &first(array &$items) {
    return $items[0];
}
$g = new Greeter();
$items = [1];
$ref = &first($items);
$ref = 9;
echo $g->name(), " ", make_adder(2)(5), " ", $items[0];
');
assert_same(0, $rc, "methods/closures: exit code ($out)");
assert_same('Hi Bob 7 9', $out, "methods/closures: output");
assert_same([
    'call:first@1', 'return@1',
    'call:name@1', 'return@1',
    'call:make_adder@1', 'return@1',
    'call:{closure:make_adder():9}@1', 'return@1',
], call_return_shape($ev), "methods/closures: every frame records exactly one return");
echo "  PASS\n";

echo "\ntest_step_insertion_keeps_code_valid:\n";
// A step call may only be inserted where a statement begins.  None of these
// line breaks starts a statement: after `static`, inside a multi-line
// expression, before `else` / `catch` / `finally`, before a `case` label,
// inside a string, and the brace-less body of an `if`.
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
function tally($n) {
    static $calls = 0;
    $calls++;
    $total = $n
        + $calls;
    if ($n > 100)
        return 0;
    if ($total > 1) {
        $kind = "big";
    }
    else {
        $kind = "small";
    }
    switch ($kind) {
    case "big":
        $kind = "B";
        break;
    default:
        $kind = "S";
    }
    try {
        $kind .= "";
    }
    catch (Exception $e) {
        $kind = "E";
    }
    finally {
        $kind .= "!";
    }
    $msg = "{$kind}
$total";
    return $msg;
}
echo tally(1), "|", tally(1);
');
assert_same(0, $rc, "step insertion: exit code ($out)");
assert_same("B!\n2|B!\n3", $out, "step insertion: output");
assert_same(['call:tally@1', 'return@1', 'call:tally@1', 'return@1'], call_return_shape($ev),
    "step insertion: one return per call");
$stepLines = array_map(fn($e) => $e['line'], array_values(array_filter($ev, fn($e) => $e['type'] === 'step')));
// Statements that begin a line, in execution order: echo (35), then per
// tally(1) call $calls++ (4), $total = (5), if (7), if (9), $kind = "big"
// (10), switch (15), try (22), $kind .= "" (23), $kind .= "!" (29), $msg =
// (31) and return (33).  `static` (3), the continuation line (6), the
// brace-less `return 0` (8), `else` (12), `case` (16) and what follows its
// colon (17), `break` (18) and the string's second line (32) record none.
$perCall = [4, 5, 7, 9, 10, 15, 22, 23, 29, 31, 33];
assert_same(array_merge([35], $perCall, $perCall), $stepLines, "step insertion: steps at statement starts only");
echo "  PASS\n";

echo "\ntest_no_insertion_inside_match_do_while_or_use_function:\n";
// The arm list of a `match` is not a block: a line there that begins with a
// variable is an arm, not a statement.  The `while` of a `do ... while` on
// its own line continues the `do`.  `use function` imports a name and opens
// no function body, so the next `{` (here an `if` block) is not one.
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
namespace N;
use function strlen;
$n = 2;
if ($n) {
    $n = strlen("abc");
}
function pick($a) {
    $r = match (true) {
        $a > 1 => "big",
        default => "small",
    };
    $i = 0;
    do {
        $i++;
    }
    while ($i < 3);
    return $r . $i;
}
echo pick($n);
');
assert_same(0, $rc, "match/do-while/use function: exit code ($out)");
assert_same('big3', $out, "match/do-while/use function: output");
assert_same(['call:N\pick@1', 'return@1'], call_return_shape($ev),
    "match/do-while/use function: only the function records a call");
$stepLines = array_map(fn($e) => $e['line'], array_values(array_filter($ev, fn($e) => $e['type'] === 'step')));
// $n = (4), if (5), $n = strlen (6), echo (20); in pick: $r = (9), $i = 0
// (13), $i++ (15) three times, return (18).  The arms (10, 11) and the
// `while` (17) record none.
assert_same([4, 5, 6, 20, 9, 13, 15, 15, 15, 18], $stepLines,
    "match/do-while/use function: steps at statement starts only");
echo "  PASS\n";

echo "\n" . str_repeat("=", 40) . "\n";
echo "Tests: $testCount, Passed: $passCount, Failed: $failCount\n";
if ($failCount > 0) exit(1);
echo "ALL TESTS PASSED\n";
