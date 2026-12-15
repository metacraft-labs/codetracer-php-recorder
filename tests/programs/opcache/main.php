<?php
/**
 * A program whose one function OPcache can serve from outside a recording
 * request: test_e2e.php names `preloaded.php` as `opcache.preload`, and
 * compiles both files into an `opcache.file_cache` from a run without the
 * recorder.  The library is required only when preloading has not already
 * defined the function, so the same program runs under every configuration.
 */

$preloaded = function_exists('preloaded_sum');
if (!$preloaded) {
    require __DIR__ . '/preloaded.php';
}
$result = preloaded_sum(10, 32);
echo ($preloaded ? 'preloaded' : 'required') . ": preloaded_sum = $result\n";
