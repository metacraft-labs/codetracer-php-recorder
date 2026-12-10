<?php
/**
 * Router for the `src/web_bootstrap.php` request-span test.
 *
 * Served by `php -S` with `-d auto_prepend_file=src/web_bootstrap.php`, one
 * route per behaviour the test pins: a plain response, a 400, a handler that
 * sleeps, one that raises a suppressed warning, and one that dies of a fatal
 * error.  Every request first annotates its own span with `app.note`, and a
 * plain response reports whether the extension accepted that annotation.
 */

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$accepted = codetracer_span_annotate('app.note', $path);

if ($path === '/bad-request') {
    http_response_code(400);
    echo 'bad request';
} elseif ($path === '/slow') {
    usleep(20_000);
    echo 'slow';
} elseif ($path === '/warning') {
    $none = [];
    $missing = @$none['missing'];
    echo 'warned';
} elseif ($path === '/fatal') {
    ct_bootstrap_no_such_function(); // CT-FATAL-LINE
} else {
    echo $accepted ? 'annotation accepted' : 'annotation refused';
}
