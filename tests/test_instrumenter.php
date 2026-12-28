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
function run_instrumented(CodeTracerInstrumenter $instrumenter, string $source, string $phpFlags = ''): array {
    $dir = sys_get_temp_dir() . '/ct_inst_run_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir("$dir/traces", 0755, true);
    $runtimePath = realpath(__DIR__ . '/../src/ct_runtime.php');
    // The runtime is loaded through auto_prepend_file, so the program keeps
    // its own first statement (`declare(strict_types=1)`, `namespace`).
    file_put_contents("$dir/prog.php", $instrumenter->instrumentSource($source));
    $output = [];
    $exitCode = 0;
    exec('CODETRACER_ENABLED=1 CODETRACER_TRACE_DIR=' . escapeshellarg("$dir/traces")
        . ' php ' . $phpFlags . ' -d auto_prepend_file=' . escapeshellarg($runtimePath)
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
    'call:{closure}@1', 'return@1',
], call_return_shape_anon($ev), "methods/closures: every frame records exactly one return");
echo "  PASS\n";

echo "\ntest_instrumented_code_keeps_source_line_numbers:\n";
// Every insertion goes into an existing line and no line break is added or
// removed, so each line of the instrumented file is the same line of the
// source: `__LINE__`, the line of a `call` event and the line PHP gives an
// exception (and, on PHP 8.4+, the line in a closure's name, checked by
// test_methods_closures_and_interpolation) all stay those of the source.
// Each function here falls off its closing brace, where the return is
// recorded; the newline before that brace used to be dropped, moving every
// later line up by one per function.
$source = '<?php
function first() {
    echo __LINE__, " ";
}
function second() {
    echo __LINE__, " ";
}
$third = function () {
    echo __LINE__, " ";
};
first();
second();
$third();
echo (new Exception())->getLine();
';
assert_same(substr_count($source, "\n"), substr_count($instrumenter->instrumentSource($source), "\n"),
    "source lines: as many lines as the source");
[$rc, $out, $ev] = run_instrumented($instrumenter, $source);
assert_same(0, $rc, "source lines: exit code ($out)");
assert_same('3 6 9 14', $out, "source lines: __LINE__ and the exception's line");
assert_same([2, 5, 8], array_map(fn($e) => $e['line'], array_values(array_filter($ev, fn($e) => $e['type'] === 'call'))),
    "source lines: the line of each call event");
echo "  PASS\n";

echo "\ntest_closing_brace_after_a_line_comment:\n";
// A line comment runs to the end of its line, so the return recorded at a
// closing brace must stay on the brace's own line.  Joined to a line that
// ends in a `//` or `#` comment, the inserted call and the brace became part
// of the comment and the instrumented file did not parse.
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
function slashed() {
    echo "a"; // ends in a comment
}
function hashed() {
    echo "b"; # ends in a comment
}
slashed();
hashed();
echo " ", __LINE__;
');
assert_same(0, $rc, "line comment: exit code ($out)");
assert_same('ab 10', $out, "line comment: output");
assert_same(['call:slashed@1', 'return@1', 'call:hashed@1', 'return@1'], call_return_shape($ev),
    "line comment: one call and one return per function");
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
// Statements that begin a line, in execution order: the function declaration
// (2), echo (35), then per tally(1) call static (3), $calls++ (4), $total =
// (5), if (7), if (9), $kind = "big" (10), switch (15), $kind = "B" (17),
// break (18), try (22), $kind .= "" (23), $kind .= "!" (29), $msg = (31)
// and return (33).  The continuation line (6), the brace-less `return 0`
// (8), `else` (12), `case` (16) and the string's second line (32) record
// none.
$perCall = [3, 4, 5, 7, 9, 10, 15, 17, 18, 22, 23, 29, 31, 33];
assert_same(array_merge([2, 35], $perCall, $perCall), $stepLines, "step insertion: steps at statement starts only");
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
// $n = (4), if (5), $n = strlen (6), pick's declaration (8), echo (20); in
// pick: $r = (9), $i = 0 (13), do (14), $i++ (15) three times, return (18).
// The arms (10, 11) and the `while` (17) record none.
assert_same([4, 5, 6, 8, 20, 9, 13, 14, 15, 15, 15, 18], $stepLines,
    "match/do-while/use function: steps at statement starts only");
echo "  PASS\n";

/** The line of every `step` event, in recording order. */
function step_lines(array $events): array {
    return array_map(fn($e) => $e['line'],
        array_values(array_filter($events, fn($e) => $e['type'] === 'step')));
}

echo "\ntest_steps_at_loops_print_throw_comments_and_line_one:\n";
// Every statement kind that begins a line records a step: one on the open
// tag's own line, one after a comment line, a `for` whose header spans lines
// (the header's later lines are inside parentheses and record none), `foreach`,
// `while`, `print` and `throw`.  Two statements on one line record one step.
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php $first = 1;
// a line comment
$n = 0;
/* a block comment */
for ($i = 0;
     $i < 2;
     $i++) {
    $n++;
}
foreach ([1, 2] as $v) {
    $n += $v;
}
while ($n > 3) {
    $n--;
}
print $n;
echo "|"; echo "x";
try {
    throw new Exception("e");
} catch (Exception $e) {
    echo "c";
}
');
assert_same(0, $rc, "statement kinds: exit code ($out)");
assert_same('3|xc', $out, "statement kinds: output");
assert_same([1, 3, 5, 8, 8, 10, 11, 11, 13, 14, 14, 16, 17, 18, 19, 21], step_lines($ev),
    "statement kinds: one step per statement-starting line, in execution order");
echo "  PASS\n";

/** call_return_shape() with closure names (which differ by PHP version) collapsed. */
function call_return_shape_anon(array $events): array {
    return array_map(fn($s) => preg_replace('/^call:\{closure[^@]*\}@/', 'call:{closure}@', $s),
        call_return_shape($events));
}

echo "\ntest_return_forms_close_tags_and_interpolation:\n";
// Every way a function can leave still records exactly one return and keeps
// the program valid: a bare `return` and a `return EXPR` ended by a close tag instead
// of `;`, `return` in both branches of a brace-less `if ... else`, a bare
// `return` with a comment before its `;`, a returned closure whose body holds
// more than one statement, a `do ... while` ended by a close tag, and `${...}`
// interpolation (whose closing brace must not end the function body).  The
// script's own top-level `return` leaves no function, so it records no return.
[$rc, $out, $ev] = run_instrumented($instrumenter, '<?php
function bare_at_close_tag($x) {
    if ($x) {
        return ?>
<?php
    }
    echo "no";
}
function value_at_close_tag() {
    return 5 ?>
<?php
}
function sign($x) {
    if ($x > 0) return "+"; else return "-";
}
function nothing() {
    return /* nothing */;
}
function make() {
    return function ($v) {
        $w = $v * 2;
        return $w;
    };
}
function count_to($n) {
    $i = 0;
    do {
        $i++;
    } while ($i < $n) ?>
<?php
    return $i;
}
function greet($name) {
    $s = "hi ${name}";
    return $s;
}
bare_at_close_tag(true);
echo value_at_close_tag(), sign(1), sign(-1), make()(4), count_to(3), greet("x");
nothing();
return;
', '-d ' . escapeshellarg('error_reporting=E_ALL&~E_DEPRECATED'));
assert_same(0, $rc, "return forms: exit code ($out)");
assert_same('5+-83hi x', $out, "return forms: output");
assert_same([
    'call:bare_at_close_tag@1', 'return@1',
    'call:value_at_close_tag@1', 'return@1',
    'call:sign@1', 'return@1',
    'call:sign@1', 'return@1',
    'call:make@1', 'return@1',
    'call:{closure}@1', 'return@1',
    'call:count_to@1', 'return@1',
    'call:greet@1', 'return@1',
    'call:nothing@1', 'return@1',
], call_return_shape_anon($ev), "return forms: one return per call, none for the script");
echo "  PASS\n";

/** Remove a directory tree. */
function rm_tree(string $dir): void {
    exec('rm -rf ' . escapeshellarg($dir));
}

echo "\ntest_directory_instrumentation_keeps_the_tree:\n";
// A directory is instrumented recursively into the same layout: PHP files in
// subdirectories are instrumented, every other file is copied verbatim, and
// an empty source tree still yields the output directory.
$base = sys_get_temp_dir() . '/ct_inst_tree_' . getmypid();
rm_tree($base);
mkdir("$base/in/lib/deep", 0755, true);
file_put_contents("$base/in/main.php", '<?php require __DIR__ . "/lib/deep/util.php"; echo twice(21), file_get_contents(__DIR__ . "/lib/data.txt");');
file_put_contents("$base/in/lib/deep/util.php", '<?php function twice($x) { return $x * 2; }');
file_put_contents("$base/in/lib/data.txt", "!<?php not code");
$count = $instrumenter->instrumentDirectory("$base/in", "$base/out");
assert_same(2, $count, "tree: PHP files instrumented");
assert_true(is_file("$base/out/lib/deep/util.php"), "tree: nested PHP file written");
assert_contains('__ct_call(', (string) @file_get_contents("$base/out/lib/deep/util.php"),
    "tree: nested PHP file is instrumented");
assert_same("!<?php not code", @file_get_contents("$base/out/lib/data.txt"),
    "tree: non-PHP file copied verbatim");
$runtimePath = realpath(__DIR__ . '/../src/ct_runtime.php');
$output = [];
exec('php -d auto_prepend_file=' . escapeshellarg($runtimePath) . ' '
    . escapeshellarg("$base/out/main.php") . ' 2>&1', $output, $exitCode);
assert_same(0, $exitCode, "tree: instrumented tree runs");
assert_same('42!<?php not code', implode("\n", $output), "tree: instrumented tree output");
mkdir("$base/empty", 0755, true);
assert_same(0, $instrumenter->instrumentDirectory("$base/empty", "$base/empty_out"),
    "tree: empty source tree instruments nothing");
assert_true(is_dir("$base/empty_out"), "tree: output directory created for an empty tree");
rm_tree($base);
echo "  PASS\n";

echo "\ntest_cli_file_and_directory_modes:\n";
// The usage documented at the top of src/instrumenter.php:
//   php src/instrumenter.php input.php > output.php
//   php src/instrumenter.php src/ --output instrumented/
// and a directory without `--output` goes to `<dir>_instrumented`.
$cli = realpath(__DIR__ . '/../src/instrumenter.php');
$base = sys_get_temp_dir() . '/ct_inst_cli_' . getmypid();
rm_tree($base);
mkdir("$base/src", 0755, true);
$source = "<?php\nfunction f() {\n    return 1;\n}\necho f();\n";
file_put_contents("$base/src/app.php", $source);
assert_same($instrumenter->instrumentSource($source),
    shell_exec('php ' . escapeshellarg($cli) . ' ' . escapeshellarg("$base/src/app.php")),
    "cli file: prints the instrumented source");
$output = [];
// Run from $base, so a `--output` taken for a directory name would land there.
exec('cd ' . escapeshellarg($base) . ' && php ' . escapeshellarg($cli) . ' '
    . escapeshellarg("$base/src") . ' --output ' . escapeshellarg("$base/instrumented") . ' 2>&1',
    $output, $exitCode);
assert_same(0, $exitCode, "cli --output: exit code");
assert_same($instrumenter->instrumentSource($source), @file_get_contents("$base/instrumented/app.php"),
    "cli --output: instrumented file written into the named directory");
assert_true(!file_exists("$base/--output"), "cli --output: the flag is not taken for a directory name");
$output = [];
exec('php ' . escapeshellarg($cli) . ' ' . escapeshellarg("$base/src") . ' 2>&1', $output, $exitCode);
assert_same(0, $exitCode, "cli default: exit code");
assert_same($instrumenter->instrumentSource($source), @file_get_contents("$base/src_instrumented/app.php"),
    "cli default: instrumented file written into <dir>_instrumented");
rm_tree($base);
echo "  PASS\n";

// ---------------------------------------------------------------------------
// Every statement gets a step, every function body (including arrow
// functions) records a call and exactly one return, and a file that cannot
// be read or written is an error.  The instrumented program must print the
// same output and exit with the same status as the original.
// ---------------------------------------------------------------------------

/**
 * Run `$path` with `$phpFlags`.  Returns [exit code, stdout+stderr].
 * `$env` is a prefix such as `CODETRACER_ENABLED=1 `.
 */
function run_php_file(string $path, string $phpFlags = '', string $env = ''): array {
    $output = [];
    $exitCode = 0;
    exec($env . 'php ' . $phpFlags . ' ' . escapeshellarg($path) . ' 2>&1', $output, $exitCode);
    return [$exitCode, implode("\n", $output)];
}

/** Step lines recorded for `$file` (basename match), in recording order. */
function step_lines_in(array $events, string $file): array {
    $lines = [];
    foreach ($events as $e) {
        if (($e['type'] ?? '') === 'step' && basename((string) ($e['file'] ?? '')) === $file) {
            $lines[] = $e['line'];
        }
    }
    return $lines;
}

/**
 * Write `$files` (name => source) under a temp directory, run `main.php`
 * plain, then run the instrumented tree with the runtime, and return
 * [plain rc, plain out, inst rc, inst out, events, instrumented main source].
 * Extra files (helpers for include/require) are instrumented too.
 */
function run_plain_and_instrumented(CodeTracerInstrumenter $instrumenter, array $files, string $phpFlags = ''): array {
    $dir = sys_get_temp_dir() . '/ct_same_' . getmypid() . '_' . bin2hex(random_bytes(4));
    mkdir("$dir/plain", 0755, true);
    mkdir("$dir/inst", 0755, true);
    mkdir("$dir/traces", 0755, true);
    foreach ($files as $name => $source) {
        $plainPath = "$dir/plain/$name";
        $instPath = "$dir/inst/$name";
        if (!is_dir(dirname($plainPath))) mkdir(dirname($plainPath), 0755, true);
        if (!is_dir(dirname($instPath))) mkdir(dirname($instPath), 0755, true);
        file_put_contents($plainPath, $source);
        file_put_contents($instPath, $instrumenter->instrumentSource($source, $instPath));
    }
    [$plainRc, $plainOut] = run_php_file("$dir/plain/main.php", $phpFlags);
    $runtimePath = realpath(__DIR__ . '/../src/ct_runtime.php');
    [$instRc, $instOut] = run_php_file(
        "$dir/inst/main.php",
        $phpFlags . ' -d auto_prepend_file=' . escapeshellarg($runtimePath),
        'CODETRACER_ENABLED=1 CODETRACER_TRACE_DIR=' . escapeshellarg("$dir/traces") . ' '
    );
    $events = [];
    $eventsFile = "$dir/traces/trace_events.jsonl";
    if (file_exists($eventsFile)) {
        foreach (file($eventsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $events[] = json_decode($line, true);
        }
    }
    $instMain = (string) file_get_contents("$dir/inst/main.php");
    exec('rm -rf ' . escapeshellarg($dir));
    return [$plainRc, $plainOut, $instRc, $instOut, $events, $instMain];
}

/** Drop the plain/ vs inst/ directory so notices that name the file still compare. */
function normalize_run_output(string $out): string {
    return preg_replace('#[\\\\/](?:plain|inst)[\\\\/]#', '/', $out) ?? $out;
}

echo "\ntest_same_behaviour_and_steps_for_every_statement:\n";
// Each program is run plain and instrumented.  Output and status must match,
// and the recorded step lines must be the statement-starting lines listed.
$sameBehaviour = [
    'function call' => [
        'files' => ['main.php' => "<?php\nfunction f() {\n    return 1;\n}\nf();\necho f();\n"],
        'steps' => [2, 5, 3, 6, 3],
        'calls' => ['call:f@1', 'return@1', 'call:f@1', 'return@1'],
    ],
    'static call' => [
        'files' => ['main.php' => "<?php\nclass Foo {\n    public static function bar() {\n        return 2;\n    }\n}\nFoo::bar();\necho Foo::bar();\n"],
        'steps' => [2, 7, 4, 8, 4],
        'calls' => ['call:bar@1', 'return@1', 'call:bar@1', 'return@1'],
    ],
    'new without parentheses' => [
        'files' => ['main.php' => "<?php\nclass X {\n    public function __construct() {\n        echo \"n\";\n    }\n}\nnew X;\n"],
        'steps' => [2, 7, 4],
        'calls' => ['call:__construct@1', 'return@1'],
    ],
    'include and require' => [
        'files' => [
            'main.php' => "<?php\ninclude __DIR__ . '/inc.php';\nrequire __DIR__ . '/req.php';\necho inc_val(), req_val();\n",
            'inc.php' => "<?php\nfunction inc_val() {\n    return \"I\";\n}\n",
            'req.php' => "<?php\nfunction req_val() {\n    return \"R\";\n}\n",
        ],
        'steps' => [2, 3, 4],
        'calls' => ['call:inc_val@1', 'return@1', 'call:req_val@1', 'return@1'],
    ],
    'unset global static' => [
        'files' => ['main.php' => "<?php\nfunction bump() {\n    global \$g;\n    static \$n = 0;\n    \$n++;\n    \$g = \$n;\n}\n\$g = 0;\nbump();\nunset(\$g);\necho isset(\$g) ? \"y\" : \"n\";\n"],
        'steps' => [2, 8, 9, 3, 4, 5, 6, 10, 11],
        'calls' => ['call:bump@1', 'return@1'],
    ],
    'match exit yield do break continue' => [
        'files' => ['main.php' => "<?php\nfunction gen() {\n    yield 1;\n    yield 2;\n}\nforeach (gen() as \$v) {\n    echo \$v;\n}\n\$i = 0;\ndo {\n    \$i++;\n    if (\$i === 1) continue;\n    break;\n} while (\$i < 3);\necho \$i;\nmatch (\$i) {\n    2 => \"m\",\n    default => \"x\",\n};\nif (false) exit(1);\necho \"e\";\n"],
        'steps' => [2, 6, 3, 7, 4, 7, 9, 10, 11, 12, 11, 12, 13, 15, 16, 20, 21],
        'calls' => ['call:gen@1', 'return@1'],
    ],
    'literal paren increment qualified' => [
        'files' => ['main.php' => "<?php\nnamespace Name {\n    function f() {\n        return 5;\n    }\n}\nnamespace {\n    function f() {\n        return 4;\n    }\n    1;\n    (\"x\");\n    \$i = 0;\n    ++\$i;\n    --\$i;\n    echo \$i;\n    echo \\Name\\f();\n}\n"],
        'steps' => [3, 8, 11, 12, 13, 14, 15, 16, 17, 4],
        'calls' => ['call:Name\f@1', 'return@1'],
    ],
    'arrow function' => [
        'files' => ['main.php' => "<?php\n\$f = fn(\$x) => \$x * 2;\necho \$f(3);\n"],
        'steps' => [2, 3],
        'calls' => 'anon',
    ],
    'arrow by reference' => [
        'files' => ['main.php' => "<?php\nclass Box {\n    public \$v = 1;\n    public function ref() {\n        return fn &() => \$this->v;\n    }\n}\n\$b = new Box();\n\$f = \$b->ref();\n\$r = &\$f();\n\$r = 9;\necho \$b->v;\n"],
        'steps' => [2, 8, 9, 5, 10, 11, 12],
        'calls' => [
            'call:ref@1', 'return@1',
            'call:{closure}@1', 'return@1',
        ],
    ],
    'arrow captures this' => [
        'files' => ['main.php' => "<?php\nclass C {\n    public \$n = 4;\n    public function get() {\n        return fn() => \$this->n;\n    }\n}\necho (new C())->get()();\n"],
        'steps' => [2, 8, 5],
        'calls' => [
            'call:get@1', 'return@1',
            'call:{closure}@1', 'return@1',
        ],
    ],
    'nested arrows and argument list' => [
        'files' => ['main.php' => "<?php\nfunction apply(\$f, \$x) {\n    return \$f(\$x);\n}\n\$add = fn(\$x) => fn(\$y) => \$x + \$y;\necho apply(\$add(2), 3);\n"],
        'steps' => [2, 5, 6, 3],
        'calls' => 'anon-nested',
    ],
    'forbidden insertion sites' => [
        'files' => ['main.php' => "<?php\ndeclare(strict_types=1);\nnamespace N;\nuse function strlen;\nstart:\nif (true)\n    echo \"a\";\nelse\n    echo \"b\";\nif (true):\n    echo \"c\";\nendif;\nclass K {\n    public function m() {\n        return strlen(\"xy\");\n    }\n}\necho (new K())->m();\n"],
        'steps' => [6, 10, 11, 13, 18, 15],
        'calls' => ['call:m@1', 'return@1'],
        'flags' => '-d ' . escapeshellarg('error_reporting=E_ALL&~E_DEPRECATED'),
    ],
];

foreach ($sameBehaviour as $name => $case) {
    $flags = $case['flags'] ?? '';
    [$plainRc, $plainOut, $instRc, $instOut, $events, $instMain] = run_plain_and_instrumented(
        $instrumenter, $case['files'], $flags
    );
    $plainOut = normalize_run_output($plainOut);
    $instOut = normalize_run_output($instOut);
    assert_same($plainRc, $instRc, "$name: instrumented status matches plain ($plainOut / $instOut)");
    assert_same($plainOut, $instOut, "$name: instrumented output matches plain");
    assert_true($plainRc === 0, "$name: plain program succeeded ($plainOut)");
    assert_same($case['steps'], step_lines_in($events, 'main.php'), "$name: step lines");
    $shape = call_return_shape_anon($events);
    if ($case['calls'] === 'anon') {
        assert_same(['call:{closure}@1', 'return@1'], $shape, "$name: arrow records call and one return");
    } elseif ($case['calls'] === 'anon-nested') {
        assert_same([
            'call:{closure}@1', 'return@1',
            'call:apply@1',
              'call:{closure}@2', 'return@2',
            'return@1',
        ], $shape, "$name: nested arrows and apply each return once");
    } elseif (is_array($case['calls']) && str_contains(implode(' ', $case['calls']), '{closure}')) {
        assert_same($case['calls'], $shape, "$name: call/return shape");
    } else {
        assert_same($case['calls'], call_return_shape($events), "$name: call/return shape");
    }
    $lintOut = [];
    $lintRc = 0;
    $tmp = tempnam(sys_get_temp_dir(), 'ct_lint_');
    file_put_contents($tmp, $instMain);
    exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOut, $lintRc);
    unlink($tmp);
    assert_true($lintRc === 0, "$name: instrumented main is valid PHP (" . implode(' ', $lintOut) . ")");
}
echo "  PASS\n";

echo "\ntest_cli_read_and_write_failures_are_errors:\n";
// A missing input, an unreadable file and an unwritable output are named on
// stderr, any other file is still instrumented, and the status is not 0.
// chmod does not deny access for root or on Windows, so those parts run only
// when a probe shows the restriction actually took effect.
$cli = realpath(__DIR__ . '/../src/instrumenter.php');
$base = sys_get_temp_dir() . '/ct_inst_fail_' . getmypid() . '_' . bin2hex(random_bytes(4));
rm_tree($base);
mkdir("$base/in", 0755, true);
file_put_contents("$base/in/good.php", "<?php\necho 1;\n");
file_put_contents("$base/in/bad.php", "<?php\necho 2;\n");
$stderrFile = "$base/stderr.txt";

$output = [];
exec('php ' . escapeshellarg($cli) . ' ' . escapeshellarg("$base/missing.php")
    . ' 2>' . escapeshellarg($stderrFile), $output, $exitCode);
$stderr = (string) @file_get_contents($stderrFile);
assert_true($exitCode !== 0, "missing file: status is not 0 (got $exitCode)");
assert_true(str_contains($stderr, 'missing.php'), "missing file: named on stderr ($stderr)");
assert_same('', implode('', $output), "missing file: no instrumented source on stdout");

chmod("$base/in/bad.php", 0000);
clearstatcache(true, "$base/in/bad.php");
$stillReadable = @file_get_contents("$base/in/bad.php") !== false;
if ($stillReadable) {
    echo "  SKIP unreadable file: chmod 000 did not deny read (root or this platform)\n";
} else {
    $output = [];
    exec('php ' . escapeshellarg($cli) . ' ' . escapeshellarg("$base/in") . ' --output ' . escapeshellarg("$base/out")
        . ' 2>' . escapeshellarg($stderrFile), $output, $exitCode);
    $stderr = (string) @file_get_contents($stderrFile);
    assert_true($exitCode !== 0, "unreadable file: status is not 0 (got $exitCode)");
    assert_true(str_contains($stderr, 'bad.php'), "unreadable file: named on stderr ($stderr)");
    assert_true(is_file("$base/out/good.php"), "unreadable file: the readable file is still instrumented");
    assert_contains('__ct_step(', (string) @file_get_contents("$base/out/good.php"),
        "unreadable file: good.php was instrumented");
}

chmod("$base/in/bad.php", 0644);
rm_tree("$base/out");
mkdir("$base/out", 0755, true);
chmod("$base/out", 0555);
$probe = "$base/out/probe_write.txt";
$writeDenied = @file_put_contents($probe, 'x') === false;
@unlink($probe);
if (!$writeDenied) {
    echo "  SKIP unwritable folder: chmod 0555 did not deny write (root or this platform)\n";
} else {
    $output = [];
    exec('php ' . escapeshellarg($cli) . ' ' . escapeshellarg("$base/in") . ' --output ' . escapeshellarg("$base/out")
        . ' 2>' . escapeshellarg($stderrFile), $output, $exitCode);
    $stderr = (string) @file_get_contents($stderrFile);
    $stdout = implode("\n", $output);
    assert_true($exitCode !== 0, "unwritable folder: status is not 0 (got $exitCode, stdout $stdout)");
    assert_true(str_contains($stderr, 'good.php') || str_contains($stderr, 'bad.php') || str_contains($stderr, "$base/out"),
        "unwritable folder: a path is named on stderr ($stderr)");
    assert_true(!str_contains($stdout, 'Instrumented 2 PHP files'),
        "unwritable folder: does not report success ($stdout)");
}
chmod("$base/out", 0755);
rm_tree($base);
echo "  PASS\n";

echo "\ntest_nested_constructs_keep_plain_behaviour:\n";
// Each program runs correctly without instrumentation and must give the same
// output and status with it.  These cases nest: match, strings, ternary,
// arrows, anonymous classes, trait adaptation, attributes, arrays, switch.
$nestedPrograms = [
    'match continuation' => "<?php\n\$x = match(1) { 1 => 2 }\n+ 3;\necho \$x;\n",
    'interpolated string ending after braces' => "<?php\n\$x = 1;\necho \"hello\n{\$x}\";\n",
    'ternary after match default' => "<?php\n\$x = match(1) { default => 1 };\n\$y = false ? 1 :\n2;\necho \$y;\n",
    'ternary in case label' => "<?php\n\$v = 1;\nswitch (\$v) {\ncase true ? 1 : 2:\n    echo \"ok\";\n    break;\n}\n",
    'ternary of arrow functions' => "<?php\n\$f = true ? fn() => 1 : fn() => 2;\necho \$f();\n",
    'arrow as match arm condition' => "<?php\necho match (true) {\n    fn() => true => \"y\",\n    default => \"n\",\n};\n",
    'anonymous class after constructor closure' => "<?php\n\$o = new class(function () {}) {\n    public \$v = 1;\n};\necho \$o->v;\n",
    'trait adaptation list' => "<?php\ntrait T { public function f() { return \"g\"; } }\nclass C {\n    use T {\n        f as g;\n    }\n}\necho (new C())->g();\n",
    'attribute inside arrow array' => "<?php\nclass A {}\n\$f = fn() => [#[A] fn() => 1];\necho \$f()[0]();\n",
    'closure inside array' => "<?php\n\$a = [\n    function () {\n        \$x = 1;\n        echo \$x;\n    },\n];\n\$a[0]();\n",
    'by-ref arrow returning a literal' => "<?php\n\$f = fn &() => 1; echo \$f();\n",
];
foreach ($nestedPrograms as $name => $source) {
    [$plainRc, $plainOut, $instRc, $instOut, $events, $instMain] = run_plain_and_instrumented(
        $instrumenter, ['main.php' => $source]
    );
    $plainOut = normalize_run_output($plainOut);
    $instOut = normalize_run_output($instOut);
    assert_same($plainRc, $instRc, "$name: instrumented status matches plain ($plainOut / $instOut)");
    assert_same($plainOut, $instOut, "$name: instrumented output matches plain");
    assert_true($plainRc === 0, "$name: plain program succeeded ($plainOut)");
    assert_true($instMain !== $source, "$name: instrumenter changed the source");
    assert_true(str_contains($instMain, '__ct_step(') || str_contains($instMain, '__ct_call(')
        || str_contains($instMain, '__ct_arrow_enter('),
        "$name: instrumented source contains a tracing call");
    $lintOut = [];
    $lintRc = 0;
    $tmp = tempnam(sys_get_temp_dir(), 'ct_lint_');
    file_put_contents($tmp, $instMain);
    exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOut, $lintRc);
    unlink($tmp);
    assert_true($lintRc === 0, "$name: instrumented main is valid PHP (" . implode(' ', $lintOut) . ")");
    if ($name === 'closure inside array') {
        $steps = step_lines_in($events, 'main.php');
        assert_true(in_array(4, $steps, true) && in_array(5, $steps, true),
            "$name: closure body statements still record steps (got " . json_encode($steps) . ")");
        assert_true($events !== [], "$name: recording produced events");
    }
}
echo "  PASS\n";

echo "\ntest_instrument_repository_and_php_examples:\n";
// Instrument every PHP file in this repository, and any example programs
// shipped with the PHP installation, and require php -l to accept each result.
$repoRoot = realpath(__DIR__ . '/..');
$phpFiles = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($repoRoot, RecursiveDirectoryIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    $path = $file->getPathname();
    if ($file->getExtension() !== 'php') continue;
    if (str_contains($path, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR)) continue;
    $phpFiles[] = $path;
}
assert_true($phpFiles !== [], "repo: found PHP files to instrument");
$instrumentedCount = 0;
foreach ($phpFiles as $path) {
    $source = file_get_contents($path);
    $instrumented = $instrumenter->instrumentSource($source, $path);
    $tmp = tempnam(sys_get_temp_dir(), 'ct_lint_');
    file_put_contents($tmp, $instrumented);
    $lintOut = [];
    $lintRc = 0;
    exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOut, $lintRc);
    unlink($tmp);
    assert_true($lintRc === 0, "repo: php -l " . substr($path, strlen($repoRoot) + 1)
        . " (" . implode(' ', $lintOut) . ")");
    if (str_contains($source, 'function') || str_contains($source, '$')) {
        assert_true($instrumented !== $source, "repo: instrumenter changed $path");
    }
    $instrumentedCount++;
}
assert_true($instrumentedCount === count($phpFiles), "repo: every PHP file was instrumented");

$exampleRoots = [];
$prefix = '';
exec('php-config --prefix 2>/dev/null', $prefixOut, $prefixRc);
if ($prefixRc === 0 && isset($prefixOut[0]) && $prefixOut[0] !== '') {
    $prefix = $prefixOut[0];
}
foreach ([
    $prefix !== '' ? "$prefix/share/php" : null,
    $prefix !== '' ? "$prefix/lib/php" : null,
    '/usr/share/php',
    '/usr/lib/php',
    '/usr/share/doc/php',
    PHP_BINDIR . '/../share/php',
    PHP_BINDIR . '/../lib/php',
] as $root) {
    if ($root !== null && is_dir($root)) $exampleRoots[] = $root;
}
$exampleFiles = [];
foreach (array_unique($exampleRoots) as $root) {
    $exIt = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($exIt as $file) {
        if ($file->getExtension() === 'php') $exampleFiles[] = $file->getPathname();
    }
}
if ($exampleFiles === []) {
    echo "  SKIP PHP installation examples: none found on this installation\n";
} else {
    foreach ($exampleFiles as $path) {
        $source = @file_get_contents($path);
        if ($source === false) continue;
        $instrumented = $instrumenter->instrumentSource($source, $path);
        $tmp = tempnam(sys_get_temp_dir(), 'ct_lint_');
        file_put_contents($tmp, $instrumented);
        $lintOut = [];
        $lintRc = 0;
        exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOut, $lintRc);
        unlink($tmp);
        assert_true($lintRc === 0, "php examples: php -l $path (" . implode(' ', $lintOut) . ")");
    }
}
echo "  PASS\n";

echo "\n" . str_repeat("=", 40) . "\n";
echo "Tests: $testCount, Passed: $passCount, Failed: $failCount\n";
if ($failCount > 0) exit(1);
echo "ALL TESTS PASSED\n";
