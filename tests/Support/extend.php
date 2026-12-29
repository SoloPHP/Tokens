<?php

declare(strict_types=1);

use Solo\Tokens\RedisTokenStore;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $host, $port, $prefix, $secret, $startAt, $stopAt] = $arguments;

$redis = new Redis();
$redis->connect($host, (int) $port);
$store = new RedisTokenStore($redis, $prefix);
if (microtime(true) < (float) $startAt) {
    time_sleep_until((float) $startAt);
}

$extended = 0;
for ($ttl = 601; microtime(true) < (float) $stopAt; $ttl++) {
    if ($store->extend($secret, $ttl) !== null) {
        $extended++;
    }
}

echo $extended;
