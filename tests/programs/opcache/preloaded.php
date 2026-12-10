<?php
/**
 * The function test_e2e.php has OPcache preload (`opcache.preload`) or load
 * from a file cache another process filled (`opcache.file_cache`).
 */

function preloaded_sum(int $a, int $b): int
{
    $sum = $a + $b;
    $doubled = $sum * 2;
    return $doubled;
}
