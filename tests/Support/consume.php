<?php

declare(strict_types=1);

use Solo\Tokens\RedisTokenStore;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $host, $port, $prefix, $secret, $startAt] = $arguments;

$redis = new Redis();
$redis->connect($host, (int) $port);
if (microtime(true) < (float) $startAt) {
    time_sleep_until((float) $startAt);
}

echo (new RedisTokenStore($redis, $prefix))->consume($secret) === null ? '0' : '1';
