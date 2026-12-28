<?php
/**
 * CodeTracer PHP Source Instrumenter.
 *
 * Transforms PHP source files by inserting tracing calls:
 * - __ct_step(__FILE__, __LINE__) at each statement
 * - __ct_call(__FUNCTION__, __FILE__, __LINE__) at function entry
 * - Variable capture via __ct_var()
 *
 * Usage:
 *   php src/instrumenter.php input.php > output.php
 *   php src/instrumenter.php src/ --output instrumented/
 */

class CodeTracerInstrumenter {

    /** Number of files the last directory run could not read or write. */
    public int $failureCount = 0;

    public function instrumentFile(string $inputPath): string {
        $source = @file_get_contents($inputPath);
        if ($source === false) {
            throw new RuntimeException("Cannot read $inputPath");
        }
        return $this->instrumentSource($source, $inputPath);
    }

    /**
     * Instrument one PHP source.
     *
     * Every function body -- top-level functions, methods, closures and
     * arrow functions -- records a `call` when it is entered and exactly one
     * `return` when it is left, so the events nest properly whichever way a
     * frame leaves:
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
     *  - An arrow function `fn(...) => EXPR` becomes
     *    `fn(...) => __ct_arrow_enter(...) ? __ct_return_value(EXPR) : null`
     *    (or `__ct_arrow_return_ref(__ct_arrow_enter(...), EXPR)` when it
     *    returns by reference), so `$this`, nested arrows and argument lists
     *    keep working.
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
        $bracketDepth = 0;
        $lastLine = 0;
        $needsStep = false;
        // A `function` keyword was seen and its body `{` is still to come.
        $pendingFunction = null;   // ['byRef' => bool, 'parenDepth' => int] or null
        // A `fn` keyword was seen and its `=>` is still to come.
        $pendingArrow = null;
        $inFunctionParams = false;
        // Open function bodies, innermost last: ['depth' => brace depth inside
        // the body, 'byRef' => bool].
        $functionStack = [];
        // Open arrow-function expressions, innermost last:
        // ['paren' => int, 'bracket' => int, 'brace' => int, 'byRef' => bool].
        $arrowStack = [];
        // Open `return` statements awaiting their terminating `;`, innermost
        // last: ['brace' => int, 'paren' => int, 'close' => string].
        $returnStack = [];
        // The kind of every open brace, innermost last: 'code' (a block, a
        // function, class or closure body), 'class' (class/interface/trait/enum
        // member list), 'match' (the arm list of a `match`) or 'interp'
        // (string interpolation).  Only a 'code' brace is followed by a
        // statement.  `$prevBraceKind` is the kind of the brace `$prev` is,
        // when it is one.
        $braceKinds = [];
        $prevBraceKind = null;
        // Paren depths of `match` keywords whose arm list `{` is still to come.
        $pendingMatch = [];
        // `{` of a class-like declaration is still to come.
        $pendingClassLike = false;
        // `case` / `default` / alternative-syntax header / label whose `:`
        // is still to come, and whether the last `:` begins a statement list.
        $pendingCaseColon = false;
        $pendingAltColon = false;
        $colonStartsStatement = false;
        $ternaryDepth = 0;
        // Paren depth of the innermost `if (` / `for (` / ... whose `)` may
        // be followed by `:`.
        $altParenStack = [];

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

            if (is_array($token) && $token[2] > 0 && $token[2] !== $lastLine) {
                $lastLine = $token[2];
                $needsStep = true;
            }
            // A newline is reported on the line it leaves, so a statement
            // that begins with a character token (`(`, `[`, `"`) would
            // otherwise keep the previous line and miss its step.
            if (is_array($token) && $token[0] === T_WHITESPACE && str_contains($token[1], "\n")) {
                $lastLine = $token[2] + substr_count($token[1], "\n");
                $needsStep = true;
            }

            // Close arrow-function wrappers before a terminator that ends the
            // expression, innermost first.
            if ($arrowStack !== [] && $this->arrowTerminator($token)) {
                while ($arrowStack !== [] && $this->arrowEndsAt(end($arrowStack), $parenDepth, $bracketDepth, $braceDepth)) {
                    $open = array_pop($arrowStack);
                    $output .= $open['byRef'] ? ')' : ') : null';
                }
            }

            // Insert a step event before a statement that begins a new
            // line.  A statement begins only after `;`, `{`, `}`, `: ` of a
            // label / case / alternative-syntax header, or the open tag,
            // outside parentheses and strings; a line break anywhere else
            // (inside an expression, after `static`, before `else`, in the
            // brace-less body of an `if`) is not a place where a call can
            // be inserted.
            if ($needsStep && $parenDepth === 0 && $bracketDepth === 0 && !$inFunctionParams && $inString === null
                && $this->isStatementStart($token, $tokens, $i, $ternaryDepth)
                && $this->startsStatement($prev, $prevBraceKind, $braceKinds, $colonStartsStatement)
                && !(is_array($token) && $token[0] === T_WHILE && $this->isDoWhileTail($tokens, $i))) {
                $output .= "__ct_step(__FILE__, $lastLine); ";
                $needsStep = false;
            }

            if (is_array($token)) {
                [$id, $text, $line] = $token;

                if ($id === T_MATCH) {
                    $pendingMatch[] = $parenDepth;
                }

                if (in_array($id, [T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_DECLARE], true)) {
                    $altParenStack[] = $parenDepth;
                }

                if ($id === T_CASE || $id === T_DEFAULT) {
                    $pendingCaseColon = true;
                }

                if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT], true)
                    || (defined('T_ENUM') && $id === T_ENUM)) {
                    if (!($id === T_CLASS && is_array($prev) && $prev[0] === T_DOUBLE_COLON)) {
                        $pendingClassLike = true;
                    }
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

                if ($id === T_FN) {
                    $next = $this->nextSignificant($tokens, $i);
                    $pendingArrow = [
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

                if ($id === T_DOUBLE_ARROW && $pendingArrow !== null && !$inFunctionParams) {
                    $output .= $text;
                    if ($pendingArrow['byRef']) {
                        $output .= ' __ct_arrow_return_ref(__ct_arrow_enter(__FUNCTION__, __FILE__, __LINE__), ';
                    } else {
                        $output .= ' __ct_arrow_enter(__FUNCTION__, __FILE__, __LINE__) ? __ct_return_value(';
                    }
                    $arrowStack[] = [
                        'paren' => $parenDepth,
                        'bracket' => $bracketDepth,
                        'brace' => $braceDepth,
                        'byRef' => $pendingArrow['byRef'],
                    ];
                    $pendingArrow = null;
                    $colonStartsStatement = false;
                    continue;
                }

                if ($id === T_ATTRIBUTE) {
                    $output .= $text;
                    $colonStartsStatement = false;
                    continue;
                }

                $output .= $text;
                if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $colonStartsStatement = false;
                }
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
                    if ($inFunctionParams && $pendingArrow !== null
                        && $parenDepth === $pendingArrow['parenDepth']) {
                        $inFunctionParams = false;
                    }
                    if ($altParenStack !== [] && $parenDepth === end($altParenStack)) {
                        array_pop($altParenStack);
                        $pendingAltColon = true;
                    }
                    $output .= $token;
                } elseif ($token === '[') {
                    $bracketDepth++;
                    $output .= $token;
                } elseif ($token === ']') {
                    if ($bracketDepth > 0) $bracketDepth--;
                    $output .= $token;
                } elseif ($token === ';') {
                    if ($this->endsReturn($returnStack, $braceDepth, $parenDepth)) {
                        $open = array_pop($returnStack);
                        $output .= $open['close'] === 'call' ? ');' : '; }';
                        $colonStartsStatement = false;
                        $pendingAltColon = false;
                        continue;
                    }
                    // `function f();` in an interface or an abstract class
                    // has no body.
                    if ($pendingFunction !== null && !$inFunctionParams) {
                        $pendingFunction = null;
                    }
                    $pendingArrow = null;
                    $pendingAltColon = false;
                    $colonStartsStatement = false;
                    $output .= $token;
                } elseif ($token === '{') {
                    $braceDepth++;
                    $kind = 'code';
                    if ($pendingClassLike) {
                        $pendingClassLike = false;
                        $kind = 'class';
                    } elseif ($pendingMatch !== [] && end($pendingMatch) === $parenDepth && $prev === ')') {
                        array_pop($pendingMatch);
                        $kind = 'match';
                    }
                    $braceKinds[] = $prevBraceKind = $kind;
                    $output .= $token;
                    $colonStartsStatement = false;
                    $pendingAltColon = false;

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
                    $colonStartsStatement = false;
                } elseif ($token === ':') {
                    $isLabel = $this->isLabelColon($prev, $tokens, $i, $ternaryDepth, $braceKinds);
                    if ($ternaryDepth > 0 && !$pendingCaseColon && !$pendingAltColon && !$isLabel) {
                        $ternaryDepth--;
                        $colonStartsStatement = false;
                    } else {
                        $colonStartsStatement = $pendingCaseColon || $pendingAltColon || $isLabel
                            || (is_array($prev) && $prev[0] === T_ELSE);
                    }
                    $pendingCaseColon = false;
                    $pendingAltColon = false;
                    $output .= $token;
                } elseif ($token === '?') {
                    if (!$this->isNullableQuestion($prev)) {
                        $ternaryDepth++;
                    }
                    $pendingAltColon = false;
                    $colonStartsStatement = false;
                    $output .= $token;
                } else {
                    $output .= $token;
                    if ($token !== '?') {
                        $colonStartsStatement = false;
                    }
                    $pendingAltColon = false;
                }
            }
        }

        while ($arrowStack !== []) {
            $open = array_pop($arrowStack);
            $output .= $open['byRef'] ? ')' : ') : null';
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
     * `catch`, `finally`, `case` and `default` continue a statement already
     * open; `namespace`, `use` and `declare` must stay first; labels and
     * attributes are not statements.  Alternative-syntax closers (`endif`,
     * ...) are not statements either.
     */
    private function isStatementStart($token, array $tokens, int $i, int $ternaryDepth): bool {
        if (is_array($token)) {
            $id = $token[0];
            if (in_array($id, [
                T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG,
                T_INLINE_HTML, T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY, T_CASE,
                T_DEFAULT, T_NAMESPACE, T_USE, T_DECLARE, T_ENDIF, T_ENDWHILE,
                T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE, T_ATTRIBUTE,
                T_DOUBLE_ARROW,
            ], true)) {
                return false;
            }
            if ($this->isLabel($tokens, $i, $ternaryDepth)) {
                return false;
            }
            return true;
        }
        return in_array($token, ['(', '[', '+', '-', '!', '@', '~', '\\', '"', '`'], true);
    }

    /** Whether the token at `$i` is a goto label (`name:`). */
    private function isLabel(array $tokens, int $i, int $ternaryDepth): bool {
        if ($ternaryDepth > 0) return false;
        $token = $tokens[$i];
        if (!is_array($token)) return false;
        $nameTokens = [T_STRING];
        if (defined('T_NAME_QUALIFIED')) $nameTokens[] = T_NAME_QUALIFIED;
        if (defined('T_NAME_FULLY_QUALIFIED')) $nameTokens[] = T_NAME_FULLY_QUALIFIED;
        if (defined('T_NAME_RELATIVE')) $nameTokens[] = T_NAME_RELATIVE;
        if (!in_array($token[0], $nameTokens, true)) {
            return false;
        }
        $next = $this->nextSignificant($tokens, $i);
        return $next !== null && $tokens[$next] === ':';
    }

    /** Whether `:` at `$i` closes a goto label. */
    private function isLabelColon($prev, array $tokens, int $i, int $ternaryDepth, array $braceKinds): bool {
        if ($ternaryDepth > 0) return false;
        if ($braceKinds !== [] && end($braceKinds) !== 'code') return false;
        if (!is_array($prev) || $prev[0] !== T_STRING) return false;
        return true;
    }

    /**
     * Whether a statement can begin right after the token `$prev`;
     * `$braceKind` is the kind of `$prev` when it is a brace.
     */
    private function startsStatement($prev, ?string $braceKind, array $braceKinds, bool $colonStartsStatement): bool {
        $innermost = $braceKinds === [] ? 'code' : end($braceKinds);
        if ($prev === null) return $innermost === 'code';
        if (is_array($prev)) return $prev[0] === T_OPEN_TAG && $innermost === 'code';
        if ($prev === '}') return $innermost === 'code';
        if ($innermost !== 'code') return false;
        if ($prev === '{') return $braceKind === 'code';
        if ($prev === ':') return $colonStartsStatement;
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

    /** Whether `$token` can end an arrow-function expression. */
    private function arrowTerminator($token): bool {
        if (is_array($token)) return $token[0] === T_CLOSE_TAG;
        return in_array($token, [',', ')', ']', '}', ';'], true);
    }

    /** Whether the open arrow `$arrow` ends at the current delimiter depths. */
    private function arrowEndsAt(array $arrow, int $parenDepth, int $bracketDepth, int $braceDepth): bool {
        return $arrow['paren'] === $parenDepth
            && $arrow['bracket'] === $bracketDepth
            && $arrow['brace'] === $braceDepth;
    }

    /** Whether `?` is a nullable-type marker rather than a ternary operator. */
    private function isNullableQuestion($prev): bool {
        if ($prev === '(' || $prev === ',' || $prev === ':' || $prev === '|' || $prev === '&'
            || $prev === '=' || $this->isAmpersand($prev)) {
            return true;
        }
        if (!is_array($prev)) return false;
        return in_array($prev[0], [
            T_FUNCTION, T_FN, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC,
            T_VAR, T_READONLY, T_CONST,
        ], true);
    }

    public function instrumentDirectory(string $inputDir, string $outputDir): int {
        $this->failureCount = 0;
        if (!is_dir($outputDir) && !@mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
            fwrite(STDERR, "Cannot write $outputDir\n");
            $this->failureCount++;
            return 0;
        }

        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($inputDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            $relPath = substr($file->getPathname(), strlen($inputDir));
            $destPath = $outputDir . $relPath;
            $destDir = dirname($destPath);
            if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                fwrite(STDERR, "Cannot write $destPath\n");
                $this->failureCount++;
                continue;
            }

            if ($file->getExtension() !== 'php') {
                if (!@copy($file->getPathname(), $destPath)) {
                    fwrite(STDERR, "Cannot write $destPath\n");
                    $this->failureCount++;
                }
                continue;
            }

            try {
                $instrumented = $this->instrumentFile($file->getPathname());
            } catch (RuntimeException $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                $this->failureCount++;
                continue;
            }
            if (@file_put_contents($destPath, $instrumented) === false) {
                fwrite(STDERR, "Cannot write $destPath\n");
                $this->failureCount++;
                continue;
            }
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
        if ($instrumenter->failureCount > 0) {
            fwrite(STDERR, "Failed to instrument {$instrumenter->failureCount} path(s)\n");
            exit(1);
        }
        echo "Instrumented $count PHP files → $outputDir\n";
    } else {
        try {
            echo $instrumenter->instrumentFile($argv[1]);
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(1);
        }
    }
}
