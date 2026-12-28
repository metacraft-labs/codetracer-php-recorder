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
     *    returns a variable by reference).  A by-reference arrow whose body
     *    is not a variable is left as written, so PHP's notice is unchanged.
     *
     * Nesting is tracked with one stack of contexts (block, class body,
     * trait adaptation, match, array, argument list, interpolated string,
     * switch, arrow body).  Each context keeps its own pending keywords,
     * ternary depth and case-label state, so a `default` in a match cannot
     * change how a later `:` is read, and a closure inside an array still
     * records steps in its body.
     *
     * A step is inserted only where a statement certainly begins.  A missing
     * step is preferred to a broken program.
     *
     * Every insertion goes into an existing line and no line break is added or
     * removed, so the instrumented code keeps the source's line numbers:
     * `__LINE__`, the lines PHP reports and the line in a closure's name
     * (PHP 8.4+) match the source.
     *
     * Not covered: a frame left by an exception records no `return`, and a
     * `return` inside `finally` that overrides one already executed in the
     * `try` records a second one.
     */
    public function instrumentSource(string $source, string $filename = '<inline>'): string {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $output = '';
        $lastLine = 0;
        $needsStep = false;
        $prev = null;
        $prevClosedKind = null;

        $stack = [$this->newContext('block')];
        // Open `return` statements awaiting their terminating `;`, innermost
        // last: ['depth' => stack depth, 'close' => 'call'|'block'].
        $returnStack = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($i > 0 && !(is_array($tokens[$i - 1])
                && in_array($tokens[$i - 1][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                $prev = $tokens[$i - 1];
            }

            $top = count($stack) - 1;
            $kind = $stack[$top]['kind'];

            // String / heredoc delimiters open and close an interpolated-
            // string context.  The closer is still inside the string, so a
            // step must not be inserted in front of it.
            $openedOrClosedString = false;
            if (is_array($token) && $token[0] === T_START_HEREDOC) {
                $stack[] = $this->newContext('interp');
                $openedOrClosedString = true;
            } elseif (is_array($token) && $token[0] === T_END_HEREDOC) {
                if ($kind === 'interp') array_pop($stack);
                $openedOrClosedString = true;
            } elseif ($token === '"' || $token === '`') {
                if ($kind === 'interp' && ($stack[$top]['delim'] ?? null) === $token) {
                    array_pop($stack);
                    $openedOrClosedString = true;
                } elseif ($kind !== 'interp') {
                    $ctx = $this->newContext('interp');
                    $ctx['delim'] = $token;
                    $stack[] = $ctx;
                    $openedOrClosedString = true;
                }
            }

            $top = count($stack) - 1;
            $kind = $stack[$top]['kind'];

            if (is_array($token) && $token[2] > 0 && $token[2] !== $lastLine) {
                $lastLine = $token[2];
                $needsStep = true;
            }
            if (is_array($token) && $token[0] === T_WHITESPACE && str_contains($token[1], "\n")) {
                $lastLine = $token[2] + substr_count($token[1], "\n");
                $needsStep = true;
            }

            // Close arrow wrappers before a terminator that ends the
            // expression, innermost first.  Closing delimiters are handled
            // after they pop the construct they belong to.
            if ($kind === 'arrow' && $this->arrowEndsBefore($token, $stack[$top])) {
                $output .= $this->closeArrow($stack);
                $top = count($stack) - 1;
                $kind = $stack[$top]['kind'];
                while ($kind === 'arrow' && $this->arrowEndsBefore($token, $stack[$top])) {
                    $output .= $this->closeArrow($stack);
                    $top = count($stack) - 1;
                    $kind = $stack[$top]['kind'];
                }
            }

            if ($needsStep && !$openedOrClosedString
                && $this->contextAllowsStep($stack[$top])
                && $this->isStatementStart($token, $tokens, $i, $stack[$top]['ternary'])
                && $this->startsStatement($prev, $prevClosedKind, $stack[$top])
                && !(is_array($token) && $token[0] === T_WHILE && $this->isDoWhileTail($tokens, $i))) {
                $output .= "__ct_step(__FILE__, $lastLine); ";
                $needsStep = false;
            }

            if (is_array($token)) {
                [$id, $text, $line] = $token;
                $top = count($stack) - 1;

                if ($id === T_MATCH) {
                    $stack[$top]['pendingMatch'] = true;
                }
                if (in_array($id, [T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_DECLARE], true)) {
                    $stack[$top]['pendingAlt'] = true;
                    if ($id === T_SWITCH) $stack[$top]['pendingSwitch'] = true;
                }
                if ($id === T_CASE || ($id === T_DEFAULT && $stack[$top]['kind'] === 'switch')) {
                    $stack[$top]['inCaseLabel'] = true;
                }
                if ($id === T_DEFAULT && $stack[$top]['kind'] !== 'match' && $stack[$top]['kind'] !== 'switch') {
                    // `default:` of an alternative switch lives in a block.
                    $stack[$top]['inCaseLabel'] = true;
                }
                if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT], true)
                    || (defined('T_ENUM') && $id === T_ENUM)) {
                    if (!($id === T_CLASS && is_array($prev) && $prev[0] === T_DOUBLE_COLON)) {
                        $stack[$top]['pendingClass'] = true;
                    }
                }
                if ($id === T_USE && in_array($stack[$top]['kind'], ['class', 'block'], true)) {
                    $next = $this->nextSignificant($tokens, $i);
                    // `function () use ($x)` is a closure capture list, not a
                    // trait adaptation.
                    if ($next === null || $tokens[$next] !== '(') {
                        $stack[$top]['pendingTraitUse'] = true;
                    }
                }

                // `use function Foo\bar;` imports a name; it opens no body.
                if ($id === T_FUNCTION && !(is_array($prev) && $prev[0] === T_USE)) {
                    $next = $this->nextSignificant($tokens, $i);
                    $stack[$top]['pendingFunction'] = [
                        'byRef' => $next !== null && $this->isAmpersand($tokens[$next]),
                    ];
                    $stack[$top]['inParams'] = true;
                    $output .= $text;
                    $prevClosedKind = null;
                    continue;
                }

                if ($id === T_FN) {
                    $next = $this->nextSignificant($tokens, $i);
                    $stack[$top]['pendingArrow'] = [
                        'byRef' => $next !== null && $this->isAmpersand($tokens[$next]),
                    ];
                    $stack[$top]['inParams'] = true;
                    $output .= $text;
                    $prevClosedKind = null;
                    continue;
                }

                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $stack[] = $this->newContext('interp_expr');
                    $output .= $text;
                    $prevClosedKind = null;
                    continue;
                }

                if ($id === T_RETURN && $this->insideFunctionBody($stack)) {
                    $frame = $this->innermostFunction($stack);
                    $next = $this->nextSignificant($tokens, $i);
                    $bare = $next === null || $tokens[$next] === ';'
                        || (is_array($tokens[$next]) && $tokens[$next][0] === T_CLOSE_TAG);
                    if ($bare || $frame['byRef']) {
                        $output .= '{ __ct_return(); return';
                        $returnStack[] = ['depth' => count($stack), 'close' => 'block'];
                    } else {
                        $output .= 'return __ct_return_value(';
                        $returnStack[] = ['depth' => count($stack), 'close' => 'call'];
                    }
                    $prevClosedKind = null;
                    continue;
                }

                if ($id === T_CLOSE_TAG && $this->endsReturn($returnStack, count($stack))) {
                    $open = array_pop($returnStack);
                    $output .= $open['close'] === 'call' ? ');' : '; }';
                }

                if ($id === T_DOUBLE_ARROW) {
                    $arrowCtx = $this->pendingArrowContext($stack);
                    if ($arrowCtx === null && $stack[count($stack) - 1]['kind'] === 'arrow') {
                        $output .= $this->closeArrow($stack);
                    }
                    $output .= $text;
                    $arrowCtx = $this->pendingArrowContext($stack);
                    if ($arrowCtx !== null) {
                        $pending = $stack[$arrowCtx]['pendingArrow'];
                        $stack[$arrowCtx]['pendingArrow'] = null;
                        $byRef = $pending['byRef'];
                        $wrapRef = $byRef && $this->arrowBodyIsReference($tokens, $i);
                        if ($byRef && !$wrapRef) {
                            // Leave the body as written so a non-variable
                            // by-reference return still notices.
                        } elseif ($wrapRef) {
                            $output .= ' __ct_arrow_return_ref(__ct_arrow_enter(__FUNCTION__, __FILE__, __LINE__), ';
                            $arrow = $this->newContext('arrow');
                            $arrow['byRef'] = true;
                            $arrow['wrap'] = true;
                            $stack[] = $arrow;
                        } else {
                            $output .= ' __ct_arrow_enter(__FUNCTION__, __FILE__, __LINE__) ? __ct_return_value(';
                            $arrow = $this->newContext('arrow');
                            $arrow['byRef'] = false;
                            $arrow['wrap'] = true;
                            $stack[] = $arrow;
                        }
                    }
                    $stack[count($stack) - 1]['colonStartsStatement'] = false;
                    $prevClosedKind = null;
                    continue;
                }

                if ($id === T_ATTRIBUTE) {
                    $stack[$top]['attrDepth']++;
                    $output .= $text;
                    $stack[$top]['colonStartsStatement'] = false;
                    $prevClosedKind = null;
                    continue;
                }

                $output .= $text;
                if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $stack[count($stack) - 1]['colonStartsStatement'] = false;
                    $prevClosedKind = null;
                }
            } else {
                $top = count($stack) - 1;
                if ($token === '(') {
                    $args = $this->newContext('args');
                    if ($stack[$top]['inParams']) {
                        $args['inParams'] = true;
                        $args['pendingFunction'] = $stack[$top]['pendingFunction'];
                        $args['pendingArrow'] = $stack[$top]['pendingArrow'];
                        $stack[$top]['pendingFunction'] = $stack[$top]['pendingFunction'];
                    }
                    $stack[] = $args;
                    $output .= $token;
                } elseif ($token === ')') {
                    if ($stack[$top]['kind'] === 'arrow') {
                        $output .= $this->closeArrow($stack);
                        $top = count($stack) - 1;
                    }
                    if ($stack[$top]['kind'] === 'args') {
                        $closed = array_pop($stack);
                        $top = count($stack) - 1;
                        if ($closed['inParams']) {
                            $stack[$top]['inParams'] = false;
                            if ($closed['pendingFunction'] !== null) {
                                $stack[$top]['pendingFunction'] = $closed['pendingFunction'];
                            }
                            if ($closed['pendingArrow'] !== null) {
                                $stack[$top]['pendingArrow'] = $closed['pendingArrow'];
                            }
                        }
                        if ($stack[$top]['pendingAlt']) {
                            $stack[$top]['pendingAltColon'] = true;
                            $stack[$top]['pendingAlt'] = false;
                        }
                    }
                    $output .= $token;
                } elseif ($token === '[') {
                    if ($stack[$top]['attrDepth'] > 0) {
                        $stack[$top]['attrDepth']++;
                    } else {
                        $stack[] = $this->newContext('array');
                    }
                    $output .= $token;
                } elseif ($token === ']') {
                    if ($stack[$top]['kind'] === 'arrow') {
                        $output .= $this->closeArrow($stack);
                        $top = count($stack) - 1;
                    }
                    if ($stack[$top]['attrDepth'] > 0) {
                        $stack[$top]['attrDepth']--;
                    } elseif ($stack[$top]['kind'] === 'array') {
                        array_pop($stack);
                    }
                    $output .= $token;
                } elseif ($token === ';') {
                    if ($stack[$top]['kind'] === 'arrow') {
                        $output .= $this->closeArrow($stack);
                    }
                    if ($this->endsReturn($returnStack, count($stack))) {
                        $open = array_pop($returnStack);
                        $output .= $open['close'] === 'call' ? ');' : '; }';
                        $this->clearStatementFlags($stack);
                        $prevClosedKind = null;
                        continue;
                    }
                    $top = count($stack) - 1;
                    if ($stack[$top]['pendingFunction'] !== null && !$stack[$top]['inParams']) {
                        $stack[$top]['pendingFunction'] = null;
                    }
                    $stack[$top]['pendingArrow'] = null;
                    $stack[$top]['pendingTraitUse'] = false;
                    $this->clearStatementFlags($stack);
                    $output .= $token;
                } elseif ($token === '{') {
                    $top = count($stack) - 1;
                    $newKind = 'block';
                    if ($stack[$top]['pendingFunction'] !== null && !$stack[$top]['inParams']) {
                        $newKind = 'block';
                    } elseif ($stack[$top]['pendingClass']) {
                        $stack[$top]['pendingClass'] = false;
                        $newKind = 'class';
                    } elseif ($stack[$top]['pendingMatch']) {
                        $stack[$top]['pendingMatch'] = false;
                        $newKind = 'match';
                    } elseif ($stack[$top]['pendingTraitUse']) {
                        $stack[$top]['pendingTraitUse'] = false;
                        $newKind = 'trait_adapt';
                    } elseif ($stack[$top]['pendingSwitch']) {
                        $stack[$top]['pendingSwitch'] = false;
                        $newKind = 'switch';
                    }
                    $body = $this->newContext($newKind);
                    $output .= $token;
                    if ($stack[$top]['pendingFunction'] !== null && !$stack[$top]['inParams']) {
                        $output .= ' __ct_call(__FUNCTION__, __FILE__, __LINE__);';
                        $body['isFunctionBody'] = true;
                        $body['byRef'] = $stack[$top]['pendingFunction']['byRef'];
                        $stack[$top]['pendingFunction'] = null;
                    }
                    $stack[] = $body;
                    $this->clearStatementFlags($stack, $top);
                } elseif ($token === '}') {
                    if ($stack[$top]['kind'] === 'arrow') {
                        $output .= $this->closeArrow($stack);
                        $top = count($stack) - 1;
                    }
                    if ($stack[$top]['kind'] === 'interp_expr') {
                        array_pop($stack);
                        $prevClosedKind = 'interp_expr';
                    } elseif (count($stack) > 1) {
                        $closed = array_pop($stack);
                        if (!empty($closed['isFunctionBody'])) {
                            $output .= ' __ct_return(); ';
                        }
                        $prevClosedKind = $closed['kind'];
                    } else {
                        $prevClosedKind = 'block';
                    }
                    $output .= $token;
                    $this->clearStatementFlags($stack);
                } elseif ($token === ':') {
                    $isLabel = $this->isLabelColon($prev, $stack[$top]);
                    if ($stack[$top]['ternary'] > 0) {
                        $stack[$top]['ternary']--;
                        $stack[$top]['colonStartsStatement'] = false;
                    } else {
                        if ($stack[$top]['inCaseLabel']) {
                            $stack[$top]['inCaseLabel'] = false;
                            $stack[$top]['colonStartsStatement'] = true;
                        } else {
                            $stack[$top]['colonStartsStatement'] = $stack[$top]['pendingAltColon']
                                || $isLabel
                                || (is_array($prev) && $prev[0] === T_ELSE);
                        }
                    }
                    $stack[$top]['pendingAltColon'] = false;
                    $output .= $token;
                } elseif ($token === '?') {
                    if (!$this->isNullableQuestion($prev)) {
                        $stack[$top]['ternary']++;
                    }
                    $stack[$top]['pendingAltColon'] = false;
                    $stack[$top]['colonStartsStatement'] = false;
                    $output .= $token;
                } elseif ($token === ',') {
                    if ($stack[$top]['kind'] === 'arrow') {
                        $output .= $this->closeArrow($stack);
                    }
                    $output .= $token;
                    $this->clearStatementFlags($stack);
                } else {
                    $output .= $token;
                    if ($token !== '?') {
                        $stack[$top]['colonStartsStatement'] = false;
                    }
                    $stack[$top]['pendingAltColon'] = false;
                    $prevClosedKind = null;
                }
            }
        }

        while (count($stack) > 0 && $stack[count($stack) - 1]['kind'] === 'arrow') {
            $output .= $this->closeArrow($stack);
        }

        return $output;
    }

    /** Fresh context of `$kind` with its own nested-construct state. */
    private function newContext(string $kind): array {
        return [
            'kind' => $kind,
            'pendingFunction' => null,
            'pendingArrow' => null,
            'pendingMatch' => false,
            'pendingClass' => false,
            'pendingTraitUse' => false,
            'pendingSwitch' => false,
            'pendingAlt' => false,
            'pendingAltColon' => false,
            'inCaseLabel' => false,
            'ternary' => 0,
            'inParams' => false,
            'attrDepth' => 0,
            'isFunctionBody' => false,
            'byRef' => false,
            'wrap' => false,
            'delim' => null,
            'colonStartsStatement' => false,
        ];
    }

    private function contextAllowsStep(array $ctx): bool {
        if (!in_array($ctx['kind'], ['block', 'switch'], true)) return false;
        if ($ctx['inCaseLabel'] || $ctx['inParams'] || $ctx['attrDepth'] > 0) return false;
        return true;
    }

    private function clearStatementFlags(array &$stack, ?int $index = null): void {
        $i = $index ?? (count($stack) - 1);
        if ($i < 0) return;
        $stack[$i]['colonStartsStatement'] = false;
        $stack[$i]['pendingAltColon'] = false;
    }

    private function insideFunctionBody(array $stack): bool {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if (!empty($stack[$i]['isFunctionBody'])) return true;
        }
        return false;
    }

    private function innermostFunction(array $stack): array {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if (!empty($stack[$i]['isFunctionBody'])) return $stack[$i];
        }
        return ['byRef' => false];
    }

    /** Index of the context that is waiting for an arrow `=>`, or null. */
    private function pendingArrowContext(array $stack): ?int {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i]['pendingArrow'] !== null && !$stack[$i]['inParams']) {
                return $i;
            }
        }
        return null;
    }

    private function closeArrow(array &$stack): string {
        $open = array_pop($stack);
        if (empty($open['wrap'])) return '';
        return !empty($open['byRef']) ? ')' : ') : null';
    }

    /** Whether `$token` ends an arrow body in `$ctx` before the token is consumed. */
    private function arrowEndsBefore($token, array $ctx): bool {
        if ($ctx['kind'] !== 'arrow') return false;
        if (is_array($token)) {
            return $token[0] === T_CLOSE_TAG;
        }
        if ($token === ':') return $ctx['ternary'] === 0;
        return in_array($token, [',', ';'], true);
    }

    /**
     * Whether the arrow body that starts after `=>` at `$arrowIndex` is a
     * variable expression that can be passed by reference.
     */
    private function arrowBodyIsReference(array $tokens, int $arrowIndex): bool {
        $j = $this->nextSignificant($tokens, $arrowIndex);
        if ($j === null || !is_array($tokens[$j]) || $tokens[$j][0] !== T_VARIABLE) {
            return false;
        }
        $depthParen = 0;
        $depthBracket = 0;
        $expectName = false;
        for ($k = $j + 1; $k < count($tokens); $k++) {
            $t = $tokens[$k];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($expectName) {
                if (is_array($t) && in_array($t[0], [T_STRING, T_VARIABLE], true)) {
                    $expectName = false;
                    continue;
                }
                return false;
            }
            if ($t === '(') { $depthParen++; continue; }
            if ($t === ')') {
                if ($depthParen === 0 && $depthBracket === 0) return true;
                $depthParen--;
                continue;
            }
            if ($t === '[') { $depthBracket++; continue; }
            if ($t === ']') {
                if ($depthBracket === 0 && $depthParen === 0) return true;
                $depthBracket--;
                continue;
            }
            if ($depthParen > 0 || $depthBracket > 0) continue;
            if ($t === ';' || $t === ',' || $t === ':' || $t === '}' || $t === '?') return true;
            if (is_array($t) && in_array($t[0], [T_CLOSE_TAG, T_DOUBLE_ARROW], true)) return true;
            if (is_array($t) && in_array($t[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $expectName = true;
                continue;
            }
            return false;
        }
        return true;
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

    /** Whether a statement end at this stack depth terminates the innermost open `return`. */
    private function endsReturn(array $returnStack, int $depth): bool {
        if ($returnStack === []) return false;
        $open = end($returnStack);
        return $open['depth'] === $depth;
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

    /** Whether `:` at the current token closes a goto label. */
    private function isLabelColon($prev, array $ctx): bool {
        if ($ctx['ternary'] > 0) return false;
        if (!in_array($ctx['kind'], ['block', 'switch'], true)) return false;
        if (!is_array($prev) || $prev[0] !== T_STRING) return false;
        return true;
    }

    /**
     * Whether a statement can begin right after the token `$prev`.
     * `$closedKind` is the context a preceding `}` closed, if any.
     */
    private function startsStatement($prev, ?string $closedKind, array $ctx): bool {
        if ($prev === null) return true;
        if (is_array($prev)) return $prev[0] === T_OPEN_TAG;
        if ($prev === '}') {
            return in_array($closedKind, ['block', 'switch', 'class', null], true);
        }
        if ($prev === '{') return in_array($ctx['kind'], ['block', 'switch'], true);
        if ($prev === ':') return !empty($ctx['colonStartsStatement']);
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
