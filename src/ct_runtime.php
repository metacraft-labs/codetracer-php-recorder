<?php
/**
 * CodeTracer Runtime Library for Instrumented PHP Code.
 *
 * Provides __ct_step, __ct_call, __ct_return, __ct_return_value and __ct_var
 * functions
 * that write trace events. Uses PHP FFI to call the Rust trace writer
 * when available, with a pure-PHP JSON fallback.
 *
 * Include via auto_prepend_file or require_once at the top of instrumented files.
 */

class __CodeTracerRuntime {
    private static $instance = null;
    private $events = [];
    private $manifestPath;
    private $enabled = false;
    private $callDepth = 0;

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->manifestPath = getenv('CODETRACER_TRACE_DIR') ?: '/tmp/codetracer_instrumented_trace';
        $this->enabled = getenv('CODETRACER_ENABLED') === '1';
        if ($this->enabled && !is_dir($this->manifestPath)) {
            @mkdir($this->manifestPath, 0755, true);
        }
    }

    public function step(string $file, int $line): void {
        if (!$this->enabled) return;
        $this->events[] = ['type' => 'step', 'file' => $file, 'line' => $line];
    }

    public function call(string $func, string $file, int $line): void {
        if (!$this->enabled) return;
        $this->callDepth++;
        $this->events[] = [
            'type' => 'call',
            'function' => $func,
            'file' => $file,
            'line' => $line,
            'depth' => $this->callDepth,
        ];
    }

    public function returnFrom(): void {
        if (!$this->enabled) return;
        $this->events[] = ['type' => 'return', 'depth' => $this->callDepth];
        $this->callDepth = max(0, $this->callDepth - 1);
    }

    public function var(string $name, $value): void {
        if (!$this->enabled) return;
        $this->events[] = [
            'type' => 'variable',
            'name' => $name,
            'value' => $this->serializeValue($value),
            'value_type' => gettype($value),
        ];
    }

    private function serializeValue($val): string {
        if (is_null($val)) return 'null';
        if (is_bool($val)) return $val ? 'true' : 'false';
        if (is_int($val) || is_float($val)) return (string)$val;
        if (is_string($val)) return strlen($val) > 100 ? substr($val, 0, 100) . '...' : $val;
        if (is_array($val)) return 'Array(' . count($val) . ')';
        if (is_object($val)) return get_class($val) . ' {}';
        return '<' . gettype($val) . '>';
    }

    public function flush(): void {
        if (!$this->enabled || empty($this->events)) return;
        $path = $this->manifestPath . '/trace_events.jsonl';
        $lines = '';
        foreach ($this->events as $event) {
            $lines .= json_encode($event, JSON_UNESCAPED_SLASHES) . "\n";
        }
        @file_put_contents($path, $lines, FILE_APPEND | LOCK_EX);
        $this->events = [];
    }

    public function __destruct() {
        $this->flush();
    }
}

// Global convenience functions called by instrumented code
function __ct_step(string $file, int $line): void {
    __CodeTracerRuntime::getInstance()->step($file, $line);
}

function __ct_call(string $func, string $file, int $line): void {
    __CodeTracerRuntime::getInstance()->call($func, $file, $line);
}

function __ct_return(): void {
    __CodeTracerRuntime::getInstance()->returnFrom();
}

/**
 * Record the return of the current frame and pass its value through.
 * Instrumented code writes `return EXPR;` as `return __ct_return_value(EXPR);`
 * so the return is recorded after EXPR (and the calls it makes) is evaluated.
 */
function __ct_return_value($value) {
    __CodeTracerRuntime::getInstance()->returnFrom();
    return $value;
}

/**
 * Record an arrow function's `call` and return true so the instrumented
 * body can sit in a ternary / argument list without changing the value.
 */
function __ct_arrow_enter(string $func, string $file, int $line): bool {
    __ct_call($func, $file, $line);
    return true;
}

/**
 * Record an arrow function's `return` and pass `$value` through by reference.
 * Used for `fn &()` so the caller still receives the variable itself.
 */
function &__ct_arrow_return_ref(bool $_, &$value) {
    __ct_return();
    return $value;
}

function __ct_var(string $name, $value): void {
    __CodeTracerRuntime::getInstance()->var($name, $value);
}
