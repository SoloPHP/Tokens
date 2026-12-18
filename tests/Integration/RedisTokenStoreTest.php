<?php

declare(strict_types=1);

namespace Solo\Tokens\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Solo\Tokens\Exception\TokenStoreException;
use Solo\Tokens\RedisTokenStore;
use Solo\Tokens\Secret;
use Solo\Tokens\Tests\TokenStoreContract;
use Solo\Tokens\TokenStore;

final class RedisTokenStoreTest extends TokenStoreContract
{
    private string $host;
    private int $port;
    private string $prefix;
    private \Redis $redis;

    protected function setUp(): void
    {
        $host = getenv('REDIS_TEST_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set REDIS_TEST_HOST and REDIS_TEST_PORT to run the Redis tests');
        }
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is not loaded');
        }

        $this->host = $host;
        $this->port = (int) (getenv('REDIS_TEST_PORT') ?: 6379);
        $this->prefix = 'solo-tokens-test:' . bin2hex(random_bytes(6)) . ':';
        $this->redis = new \Redis();
        $this->redis->connect($this->host, $this->port);
    }

    protected function tearDown(): void
    {
        if (!isset($this->redis)) {
            return;
        }

        $this->redis->setOption(\Redis::OPT_PREFIX, '');
        $this->redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_NONE);
        $keys = $this->redis->keys('*' . $this->prefix . '*');
        if (is_array($keys) && $keys !== []) {
            $this->redis->del($keys);
        }
        $this->redis->close();
    }

    protected function store(): TokenStore
    {
        return new RedisTokenStore($this->redis, $this->prefix);
    }

    protected function elapse(int $seconds): void
    {
        foreach ($this->keys('token:*') as $key) {
            $expires = (int) $this->redis->hGet($key, 'expires') - $seconds * 1000;
            if ($expires > $this->redisNow()) {
                $subject = $this->redis->hGet($key, 'subject');
                $this->assertIsString($subject);
                $hash = substr($key, strlen($this->prefix . 'token:'));
                $this->redis->zAdd($this->prefix . 'subject:' . sha1($subject), $expires, $hash);
                $this->redis->hSet($key, 'expires', (string) $expires);
                $this->redis->pExpireAt($key, $expires);
            } else {
                $this->redis->del($key);
            }
        }
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    public function testOnlyTheHashOfTheSecretIsStored(): void
    {
        $secret = $this->store()->issue('user-1', 600, ['email' => 'a@example.com']);
        $hash = Secret::hash($secret);

        $this->assertSame([$this->prefix . 'token:' . $hash], $this->keys('token:*'));
        foreach ($this->keys('*') as $key) {
            $this->assertStringNotContainsString($secret, $key);
            $stored = $this->redis->type($key) === \Redis::REDIS_HASH
                ? $this->redis->hGetAll($key)
                : $this->redis->zRange($key, 0, -1);
            $this->assertIsArray($stored);
            $this->assertNotContains($secret, $stored);
        }
    }

    public function testTheTokenKeyExpiresWithTheToken(): void
    {
        $secret = $this->store()->issue('user-1', 600);

        $left = $this->redis->pttl($this->prefix . 'token:' . Secret::hash($secret));

        $this->assertIsInt($left);
        $this->assertGreaterThan(599_000, $left);
        $this->assertLessThanOrEqual(600_000, $left);
    }

    public function testTheSubjectIndexLastsAsLongAsItsLongestToken(): void
    {
        $store = $this->store();
        $index = $this->prefix . 'subject:' . sha1('user-1');

        $store->issue('user-1', 100);
        $store->issue('user-1', 50);
        $this->assertGreaterThan(99_000, $this->redis->pttl($index));

        $store->issue('user-1', 200);
        $this->assertGreaterThan(199_000, $this->redis->pttl($index));
    }

    public function testRemovingTheLongestTokenShortensTheIndexLifetime(): void
    {
        $store = $this->store();
        $index = $this->prefix . 'subject:' . sha1('user-1');
        $first = $store->issue('user-1', 60);
        $second = $store->issue('user-1', 120);
        $third = $store->issue('user-1', 600);

        $store->revoke($third);
        $this->assertSame(
            $this->expireTime($this->prefix . 'token:' . Secret::hash($second)),
            $this->expireTime($index),
        );

        $store->consume($second);
        $this->assertSame(
            $this->expireTime($this->prefix . 'token:' . Secret::hash($first)),
            $this->expireTime($index),
        );
    }

    public function testAnInvalidIndexDoesNotLeaveATokenAfterFailedIssue(): void
    {
        $index = $this->prefix . 'subject:' . sha1('user-1');
        $this->redis->set($index, 'wrong type');

        try {
            $this->store()->issue('user-1', 600);
            $this->fail('A damaged index should prevent issue');
        } catch (TokenStoreException) {
        }

        $this->assertSame([], $this->keys('token:*'));
        $this->assertSame('wrong type', $this->redis->get($index));
    }

    public function testLosingAnIndexCannotLeaveAUsableTokenAfterRevokeAll(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $this->redis->del($this->prefix . 'subject:' . sha1('user-1'));
        $store->revokeAll('user-1');
        $fresh = $store->issue('user-1', 600);

        try {
            $store->find($secret);
            $this->fail('An unindexed token should be reported');
        } catch (TokenStoreException) {
        }
        $this->assertSame(1, $this->redis->exists($this->prefix . 'token:' . Secret::hash($secret)));

        try {
            $store->consume($secret);
            $this->fail('An unindexed token should be reported');
        } catch (TokenStoreException) {
        }
        $this->assertNull($store->find($secret));
        $this->assertNotNull($store->find($fresh));
    }

    public function testChangingTheSubjectCannotTransferAToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $this->redis->hSet($this->prefix . 'token:' . Secret::hash($secret), 'subject', 'user-2');

        $this->expectException(TokenStoreException::class);
        $store->find($secret);
    }

    public function testTheStoredExpiryMustMatchTheIndexScore(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $this->redis->hIncrBy($this->prefix . 'token:' . Secret::hash($secret), 'expires', 1);

        $this->expectException(TokenStoreException::class);
        $store->find($secret);
    }

    public function testAForeignIndexEntryCannotRevokeAnotherSubjectsToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $other = $store->issue('user-2', 600);
        $index = $this->prefix . 'subject:' . sha1('user-1');
        $this->redis->zAdd($index, $this->redisNow() + 600_000, Secret::hash($other));

        $store->revokeAll('user-1');

        $this->assertNull($store->find($secret));
        $this->assertNotNull($store->find($other));
        $this->assertSame(0, $this->redis->exists($index));
    }

    public function testConsumingRemovesTheTokenFromItsSubjectIndex(): void
    {
        $store = $this->store();
        $consumed = $store->issue('user-1', 600);
        $kept = $store->issue('user-1', 600);

        $store->consume($consumed);

        $this->assertSame(
            [Secret::hash($kept)],
            $this->redis->zRange($this->prefix . 'subject:' . sha1('user-1'), 0, -1),
        );
    }

    public function testExpiredTokensLeaveTheSubjectIndexOnTheNextIssue(): void
    {
        $store = $this->store();
        $index = $this->prefix . 'subject:' . sha1('user-1');
        $kept = $store->issue('user-1', 60);
        $this->redis->zAdd($index, $this->redisNow() - 1, Secret::hash(Secret::generate()));

        $live = $store->issue('user-1', 600);

        $this->assertSame([Secret::hash($kept), Secret::hash($live)], $this->redis->zRange($index, 0, -1));
        $this->assertSame(
            $this->expireTime($this->prefix . 'token:' . Secret::hash($live)),
            $this->expireTime($index),
        );
    }

    public function testExpiresAtIsTheMomentRedisEndsTheToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        usleep(300_000);

        $token = $store->find($secret);

        $this->assertNotNull($token);
        $this->assertSame(
            $this->expireTime($this->prefix . 'token:' . Secret::hash($secret)),
            (int) $token->expiresAt->format('Uv'),
        );
        $this->assertSame(date_default_timezone_get(), $token->expiresAt->getTimezone()->getName());
    }

    public function testRevokingAllRemovesTheSubjectIndex(): void
    {
        $store = $this->store();
        $store->issue('user-1', 600);
        $store->issue('user-1', 600);

        $store->revokeAll('user-1');

        $this->assertSame([], $this->keys('*'));
    }

    public function testStoresWithDifferentPrefixesDoNotShareTokens(): void
    {
        $secret = $this->store()->issue('user-1', 600);
        $other = new RedisTokenStore($this->redis, $this->prefix . 'other:');

        $this->assertNull($other->find($secret));
        $other->revokeAll('user-1');
        $this->assertNotNull($this->store()->find($secret));
    }

    public function testTheClientKeyPrefixComesBeforeTheStorePrefix(): void
    {
        $this->redis->setOption(\Redis::OPT_PREFIX, 'client:');
        $store = $this->store();
        $secret = $store->issue('user-1', 600);

        $this->assertNotNull($store->find($secret));
        $this->redis->setOption(\Redis::OPT_PREFIX, '');
        $this->assertSame(1, $this->redis->exists('client:' . $this->prefix . 'token:' . Secret::hash($secret)));

        $this->redis->setOption(\Redis::OPT_PREFIX, 'client:');
        $store->revokeAll('user-1');
        $this->assertNull($store->find($secret));
    }

    /** @param array<string, string> $record */
    #[DataProvider('damagedRecords')]
    public function testADamagedRecordIsReported(array $record, bool $expiring): void
    {
        $secret = $this->insertDamagedRecord($record, $expiring);
        $key = $this->prefix . 'token:' . Secret::hash($secret);

        try {
            $this->store()->find($secret);
            $this->fail('find() should report the damaged record');
        } catch (TokenStoreException) {
        }
        $this->assertSame(1, $this->redis->exists($key), 'find() leaves it');

        try {
            $this->store()->consume($secret);
            $this->fail('consume() should report the damaged record');
        } catch (TokenStoreException) {
        }
        $this->assertSame(0, $this->redis->exists($key), 'consume() removes it');
    }

    /** @param array<string, string> $record */
    #[DataProvider('damagedRecords')]
    public function testRevokingADamagedRecordRemovesIt(array $record, bool $expiring): void
    {
        $secret = $this->insertDamagedRecord($record, $expiring);
        $key = $this->prefix . 'token:' . Secret::hash($secret);

        $this->store()->revoke($secret);

        $this->assertSame(0, $this->redis->exists($key));
    }

    /** @param array<string, string> $record */
    private function insertDamagedRecord(array $record, bool $expiring): string
    {
        $secret = Secret::generate();
        $hash = Secret::hash($secret);
        $key = $this->prefix . 'token:' . $hash;
        $this->redis->hMSet($key, $record);
        if ($expiring) {
            $this->redis->expire($key, 60);
        }
        // A missing index entry must not mask a broken field or invalid JSON.
        if (isset($record['subject'], $record['expires']) && is_numeric($record['expires'])) {
            $index = $this->prefix . 'subject:' . sha1($record['subject']);
            $this->redis->zAdd($index, (int) $record['expires'], $hash);
        }

        return $secret;
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function damagedRecords(): iterable
    {
        $later = (string) ((int) (microtime(true) * 1000) + 60_000);

        yield 'no data' => [['subject' => 'user-1', 'expires' => $later], true];
        yield 'no subject' => [['data' => '[]', 'expires' => $later], true];
        yield 'no end' => [['subject' => 'user-1', 'data' => '[]'], true];
        yield 'end not a number' => [['subject' => 'user-1', 'data' => '[]', 'expires' => 'soon'], true];
        yield 'key never expires' => [['subject' => 'user-1', 'data' => '[]', 'expires' => $later], false];
        yield 'data not JSON' => [['subject' => 'user-1', 'data' => 'not json', 'expires' => $later], true];
        yield 'only unknown fields' => [['unexpected' => 'x'], true];
    }

    public function testAClientThatSerializesValuesIsRefused(): void
    {
        $this->redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);

        $this->expectException(TokenStoreException::class);

        $this->store()->issue('user-1', 600);
    }

    public function testConsumingADamagedRecordRemovesItAndReportsIt(): void
    {
        $secret = $this->store()->issue('user-1', 60);
        $key = $this->prefix . 'token:' . Secret::hash($secret);
        $this->redis->hSet($key, 'data', 'not json');

        try {
            $this->store()->consume($secret);
            $this->fail('The damaged record should be reported');
        } catch (TokenStoreException) {
        }

        $this->assertSame(0, $this->redis->exists($key));
    }

    public function testAKeyOfAnotherTypeIsReportedByFindAndRemovedByConsumeAndRevoke(): void
    {
        $secret = Secret::generate();
        $key = $this->prefix . 'token:' . Secret::hash($secret);
        $this->redis->set($key, 'x', ['EX' => 60]);

        try {
            $this->store()->find($secret);
            $this->fail('find() should report the damaged record');
        } catch (TokenStoreException) {
        }
        $this->assertSame(1, $this->redis->exists($key), 'find() leaves it');

        try {
            $this->store()->consume($secret);
            $this->fail('consume() should report the damaged record');
        } catch (TokenStoreException) {
        }
        $this->assertSame(0, $this->redis->exists($key), 'consume() removes it');

        $this->redis->sAdd($key, 'x');
        $this->store()->revoke($secret);
        $this->assertSame(0, $this->redis->exists($key), 'revoke() removes it');
    }

    public function testConcurrentConsumersGetTheTokenOnce(): void
    {
        $secret = $this->store()->issue('user-1', 600);
        $startAt = sprintf('%.6F', microtime(true) + 0.5);

        $processes = [];
        $pipes = [];
        for ($i = 0; $i < 20; $i++) {
            $command = [
                PHP_BINARY,
                dirname(__DIR__) . '/Support/consume.php',
                $this->host,
                (string) $this->port,
                $this->prefix,
                $secret,
                $startAt,
            ];
            $processes[$i] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }

        $consumed = 0;
        foreach ($processes as $i => $process) {
            $this->assertIsResource($process);
            $output = (string) stream_get_contents($pipes[$i][1]);
            $errors = (string) stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            $this->assertSame(0, proc_close($process), $errors);
            $consumed += (int) $output;
        }

        $this->assertSame(1, $consumed);
    }

    private function redisNow(): int
    {
        $time = $this->redis->time();
        $this->assertIsArray($time);

        return (int) $time[0] * 1000 + intdiv((int) $time[1], 1000);
    }

    private function expireTime(string $key): int
    {
        $time = $this->redis->rawCommand('PEXPIRETIME', $key);
        $this->assertIsInt($time);

        return $time;
    }

    /** @return list<string> */
    private function keys(string $pattern): array
    {
        $keys = $this->redis->keys($this->prefix . $pattern);
        $this->assertIsArray($keys);

        return array_values(array_filter($keys, 'is_string'));
    }
}
