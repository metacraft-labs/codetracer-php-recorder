<?php
/**
 * CodeTracer PHP Source Instrumenter.
 *
 * Transforms PHP source files by inserting tracing calls:
 * - __ct_step(__FILE__, __LINE__) at each statement
 * - __ct_call(__FUNCTION__, func_get_args()) at function entry
 * - Variable capture via __ct_var()
 *
 * Usage:
 *   php src/instrumenter.php input.php > output.php
 *   php src/instrumenter.php src/ --output instrumented/
 */

class CodeTracerInstrumenter {

    public function instrumentFile(string $inputPath): string {
        $source = file_get_contents($inputPath);
        return $this->instrumentSource($source, $inputPath);
    }

    /**
     * Instrument one PHP source.
     *
     * Every function body -- top-level functions, methods and closures --
     * records a `call` when it is entered and exactly one `return` when it is
     * left, so the events nest properly whichever way a frame leaves:
     *
     *  - `return EXPR;` becomes `return __ct_return_value(EXPR);`.  The
     *    expression (and any call it makes) is evaluated first, so the
     *    `return` event follows the nested calls' events, as it must.
     *  - A bare `return;`, and every return of a by-reference function
     *    (`function &f()`, which must return the variable itself, not the
     *    copy a wrapper call would yield), becomes
     *    `{ __ct_return(); return ...; }`.  It is a block, so it stays a
     *    single statement after a brace-less `if`.
     *  - Falling off the end of the body records the return just before the
     *    closing brace.
     *
     * Every insertion goes into an existing line and no line break is added or
     * removed, so the instrumented code keeps the source's line numbers:
     * `__LINE__`, the lines PHP reports and the line in a closure's name
     * (PHP 8.4+) match the source.
     *
     * Not covered: a frame left by an exception records no `return`, and a
     * `return` inside `finally` that overrides one already executed in the
     * `try` records a second one.
     *
     * Brace depth counts the `{` of `{$var}` / `${...}` string interpolation,
     * which the tokenizer reports as T_CURLY_OPEN / T_DOLLAR_OPEN_CURLY_BRACES
     * while reporting the matching `}` as a plain character.
     */
    public function instrumentSource(string $source, string $filename = '<inline>'): string {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $output = '';
        $braceDepth = 0;
        $parenDepth = 0;
        $lastLine = 0;
        $needsStep = false;
        // A `function` keyword was seen and its body `{` is still to come.
        $pendingFunction = null;   // ['byRef' => bool, 'parenDepth' => int] or null
        $inFunctionParams = false;
        // Open function bodies, innermost last: ['depth' => brace depth inside
        // the body, 'byRef' => bool].
        $functionStack = [];
        // Open `return` statements awaiting their terminating `;`, innermost
        // last: ['brace' => int, 'paren' => int, 'close' => string].
        $returnStack = [];
        // The kind of every open brace, innermost last: 'code' (a block, a
        // function, class or closure body), 'match' (the arm list of a
        // `match`) or 'interp' (string interpolation).  Only a 'code' brace
        // is followed by a statement.  `$prevBraceKind` is the kind of the
        // brace `$prev` is, when it is one.
        $braceKinds = [];
        $prevBraceKind = null;
        // Paren depths of `match` keywords whose arm list `{` is still to come.
        $pendingMatch = [];

        // The last significant (non-whitespace, non-comment) source token
        // before the current one, and the delimiter of the string literal
        // being scanned (`"`, `` ` `` or 'heredoc'), if any.
        $prev = null;
        $inString = null;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($i > 0 && !(is_array($tokens[$i - 1])
                && in_array($tokens[$i - 1][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                $prev = $tokens[$i - 1];
            }
            if (is_array($token) && $token[0] === T_START_HEREDOC) {
                $inString = 'heredoc';
            } elseif (is_array($token) && $token[0] === T_END_HEREDOC) {
                $inString = null;
            } elseif ($token === '"' || $token === '`') {
                $inString = $inString === null ? $token : ($inString === $token ? null : $inString);
            }

            if (is_array($token)) {
                [$id, $text, $line] = $token;

                // Track line changes for step events
                if ($line !== $lastLine && $line > 0) {
                    $lastLine = $line;
                    $needsStep = true;
                }

                // Insert a step event before a statement that begins a new
                // line.  A statement begins only after `;`, `{`, `}` or the
                // open tag, outside parentheses and strings; a line break
                // anywhere else (inside an expression, after `static`, before
                // `else`, in the brace-less body of an `if`) is not a place
                // where a call can be inserted.
                if ($needsStep && $parenDepth === 0 && !$inFunctionParams && $inString === null
                    && $this->isStatementStart($id) && $this->startsStatement($prev, $prevBraceKind)
                    && !($id === T_WHILE && $this->isDoWhileTail($tokens, $i))) {
                    $output .= "__ct_step(__FILE__, $line); ";
                    $needsStep = false;
                }

                if ($id === T_MATCH) {
                    $pendingMatch[] = $parenDepth;
                }

                // `use function Foo\bar;` imports a name; it opens no body.
                if ($id === T_FUNCTION && !(is_array($prev) && $prev[0] === T_USE)) {
                    $next = $this->nextSignificant($tokens, $i);
                    $pendingFunction = [
                        'byRef' => $next !== null && $this->isAmpersand($tokens[$next]),
                        'parenDepth' => $parenDepth,
                    ];
                    $inFunctionParams = true;
                    $output .= $text;
                    continue;
                }

                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $braceDepth++;
                    $braceKinds[] = $prevBraceKind = 'interp';
                    $output .= $text;
                    continue;
                }

                if ($id === T_RETURN && $functionStack !== []) {
                    $frame = end($functionStack);
                    $next = $this->nextSignificant($tokens, $i);
                    $bare = $next === null || $tokens[$next] === ';'
                        || (is_array($tokens[$next]) && $tokens[$next][0] === T_CLOSE_TAG);
                    if ($bare || $frame['byRef']) {
                        $output .= '{ __ct_return(); return';
                        $returnStack[] = ['brace' => $braceDepth, 'paren' => $parenDepth, 'close' => 'block'];
                    } else {
                        $output .= 'return __ct_return_value(';
                        $returnStack[] = ['brace' => $braceDepth, 'paren' => $parenDepth, 'close' => 'call'];
                    }
                    continue;
                }

                if ($id === T_CLOSE_TAG && $this->endsReturn($returnStack, $braceDepth, $parenDepth)) {
                    $open = array_pop($returnStack);
                    $output .= $open['close'] === 'call' ? ');' : '; }';
                }

                $output .= $text;
            } else {
                // Single-character token
                if ($token === '(') {
                    $parenDepth++;
                    $output .= $token;
                } elseif ($token === ')') {
                    $parenDepth--;
                    if ($inFunctionParams && $pendingFunction !== null
                        && $parenDepth === $pendingFunction['parenDepth']) {
                        $inFunctionParams = false;
                    }
                    $output .= $token;
                } elseif ($token === ';') {
                    if ($this->endsReturn($returnStack, $braceDepth, $parenDepth)) {
                        $open = array_pop($returnStack);
                        $output .= $open['close'] === 'call' ? ');' : '; }';
                        continue;
                    }
                    // `function f();` in an interface or an abstract class
                    // has no body.
                    if ($pendingFunction !== null && !$inFunctionParams) {
                        $pendingFunction = null;
                    }
                    $output .= $token;
                } elseif ($token === '{') {
                    $braceDepth++;
                    $kind = 'code';
                    if ($pendingMatch !== [] && end($pendingMatch) === $parenDepth && $prev === ')') {
                        array_pop($pendingMatch);
                        $kind = 'match';
                    }
                    $braceKinds[] = $prevBraceKind = $kind;
                    $output .= $token;

                    // Insert call tracing at function body start
                    if ($pendingFunction !== null && !$inFunctionParams) {
                        $output .= ' __ct_call(__FUNCTION__, __FILE__, __LINE__);';
                        $functionStack[] = ['depth' => $braceDepth, 'byRef' => $pendingFunction['byRef']];
                        $pendingFunction = null;
                    }
                } elseif ($token === '}') {
                    if ($functionStack !== [] && end($functionStack)['depth'] === $braceDepth) {
                        // On the brace's own line: trimming the whitespace
                        // before it would drop a line break and move every
                        // later line up by one.
                        $output .= ' __ct_return(); ';
                        array_pop($functionStack);
                    }
                    $braceDepth--;
                    $prevBraceKind = array_pop($braceKinds) ?? 'code';
                    $output .= $token;
                } else {
                    $output .= $token;
                }
            }
        }

        return $output;
    }

    /** Index of the next token after `$i` that is not whitespace or a comment. */
    private function nextSignificant(array $tokens, int $i): ?int {
        for ($j = $i + 1; $j < count($tokens); $j++) {
            $t = $tokens[$j];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $j;
        }
        return null;
    }

    /**
     * Whether `$token` is `&`.  Since PHP 8.1 the tokenizer reports it as
     * T_AMPERSAND_(NOT_)FOLLOWED_BY_VAR_OR_VARARG rather than a plain
     * character (https://wiki.php.net/rfc/pure-intersection-types).
     */
    private function isAmpersand($token): bool {
        if ($token === '&') return true;
        if (!is_array($token)) return false;
        return (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG')
                && $token[0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)
            || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG')
                && $token[0] === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG);
    }

    /** Whether a statement end at this depth terminates the innermost open `return`. */
    private function endsReturn(array $returnStack, int $braceDepth, int $parenDepth): bool {
        if ($returnStack === []) return false;
        $open = end($returnStack);
        return $open['brace'] === $braceDepth && $open['paren'] === $parenDepth;
    }

    /**
     * Tokens that can begin a statement worth a step.  `else`, `elseif`,
     * `catch`, `finally` and `case` continue a statement already open, so
     * nothing may be inserted before them.
     */
    private function isStatementStart(int $tokenId): bool {
        return in_array($tokenId, [
            T_VARIABLE, T_IF, T_WHILE, T_FOR, T_FOREACH,
            T_SWITCH, T_RETURN, T_ECHO, T_PRINT, T_THROW, T_TRY,
        ]);
    }

    /**
     * Whether a statement can begin right after the token `$prev`;
     * `$braceKind` is the kind of `$prev` when it is a brace.
     */
    private function startsStatement($prev, ?string $braceKind): bool {
        if ($prev === null) return true;
        if (is_array($prev)) return $prev[0] === T_OPEN_TAG;
        if ($prev === '{' || $prev === '}') return $braceKind === 'code';
        return $prev === ';';
    }

    /**
     * Whether the `while` at `$i` ends a `do ... while (...);` rather than
     * opening a loop: its condition is followed by `;` or `?>` instead of a
     * body.  Nothing may be inserted between a `do` body and its `while`.
     * A `while (...);` loop with an empty body matches too, and only loses
     * its step.
     */
    private function isDoWhileTail(array $tokens, int $i): bool {
        $depth = 0;
        for ($j = $i + 1; $j < count($tokens); $j++) {
            if ($tokens[$j] === '(') {
                $depth++;
            } elseif ($tokens[$j] === ')' && --$depth === 0) {
                $next = $this->nextSignificant($tokens, $j);
                return $next === null || $tokens[$next] === ';'
                    || (is_array($tokens[$next]) && $tokens[$next][0] === T_CLOSE_TAG);
            }
        }
        return false;
    }

    public function instrumentDirectory(string $inputDir, string $outputDir): int {
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($inputDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                // Copy non-PHP files as-is
                $relPath = substr($file->getPathname(), strlen($inputDir));
                $destPath = $outputDir . $relPath;
                $destDir = dirname($destPath);
                if (!is_dir($destDir)) mkdir($destDir, 0755, true);
                copy($file->getPathname(), $destPath);
                continue;
            }

            $relPath = substr($file->getPathname(), strlen($inputDir));
            $destPath = $outputDir . $relPath;
            $destDir = dirname($destPath);
            if (!is_dir($destDir)) mkdir($destDir, 0755, true);

            $instrumented = $this->instrumentFile($file->getPathname());
            file_put_contents($destPath, $instrumented);
            $count++;
        }

        return $count;
    }
}

// CLI entry point
if (php_sapi_name() === 'cli' && isset($argv[1])) {
    $instrumenter = new CodeTracerInstrumenter();

    if (is_dir($argv[1])) {
        $outputDir = $argv[2] ?? $argv[1] . '_instrumented';
        if (isset($argv[2]) && $argv[2] === '--output' && isset($argv[3])) {
            $outputDir = $argv[3];
        }
        $count = $instrumenter->instrumentDirectory($argv[1], $outputDir);
        echo "Instrumented $count PHP files → $outputDir\n";
    } else {
        echo $instrumenter->instrumentFile($argv[1]);
    }
}
