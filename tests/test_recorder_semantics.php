<?php
/**
 * Focused recorder-semantics tests: one small program per rule, each
 * recorded through the real extension and decoded by `ct-print --full`.
 *
 * test_e2e.php covers whole programs per universal-checklist category;
 * this file pins the individual rules those programs rely on, so a
 * regression names the rule it broke:
 *
 *   - a step per executed statement (not per line, not per function);
 *   - the step's values are the frame's defined locals, with call
 *     arguments appearing once, on the callee's entry step;
 *   - thrown exceptions -- user and internal -- produce a Raise record,
 *     an Error I/O event, a Catch where handled, and an exception exit
 *     for each frame they escape; `exit()` is none of these;
 *   - generator stretches return what they yielded, and an exception
 *     escaping a generator exits its stretch by that exception.
 *
 * No mocks: real `php` subprocesses, the real trace writer, the canonical
 * reader.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/ct_harness.php';

/** Record an inline program; returns [projection, ct-print document, run]. */
function ct_record_source(string $name, string $source, array $args = []): array {
    $dir = sys_get_temp_dir() . '/ct_php_sem_' . bin2hex(random_bytes(6));
    mkdir($dir, 0755, true);
    $path = "$dir/$name.php";
    file_put_contents($path, $source);
    $rec = ct_record($path, $args);
    [$events, $doc] = ct_decode_with_doc($rec['traceDir']);
    return [ct_project($events), $doc, $rec, $events];
}

/** Steps of one function, as [line, vars] pairs. */
function ct_steps_of(array $proj, string $fn): array {
    $out = [];
    foreach (($proj['Step'] ?? []) as $s) {
        if ($s['function'] === $fn) $out[] = [$s['line'], ct_step_vars($s)];
    }
    return $out;
}

echo "==> recorder semantics\n";

// ---------------------------------------------------------------------------
// Steps
// ---------------------------------------------------------------------------

echo "\n-- two statements on one line are two steps\n";
[$proj] = ct_record_source('two_on_a_line', <<<'PHP'
<?php
function f(): int {
    $a = 1; $b = 2;
    return $a + $b;
}
f();
PHP);
ct_assert_eq(
    [[2, []], [3, []], [3, [['a', ['Int', 1]]]], [4, [['a', ['Int', 1]], ['b', ['Int', 2]]]]],
    ct_steps_of($proj, 'f'),
    'f: entry step, then one step per statement -- line 3 twice');

echo "\n-- a loop body is stepped once per iteration\n";
[$proj] = ct_record_source('loop', <<<'PHP'
<?php
function sum3(): int {
    $s = 0;
    for ($i = 0; $i < 3; $i++) {
        $s += $i;
    }
    return $s;
}
sum3();
PHP);
$bodySteps = array_values(array_filter(ct_steps_of($proj, 'sum3'), fn($s) => $s[0] === 5));
ct_assert_eq(
    [
        [5, [['s', ['Int', 0]], ['i', ['Int', 0]]]],
        [5, [['s', ['Int', 0]], ['i', ['Int', 1]]]],
        [5, [['s', ['Int', 1]], ['i', ['Int', 2]]]],
    ],
    $bodySteps,
    'sum3: exactly 3 steps at the loop body, with the loop variable advancing');

echo "\n-- call arguments appear once, on the callee's entry step\n";
[$proj] = ct_record_source('args', <<<'PHP'
<?php
function twice(int $n): int {
    return $n * 2;
}
$k = 7;
$r = twice($k);
PHP);
ct_assert_eq(
    [[2, [['n', ['Int', 7]]]], [3, [['n', ['Int', 7]]]]],
    ct_steps_of($proj, 'twice'),
    'twice: n is on the entry step and the return statement, once each');
ct_assert_eq(
    [[1, []], [5, []], [6, [['k', ['Int', 7]]]]],
    ct_steps_of($proj, '<toplevel>'),
    '<toplevel>: the caller\'s step carries only its own variables');

echo "\n-- a reference is recorded as the value it refers to\n";
[$proj] = ct_record_source('refs', <<<'PHP'
<?php
function bump(int &$v): void {
    $v++;
}
function run(): int {
    $x = 41;
    bump($x);
    return $x;
}
run();
PHP);
ct_assert_eq(
    [[5, []], [6, []], [7, [['x', ['Int', 41]]]], [8, [['x', ['Int', 42]]]]],
    ct_steps_of($proj, 'run'),
    'run: the by-reference local reads as its integer value, before and after');
ct_assert_eq(
    [[2, [['v', ['Int', 41]]]], [3, [['v', ['Int', 41]]]], [4, [['v', ['Int', 42]]]]],
    ct_steps_of($proj, 'bump'),
    'bump: the by-reference parameter reads as its integer value');

// ---------------------------------------------------------------------------
// Values
// ---------------------------------------------------------------------------

echo "\n-- values: their text and type, strings cut after 1024 bytes\n";
// Booleans, floats, arrays and objects are recorded as text typed by their
// PHP type (an object by its class); a string longer than 1024 bytes keeps
// its first 1024 followed by `...`.  The same holds for a return value --
// one the caller uses: a discarded result is passed no return slot.
[$proj, $doc] = ct_record_source('values', <<<'PHP'
<?php
function values(): string {
    $f = false;
    $t = true;
    $d = 1.5;
    $s1024 = str_repeat("a", 1024);
    $s1025 = str_repeat("b", 1025);
    $a = [1, 2, 3];
    $o = new ArrayObject();
    return "x";
}
function no(): bool { return false; }
function eighth(): float { return 0.125; }
function exact(): string { return str_repeat("e", 1024); }
function longer(): string { return str_repeat("c", 1025); }
$r = [values(), no(), eighth(), exact(), longer()];
PHP);
$last = array_values(array_filter($proj['Step'] ?? [],
    fn($s) => $s['function'] === 'values' && $s['line'] === 10));
ct_assert_eq(1, count($last), 'values: one step at the return statement');
ct_assert_eq(
    [
        ['f', ['Raw', 'false'], 'boolean'],
        ['t', ['Raw', 'true'], 'boolean'],
        ['d', ['Raw', '1.5'], 'float'],
        ['s1024', ['Raw', str_repeat('a', 1024)], 'string'],
        ['s1025', ['Raw', str_repeat('b', 1024) . '...'], 'string'],
        ['a', ['Raw', 'Array(3)'], 'array'],
        ['o', ['Raw', 'ArrayObject {}'], 'ArrayObject'],
    ],
    array_map(fn($v) => [$v['name'], ct_value_brief($v['value']), ct_type_name($doc, $v['value'])],
        $last[0]['vars'] ?? []),
    'values: each local as text of its type at the return statement');
ct_assert_eq(
    [
        ['values', ['Raw', 'x'], 'string'],
        ['no', ['Raw', 'false'], 'boolean'],
        ['eighth', ['Raw', '0.125'], 'float'],
        ['exact', ['Raw', str_repeat('e', 1024)], 'string'],
        ['longer', ['Raw', str_repeat('c', 1024) . '...'], 'string'],
    ],
    array_map(fn($r) => [$r['function'], ct_value_brief($r['return_value']),
        ct_type_name($doc, $r['return_value'])], $proj['Return'] ?? []),
    'values: each return value as text of its type');

echo "\n-- a string keeps bytes after a NUL, and a cut at 1024 does not split a character\n";
// The writer takes a C string for register_variable_raw, so a NUL used to
// end the recorded value.  The length-aware encoder keeps the rest.  A
// 1024-byte cap that lands inside a UTF-8 sequence used to leave a partial
// character; the recorded prefix now stops on a character boundary.
[$proj, $doc] = ct_record_source('string_bytes', <<<'PHP'
<?php
function strings(): string {
    $nul = "ab\0cd";
    $utf = str_repeat("a", 1023) . "é";
    $bin = "\xff\xfe";
    return $nul;
}
$r = [strings()];
PHP);
$last = array_values(array_filter($proj['Step'] ?? [],
    fn($s) => $s['function'] === 'strings' && $s['line'] === 6));
ct_assert_eq(1, count($last), 'string_bytes: one step at the return statement');
ct_assert_eq(
    [
        ['nul', ['Raw', "ab\0cd"], 'string'],
        ['utf', ['Raw', str_repeat('a', 1023) . '...'], 'string'],
        ['bin', ['Raw', "b'\\xff\\xfe'"], 'string'],
    ],
    array_map(fn($v) => [$v['name'], ct_value_brief($v['value']), ct_type_name($doc, $v['value'])],
        $last[0]['vars'] ?? []),
    'string_bytes: NUL kept, UTF-8 cut on a character, non-text bytes as a bytes literal');
ct_assert_eq(
    [['strings', ['Raw', "ab\0cd"], 'string']],
    array_map(fn($r) => [$r['function'], ct_value_brief($r['return_value']),
        ct_type_name($doc, $r['return_value'])], $proj['Return'] ?? []),
    'string_bytes: the return value keeps the bytes after the NUL');

echo "\n-- ct-print --full of a non-text string is valid JSON\n";
[$proj, $doc, $rec] = ct_record_source('non_text', <<<'PHP'
<?php
function blob(): string {
    $s = "\xff\xfe";
    return $s;
}
$r = blob();
PHP);
$jsonPath = $rec['traceDir'] . '/events.json';
$rawJson = is_file($jsonPath) ? file_get_contents($jsonPath) : '';
ct_assert_true($rawJson !== '' && mb_check_encoding($rawJson, 'UTF-8'),
    'non_text: ct-print --full output is valid UTF-8',
    'events.json is missing or not UTF-8');
$decoded = json_decode($rawJson, true);
ct_assert_true(is_array($decoded),
    'non_text: ct-print --full output is valid JSON',
    'json_decode failed: ' . json_last_error_msg());
ct_assert_eq(
    [['blob', ['Raw', "b'\\xff\\xfe'"]]],
    array_map(fn($r) => [$r['function'], ct_value_brief($r['return_value'])],
        $proj['Return'] ?? []),
    'non_text: the return value is the bytes literal the other recorders write');

echo "\n-- a clip at 1024 looks only at the kept prefix, including a cut character\n";
// Checking the whole string for UTF-8 made a loop over a 1 MB value walk
// every byte at every statement.  Only the kept prefix is text or not; a
// character the 1024-byte limit cuts still counts as text.  A later invalid
// byte must not change the recorded prefix, and the recorded sizes of a
// 1025-byte string and a 1 MB string must match.
[$proj] = ct_record_source('utf8_kept_prefix', <<<'PHP'
<?php
function prefixes(): string {
    $short = str_repeat("a", 1025);
    $long = str_repeat("a", 1024) . "\xff" . str_repeat("z", 1000000);
    $cut = str_repeat("a", 1023) . "é" . "\xff" . str_repeat("z", 10000);
    $bad = "\xff" . str_repeat("a", 2000);
    return $short;
}
$r = [prefixes()];
PHP);
$last = array_values(array_filter($proj['Step'] ?? [],
    fn($s) => $s['function'] === 'prefixes' && $s['line'] === 7));
ct_assert_eq(1, count($last), 'utf8_kept_prefix: one step at the return statement');
$recorded = [];
foreach (($last[0]['vars'] ?? []) as $v) {
    $recorded[$v['name']] = ct_value_brief($v['value']);
}
$shortRepr = $recorded['short'][1] ?? null;
$longRepr = $recorded['long'][1] ?? null;
ct_assert_eq(['Raw', str_repeat('a', 1024) . '...'], $recorded['short'] ?? null,
    'utf8_kept_prefix: a 1025-byte ASCII string is clipped to 1024 plus ...');
ct_assert_eq(['Raw', str_repeat('a', 1024) . '...'], $recorded['long'] ?? null,
    'utf8_kept_prefix: a 1 MB string whose kept prefix is text is recorded as that text');
ct_assert_eq(['Raw', str_repeat('a', 1023) . '...'], $recorded['cut'] ?? null,
    'utf8_kept_prefix: a character the 1024-byte limit cuts still records as text');
ct_assert_true(is_string($recorded['bad'][1] ?? null) && str_starts_with($recorded['bad'][1], "b'"),
    'utf8_kept_prefix: invalid bytes inside the kept prefix are a bytes literal',
    'bad was: ' . json_encode($recorded['bad'] ?? null));
ct_assert_eq(
    [strlen((string)$shortRepr), strlen((string)$shortRepr)],
    [strlen((string)$shortRepr), strlen((string)$longRepr)],
    'utf8_kept_prefix: the 1025-byte and 1 MB recordings keep the same prefix size');

echo "\n-- exception messages and stdout keep NULs and do not put invalid UTF-8 in the recording\n";
[$proj, $doc, $rec] = ct_record_source('event_bytes', <<<'PHP'
<?php
function shout(): void {
    echo "ab\0cd";
    echo "\xff\xfe";
    throw new RuntimeException("ab\0cd\xff");
}
try { shout(); } catch (RuntimeException $e) { }
PHP);
$jsonPath = $rec['traceDir'] . '/events.json';
$rawJson = is_file($jsonPath) ? file_get_contents($jsonPath) : '';
ct_assert_true($rawJson !== '' && mb_check_encoding($rawJson, 'UTF-8'),
    'event_bytes: ct-print --full output is valid UTF-8',
    'events.json is missing or not UTF-8');
$decoded = json_decode($rawJson, true);
ct_assert_true(is_array($decoded),
    'event_bytes: ct-print --full output is valid JSON',
    'json_decode failed: ' . json_last_error_msg());
ct_assert_eq(
    [
        [0, 'stdout', "b'ab\\x00cd'"],
        [0, 'stdout', "b'\\xff\\xfe'"],
        [11, '', "b'ab\\x00cd\\xff'"],
    ],
    array_map(fn($e) => [$e['kind'], $e['metadata'], $e['content']], $proj['Event'] ?? []),
    'event_bytes: stdout and the Error event keep the prepared bytes');
ct_assert_eq([['RuntimeException', "b'ab\\x00cd\\xff'", 'shout:5']],
    array_map(fn($r) => [$r['type'], $r['message'], $r['function'] . ':' . $r['line']], $proj['Raise'] ?? []),
    'event_bytes: the Raise message is the prepared bytes');
$shoutExit = null;
foreach ($proj['Return'] ?? [] as $r) {
    if ($r['function'] === 'shout') $shoutExit = $r['exception'];
}
ct_assert_eq(['Error', "b'ab\\x00cd\\xff'"], ct_value_brief($shoutExit),
    'event_bytes: the exception exit carries the prepared message');

echo "\n-- program output and exception messages are recorded whole\n";
// Values of variables stay clipped at 1024 bytes.  stdout and exception
// messages do not: a 5000-byte echo and a 3000-byte message must come
// back from the decoded recording as those whole strings.  A missing
// recording, a missing Write / Error / Raise / exception-exit, or a
// clipped `...` all fail these comparisons.
[$proj, $doc, $rec] = ct_record_source('whole_output', <<<'PHP'
<?php
echo str_repeat("x", 5000);
PHP);
ct_assert_eq(0, $rec['status'], 'whole_output: the program ran');
ct_assert_eq(str_repeat('x', 5000), $rec['stdout'],
    'whole_output: the program printed 5000 bytes');
$writes = [];
foreach (($proj['Event'] ?? []) as $ev) {
    if (($ev['kind'] ?? null) === 0 && ($ev['metadata'] ?? null) === 'stdout') {
        $writes[] = $ev['content'];
    }
}
ct_assert_true($writes !== [],
    'whole_output: the recording has a stdout Write event',
    'events=' . json_encode($proj['Event'] ?? []));
ct_assert_eq(str_repeat('x', 5000), implode('', $writes),
    'whole_output: decoded stdout is the whole 5000-byte text');

[$proj, $doc, $rec] = ct_record_source('whole_exception', <<<'PHP'
<?php
function shout(): void {
    throw new RuntimeException(str_repeat("m", 3000));
}
try { shout(); } catch (RuntimeException $e) { }
PHP);
ct_assert_eq(0, $rec['status'], 'whole_exception: the program ran');
$wantMsg = str_repeat('m', 3000);
$errEvents = [];
foreach (($proj['Event'] ?? []) as $ev) {
    if (($ev['kind'] ?? null) === 11) $errEvents[] = $ev['content'];
}
ct_assert_eq([$wantMsg], $errEvents,
    'whole_exception: the Error event is the whole 3000-byte message');
ct_assert_eq([['RuntimeException', $wantMsg]],
    array_map(fn($r) => [$r['type'], $r['message']], $proj['Raise'] ?? []),
    'whole_exception: the Raise message is the whole 3000-byte message');
$shoutExit = null;
foreach ($proj['Return'] ?? [] as $r) {
    if ($r['function'] === 'shout') $shoutExit = $r['exception'];
}
ct_assert_true($shoutExit !== null,
    'whole_exception: shout() has an exception exit',
    'returns=' . json_encode($proj['Return'] ?? []));
ct_assert_eq(['Error', $wantMsg], ct_value_brief($shoutExit),
    'whole_exception: the exception exit carries the whole 3000-byte message');

echo "\n-- a two-byte character split between two writes is recorded as that character\n";
// `readfile()` can hand ub_write the first byte of a UTF-8 character and
// then the rest.  Each piece on its own is not text; together they are.
// The decoded stdout must be the whole character, not two bytes literals.
[$proj, $doc, $rec] = ct_record_source('split_utf8', <<<'PHP'
<?php
echo "\xC3";
echo "\xA9";
PHP);
ct_assert_eq(0, $rec['status'], 'split_utf8: the program ran');
ct_assert_eq("\xC3\xA9", $rec['stdout'],
    'split_utf8: the program printed the two-byte character');
$writes = [];
foreach (($proj['Event'] ?? []) as $ev) {
    if (($ev['kind'] ?? null) === 0 && ($ev['metadata'] ?? null) === 'stdout') {
        $writes[] = $ev['content'];
    }
}
ct_assert_true($writes !== [],
    'split_utf8: the recording has a stdout Write event',
    'events=' . json_encode($proj['Event'] ?? []));
ct_assert_eq("\xC3\xA9", implode('', $writes),
    'split_utf8: decoded stdout is the whole two-byte character');
foreach ($writes as $piece) {
    ct_assert_true(!is_string($piece) || !str_starts_with($piece, "b'"),
        'split_utf8: a split piece is not recorded as a bytes literal',
        'piece was: ' . json_encode($piece));
}

echo "\n-- incomplete bytes left at the last write are recorded at the end of the request\n";
[$proj, $doc, $rec] = ct_record_source('split_utf8_tail', <<<'PHP'
<?php
echo "ok";
echo "\xC3";
PHP);
ct_assert_eq(0, $rec['status'], 'split_utf8_tail: the program ran');
$writes = [];
foreach (($proj['Event'] ?? []) as $ev) {
    if (($ev['kind'] ?? null) === 0 && ($ev['metadata'] ?? null) === 'stdout') {
        $writes[] = $ev['content'];
    }
}
ct_assert_true($writes !== [],
    'split_utf8_tail: the recording has a stdout Write event',
    'events=' . json_encode($proj['Event'] ?? []));
$joined = implode('', $writes);
ct_assert_true(str_starts_with($joined, 'ok'),
    'split_utf8_tail: the complete prefix is recorded',
    'joined was: ' . json_encode($joined));
ct_assert_true(str_contains($joined, "\xC3") || str_contains($joined, "\\xc3"),
    'split_utf8_tail: the leftover incomplete byte is written at the end of the request',
    'joined was: ' . json_encode($joined));

// ---------------------------------------------------------------------------
// Exceptions
// ---------------------------------------------------------------------------

echo "\n-- an exception thrown by the engine is recorded like a user throw\n";
[$proj, $doc] = ct_record_source('internal_throw', <<<'PHP'
<?php
function divide(int $a, int $b): int {
    return intdiv($a, $b);
}
function safe(): string {
    try {
        return (string) divide(1, 0);
    } catch (DivisionByZeroError $e) {
        return "caught";
    }
}
safe();
PHP);
ct_assert_eq([['DivisionByZeroError', 'Division by zero', 'divide:3']],
    array_map(fn($r) => [$r['type'], $r['message'], $r['function'] . ':' . $r['line']], $proj['Raise'] ?? []),
    'internal_throw: intdiv() raising is a Raise in the calling frame');
ct_assert_eq([['DivisionByZeroError', 'safe']],
    array_map(fn($c) => [$c['type'], $c['function']], $proj['Catch'] ?? []),
    'internal_throw: the catch in safe() is a Catch');
ct_assert_eq([[11, '', 'Division by zero']],
    array_map(fn($e) => [$e['kind'], $e['metadata'], $e['content']], $proj['Event'] ?? []),
    'internal_throw: one Error event with the message');
$byFn = [];
foreach ($proj['Return'] as $r) {
    $byFn[$r['function']] = $r['exception'] === null ? null
        : [ct_value_brief($r['exception']), ct_type_name($doc, $r['exception'])];
}
ct_assert_eq(['divide' => [['Error', 'Division by zero'], 'DivisionByZeroError'], 'safe' => null], $byFn,
    'internal_throw: divide() exits by the exception, safe() returns');

echo "\n-- an exception escaping several frames exits each of them\n";
[$proj, $doc] = ct_record_source('propagate', <<<'PHP'
<?php
function inner(): void { throw new LogicException("deep"); }
function middle(): void { inner(); }
function outer(): string {
    try { middle(); } catch (LogicException $e) { return "ok"; }
    return "no";
}
outer();
PHP);
ct_assert_eq(
    [
        ['inner', ['Error', 'deep'], 'LogicException'],
        ['middle', ['Error', 'deep'], 'LogicException'],
        ['outer', null, null],
    ],
    array_map(fn($r) => [$r['function'],
        $r['exception'] === null ? null : ct_value_brief($r['exception']),
        ct_type_name($doc, $r['exception'])], $proj['Return']),
    'propagate: inner and middle exit by the exception, outer catches and returns');
ct_assert_eq(1, count($proj['Raise'] ?? []), 'propagate: one throw, one Raise');
ct_assert_eq([['LogicException', 'outer']],
    array_map(fn($c) => [$c['type'], $c['function']], $proj['Catch'] ?? []),
    'propagate: one Catch, in outer');

echo "\n-- exit() is not an exception\n";
[$proj, $doc, $rec] = ct_record_source('exit_in_function', <<<'PHP'
<?php
function leave(): void {
    echo "bye\n";
    exit(3);
}
leave();
echo "unreachable\n";
PHP);
ct_assert_eq(3, $rec['status'], 'exit_in_function: the program exits with 3');
ct_assert_eq(0, count($proj['Raise'] ?? []), 'exit_in_function: no Raise');
ct_assert_eq([[0, "bye\n"]],
    array_map(fn($e) => [$e['kind'], $e['content']], $proj['Event'] ?? []),
    'exit_in_function: the only event is the Write; exit() is not an Error');
ct_assert_eq([['leave', null]],
    array_map(fn($r) => [$r['function'], $r['exception']], $proj['Return'] ?? []),
    'exit_in_function: leave() does not exit by an exception');

echo "\n-- an exception escaping a generator exits that stretch\n";
[$proj, $doc] = ct_record_source('generator_throw', <<<'PHP'
<?php
function gen(): Generator {
    yield 1;
    throw new RuntimeException("gen-fail");
}
function consume(): string {
    $g = gen();
    try {
        foreach ($g as $v) { }
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return "done";
}
$r = consume();
PHP);
ct_assert_eq(
    [
        ['gen', ['Raw', 'Generator {}'], null],
        ['gen', ['Int', 1], null],
        ['gen', ['None', null], [['Error', 'gen-fail'], 'RuntimeException']],
        ['consume', ['Raw', 'gen-fail'], null],
    ],
    array_map(fn($r) => [$r['function'], ct_value_brief($r['return_value']),
        $r['exception'] === null ? null : [ct_value_brief($r['exception']), ct_type_name($doc, $r['exception'])]],
        $proj['Return']),
    'generator_throw: creation, the yield, then the stretch that throws');
ct_assert_eq([['RuntimeException', 'gen-fail', 'gen:4']],
    array_map(fn($r) => [$r['type'], $r['message'], $r['function'] . ':' . $r['line']], $proj['Raise'] ?? []),
    'generator_throw: the Raise is inside the generator, at the throw');

echo "\n-- a stretch that suspends at `yield from` yields nothing itself\n";
[$proj] = ct_record_source('yield_from', <<<'PHP'
<?php
function inner(): Generator { yield 1; yield 2; return 3; }
function outer(): Generator {
    $v = yield from inner();
    yield $v;
    yield from [10, 20];
}
$out = [];
foreach (outer() as $x) { $out[] = $x; }
PHP);
$retsOf = fn(string $fn) => array_values(array_map(fn($r) => ct_value_brief($r['return_value']),
    array_filter($proj['Return'], fn($r) => $r['function'] === $fn)));
ct_assert_eq(
    [['Raw', 'Generator {}'], ['Int', 1], ['Int', 2], ['Int', 3]],
    $retsOf('inner'),
    'yield_from: the delegate\'s stretches yield 1, 2 and return 3');
// No value is projected as None (the VoidReturn marker).
ct_assert_eq(
    [['Raw', 'Generator {}'], ['None', null], ['Int', 3], ['None', null], ['Raw', 'null']],
    $retsOf('outer'),
    'yield_from: outer\'s delegating stretches return no value; `yield $v` returns 3');

echo "\n-- `yield yield from` keeps the yielded values\n";
[$proj] = ct_record_source('yield_yield_from', <<<'PHP'
<?php
function inner(): Generator { yield 1; return 9; }
function outer(): Generator {
    yield yield from inner();
}
$out = [];
foreach (outer() as $x) { $out[] = $x; }
PHP);
$retsOf = fn(string $fn) => array_values(array_map(fn($r) => ct_value_brief($r['return_value']),
    array_filter($proj['Return'], fn($r) => $r['function'] === $fn)));
ct_assert_eq(
    [['Raw', 'Generator {}'], ['None', null], ['Int', 9], ['Raw', 'null']],
    $retsOf('outer'),
    'yield_yield_from: outer yields nothing while delegating, then yields the delegate return 9');

echo "\n-- `yield from yield \$x` keeps the inner yield's value\n";
[$proj] = ct_record_source('yield_from_yield', <<<'PHP'
<?php
function g(): Generator {
    $x = [7, 8];
    yield from yield $x;
}
$gen = g();
$got = [$gen->current()];
$gen->send([7, 8]);
while ($gen->valid()) {
    $got[] = $gen->current();
    $gen->send(null);
}
PHP);
$retsOf = fn(string $fn) => array_values(array_map(fn($r) => ct_value_brief($r['return_value']),
    array_filter($proj['Return'], fn($r) => $r['function'] === $fn)));
ct_assert_eq(
    [['Raw', 'Generator {}'], ['Raw', 'Array(2)'], ['None', null], ['Raw', 'null']],
    $retsOf('g'),
    'yield_from_yield: the inner `yield $x` returns the array; the yield-from stretch yields nothing');

echo "\n-- `yield from yield \$x` over several lines resumes on the inner yield\n";
// On PHP 8.1 to 8.3 a suspended generator's opline is the following
// opcode.  When `yield from` is the next line, looking at opline first
// reports the outer line.  The resume step must be the inner `yield`.
[$proj] = ct_record_source('yield_from_yield_lines', <<<'PHP'
<?php
function g(): Generator {
    $x = [7, 8];
    yield from
        yield $x;
}
$gen = g();
$got = [$gen->current()];
$gen->send([7, 8]);
while ($gen->valid()) {
    $got[] = $gen->current();
    $gen->send(null);
}
PHP);
$gSteps = [];
foreach (($proj['Step'] ?? []) as $s) {
    if ($s['function'] === 'g') $gSteps[] = $s['line'];
}
ct_assert_true($gSteps !== [],
    'yield_from_yield_lines: the generator has steps',
    'steps=' . json_encode($proj['Step'] ?? []));
// Line 4 is `yield from`, line 5 is `yield $x`.  The stretch that
// resumes after the inner yield must start on line 5, not line 4.
$resumeLines = array_values(array_filter($gSteps, fn($line) => $line === 4 || $line === 5));
ct_assert_true(in_array(5, $resumeLines, true),
    'yield_from_yield_lines: a resume step is on the inner yield line',
    'g steps=' . json_encode($gSteps));
$retsOf = fn(string $fn) => array_values(array_map(fn($r) => ct_value_brief($r['return_value']),
    array_filter($proj['Return'], fn($r) => $r['function'] === $fn)));
ct_assert_eq(
    [['Raw', 'Generator {}'], ['Raw', 'Array(2)'], ['None', null], ['Raw', 'null']],
    $retsOf('g'),
    'yield_from_yield_lines: the inner yield still returns the array');

echo "\n-- a yield whose value is unused delivers nothing\n";
[$proj] = ct_record_source('yield_unused', <<<'PHP'
<?php
function g(): Generator {
    yield 1;
    yield 2;
}
foreach (g() as $v) { }
PHP);
$names = [];
foreach (($proj['Step'] ?? []) as $s) {
    foreach ($s['vars'] as $v) $names[$v['name']] = true;
}
ct_assert_true(!isset($names['<sent>']),
    'yield_unused: no <sent> value when the yield expression is a statement',
    'variables seen: ' . json_encode(array_keys($names)));

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------

echo "\n" . str_repeat('=', 64) . "\n";
$total = $GLOBALS['__ct_tests'];
$pass  = $GLOBALS['__ct_passed'];
$fail  = $GLOBALS['__ct_failed'];
$skip  = $GLOBALS['__ct_skipped'];
echo "Tests: $total, Passed: $pass, Failed: $fail, Skipped: $skip\n";
if ($fail > 0) {
    echo "\nFailures:\n";
    foreach ($GLOBALS['__ct_failures'] as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
echo "ALL RECORDER-SEMANTICS TESTS PASSED\n";
