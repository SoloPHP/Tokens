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
                $this->redis->zAdd($this->indexKey($subject), $expires, $hash);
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

        $this->assertSame([$this->tokenKey($secret)], $this->keys('token:*'));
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

        $left = $this->redis->pttl($this->tokenKey($secret));

        $this->assertIsInt($left);
        $this->assertGreaterThan(599_000, $left);
        $this->assertLessThanOrEqual(600_000, $left);
    }

    public function testTheSubjectIndexLastsAsLongAsItsLongestToken(): void
    {
        $store = $this->store();
        $index = $this->indexKey('user-1');

        $store->issue('user-1', 100);
        $store->issue('user-1', 50);
        $this->assertGreaterThan(99_000, $this->redis->pttl($index));

        $store->issue('user-1', 200);
        $this->assertGreaterThan(199_000, $this->redis->pttl($index));
    }

    public function testExtendingMovesTheTokenKeyAndItsIndexTogether(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 60);

        $token = $store->extend($secret, 600);

        $this->assertNotNull($token);
        $end = (int) $token->expiresAt->format('Uv');
        $this->assertSame($end, $this->expireTime($this->tokenKey($secret)));
        $this->assertSame($end, $this->expireTime($this->indexKey('user-1')));
        $this->assertSame([Secret::hash($secret) => (float) $end], $this->indexScores('user-1'));
    }

    public function testExtendingAShorterTokenKeepsTheIndexUntilTheLongestOne(): void
    {
        $store = $this->store();
        $longest = $store->issue('user-1', 1200);
        $store->extend($store->issue('user-1', 60), 600);

        $this->assertSame(
            $this->expireTime($this->tokenKey($longest)),
            $this->expireTime($this->indexKey('user-1')),
        );
    }

    public function testRemovingTheLongestTokenShortensTheIndexLifetime(): void
    {
        $store = $this->store();
        $index = $this->indexKey('user-1');
        $first = $store->issue('user-1', 60);
        $second = $store->issue('user-1', 120);
        $third = $store->issue('user-1', 600);

        $store->revoke($third);
        $this->assertSame($this->expireTime($this->tokenKey($second)), $this->expireTime($index));

        $store->consume($second);
        $this->assertSame($this->expireTime($this->tokenKey($first)), $this->expireTime($index));
    }

    public function testAnInvalidIndexDoesNotLeaveATokenAfterFailedIssue(): void
    {
        $index = $this->indexKey('user-1');
        $this->redis->set($index, 'wrong type');

        $this->assertStoreFails(fn() => $this->store()->issue('user-1', 600), 'A damaged index should prevent issue');

        $this->assertSame([], $this->keys('token:*'));
        $this->assertSame('wrong type', $this->redis->get($index));
    }

    public function testFailedIndexExpiryDoesNotLeaveAPartialIssue(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $index = $this->indexKey('user-1');
        // A sorted set accepts fractional scores, but PEXPIREAT requires integer milliseconds.
        $this->redis->zAdd($index, 8_000_000_000_000.5, 'damaged');
        $before = $this->redis->zRange($index, 0, -1, true);
        $expires = $this->expireTime($index);

        $this->assertStoreFails(fn() => $store->issue('user-1', 1200), 'The invalid expiry should prevent issue');

        $this->assertSame($before, $this->redis->zRange($index, 0, -1, true));
        $this->assertSame($expires, $this->expireTime($index));
        $this->assertSame([$this->tokenKey($secret)], $this->keys('token:*'));
        $this->assertNotNull($store->find($secret));
    }

    /** @param list<string> $denied */
    #[DataProvider('deniedExtensionCommands')]
    public function testAFailedExtensionLeavesTheTokenAsItWas(array $denied): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $token = $store->find($secret);
        $before = $this->deadlines($secret);
        $user = 'solo-tokens-test-' . bin2hex(random_bytes(6));
        $this->redis->rawCommand('ACL', 'SETUSER', $user, 'on', '>pass', '~*', '&*', '+@all', ...$denied);

        try {
            $restricted = new \Redis();
            $restricted->connect($this->host, $this->port);
            $restricted->auth([$user, 'pass']);
            $this->assertStoreFails(
                fn() => (new RedisTokenStore($restricted, $this->prefix))->extend($secret, 1200),
                'A refused command should be reported',
            );
        } finally {
            $this->redis->rawCommand('ACL', 'DELUSER', $user);
        }

        $this->assertEquals($token, $store->find($secret));
        $this->assertSame($before, $this->deadlines($secret));
        $this->assertNotNull($store->extend($secret, 1200));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function deniedExtensionCommands(): iterable
    {
        yield 'key expiry' => [['-pexpireat']];
        yield 'token key expiry only' => [['-pexpireat', '(+pexpireat ~*:subject:*)']];
        yield 'index key expiry only' => [['-pexpireat', '(+pexpireat ~*:token:*)']];
        yield 'token record' => [['-hset']];
        yield 'subject index' => [['-zadd']];
        yield 'index cleanup' => [['-zremrangebyscore']];
    }

    /** @return array{expires: string, scores: array<mixed>, token: int, index: int} */
    private function deadlines(#[\SensitiveParameter] string $secret): array
    {
        $key = $this->tokenKey($secret);
        $expires = $this->redis->hGet($key, 'expires');
        $this->assertIsString($expires);

        return [
            'expires' => $expires,
            'scores' => $this->indexScores('user-1'),
            'token' => $this->expireTime($key),
            'index' => $this->expireTime($this->indexKey('user-1')),
        ];
    }

    public function testARedisOutOfMemoryStillExtends(): void
    {
        if ($this->serverSetting('maxmemory-policy') !== 'noeviction') {
            $this->markTestSkipped('This test needs maxmemory-policy noeviction: any other could evict foreign keys');
        }
        $store = $this->store();
        $secret = $store->issue('user-1', 60);
        $limit = $this->serverSetting('maxmemory');
        try {
            $this->assertTrue($this->redis->config('SET', 'maxmemory', '1'));
            $token = $store->extend($secret, 600);
        } finally {
            $this->assertTrue($this->redis->config('SET', 'maxmemory', $limit));
        }

        $this->assertNotNull($token);
        $this->assertExpiresIn(600, $token);
        $this->assertEquals($token, $store->find($secret));
    }

    #[DataProvider('invalidStoredData')]
    public function testExtendingUnreadableDataPreservesAllDeadlines(string $data): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 60);
        $this->redis->hSet($this->tokenKey($secret), 'data', $data);
        $before = $this->deadlines($secret);

        $this->assertStoreFails(fn() => $store->extend($secret, 600), 'Unreadable token data must be reported');

        $this->assertSame($before, $this->deadlines($secret));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidStoredData(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'JSON only Redis can read' => ["[\"\xB1\"]"];
        yield 'JSON scalar' => ['false'];
    }

    public function testDataDamagedAfterValidationCannotBeExtended(): void
    {
        $secret = $this->store()->issue('user-1', 60);
        $key = $this->tokenKey($secret);
        $before = $this->deadlines($secret);

        // Run both scripts on Redis, inserting a write between the read and the extension.
        $client = $this->createStub(\Redis::class);
        $client->method('getMode')->willReturn(\Redis::ATOMIC);
        $client->method('getOption')->willReturnCallback($this->redis->getOption(...));
        $client->method('eval')->willReturnCallback(function (string $script, array $args) use ($key): mixed {
            static $first = true;
            $reply = $this->redis->eval($script, $args);
            if ($first) {
                $first = false;
                $this->redis->hSet($key, 'data', '{');
            }

            return $reply;
        });
        $store = new RedisTokenStore($client, $this->prefix);
        $this->assertStoreFails(fn() => $store->extend($secret, 600), 'The data changed during extension');

        $this->assertSame($before, $this->deadlines($secret));
    }

    public function testConsumingATokenWithAWrongTypeIndexRemovesOnlyTheToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $index = $this->indexKey('user-1');
        $this->redis->set($index, 'wrong type');

        $this->assertStoreFails(fn() => $store->find($secret), 'find() should report the damaged index');
        $this->assertStoreFails(fn() => $store->extend($secret, 1200), 'extend() should report the damaged index');
        $this->assertSame(1, $this->redis->exists($this->tokenKey($secret)));
        $this->assertStoreFails(fn() => $store->consume($secret), 'consume() should report the damaged index');
        $this->assertSame(0, $this->redis->exists($this->tokenKey($secret)));
        $this->assertSame('wrong type', $this->redis->get($index));
    }

    public function testLosingAnIndexCannotLeaveAUsableTokenAfterRevokeAll(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $this->redis->del($this->indexKey('user-1'));
        $store->revokeAll('user-1');
        $fresh = $store->issue('user-1', 600);

        $this->assertStoreFails(fn() => $store->find($secret), 'An unindexed token should be reported');
        $this->assertStoreFails(fn() => $store->extend($secret, 1200), 'An unindexed token should be reported');
        $this->assertStoreFails(fn() => $store->find($secret), 'extend() must not index the token again');
        $this->assertSame(1, $this->redis->exists($this->tokenKey($secret)));

        $this->assertStoreFails(fn() => $store->consume($secret), 'An unindexed token should be reported');
        $this->assertNull($store->find($secret));
        $this->assertNotNull($store->find($fresh));
    }

    public function testChangingTheSubjectCannotTransferAToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $this->redis->hSet($this->tokenKey($secret), 'subject', 'user-2');

        $this->expectException(TokenStoreException::class);
        $store->find($secret);
    }

    public function testTheStoredExpiryMustMatchTheIndexScore(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $this->redis->hIncrBy($this->tokenKey($secret), 'expires', 1);

        $this->expectException(TokenStoreException::class);
        $store->find($secret);
    }

    public function testAForeignIndexEntryCannotRevokeAnotherSubjectsToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $other = $store->issue('user-2', 600);
        $index = $this->indexKey('user-1');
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
            $this->redis->zRange($this->indexKey('user-1'), 0, -1),
        );
    }

    public function testExpiredTokensLeaveTheSubjectIndexOnTheNextIssue(): void
    {
        $store = $this->store();
        $index = $this->indexKey('user-1');
        $kept = $store->issue('user-1', 60);
        $this->redis->zAdd($index, $this->redisNow() - 1, Secret::hash(Secret::generate()));

        $live = $store->issue('user-1', 600);

        $this->assertSame([Secret::hash($kept), Secret::hash($live)], $this->redis->zRange($index, 0, -1));
        $this->assertSame($this->expireTime($this->tokenKey($live)), $this->expireTime($index));
    }

    public function testExpiredTokensLeaveTheSubjectIndexOnAnExtension(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 60);
        $ended = Secret::hash(Secret::generate());
        $this->redis->zAdd($this->indexKey('user-1'), $this->redisNow() - 1, $ended);

        $before = $this->indexScores('user-1');
        $this->assertNotNull($store->extend($secret, 5));
        $this->assertSame($before, $this->indexScores('user-1'));

        $store->extend($secret, 600);
        $this->assertSame([Secret::hash($secret)], $this->redis->zRange($this->indexKey('user-1'), 0, -1));
    }

    public function testExpiresAtIsTheMomentRedisEndsTheToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        usleep(300_000);

        $token = $store->find($secret);

        $this->assertNotNull($token);
        $this->assertSame(
            $this->expireTime($this->tokenKey($secret)),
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

    public function testRevokingAllRemovesDamagedKeysAndLiveTokens(): void
    {
        $store = $this->store();
        $damaged = $store->issue('user-1', 600);
        $store->issue('user-1', 600);
        $this->redis->set($this->tokenKey($damaged), 'wrong type', ['EX' => 60]);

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
        $this->assertSame(1, $this->redis->exists('client:' . $this->tokenKey($secret)));

        $this->redis->setOption(\Redis::OPT_PREFIX, 'client:');
        $store->revokeAll('user-1');
        $this->assertNull($store->find($secret));
    }

    /** @param array<string, string> $record */
    #[DataProvider('damagedRecords')]
    public function testADamagedRecordIsReported(array $record, bool $expiring): void
    {
        $secret = $this->insertDamagedRecord($record, $expiring);
        $key = $this->tokenKey($secret);

        $this->assertStoreFails(fn() => $this->store()->find($secret), 'find() should report the damaged record');
        $this->assertSame(1, $this->redis->exists($key), 'find() leaves it');

        $this->assertStoreFails(fn() => $this->store()->extend($secret, 60), 'extend() should report the damage');
        $this->assertSame(1, $this->redis->exists($key), 'extend() leaves it');

        $this->assertStoreFails(fn() => $this->store()->consume($secret), 'consume() should report the damaged record');
        $this->assertSame(0, $this->redis->exists($key), 'consume() removes it');
    }

    /** @param array<string, string> $record */
    #[DataProvider('damagedRecords')]
    public function testRevokingADamagedRecordRemovesIt(array $record, bool $expiring): void
    {
        $secret = $this->insertDamagedRecord($record, $expiring);
        $key = $this->tokenKey($secret);

        $this->store()->revoke($secret);

        $this->assertSame(0, $this->redis->exists($key));
    }

    /** @param array<string, string> $record */
    private function insertDamagedRecord(array $record, bool $expiring): string
    {
        $secret = Secret::generate();
        $hash = Secret::hash($secret);
        $key = $this->tokenKey($secret);
        $this->redis->hMSet($key, $record);
        if ($expiring) {
            $this->redis->expire($key, 60);
        }
        // A missing index entry must not mask a broken field or invalid JSON.
        if (isset($record['subject'], $record['expires']) && is_numeric($record['expires'])) {
            $index = $this->indexKey($record['subject']);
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

    public function testAKeyOfAnotherTypeIsReportedByFindAndRemovedByConsumeAndRevoke(): void
    {
        $secret = Secret::generate();
        $key = $this->tokenKey($secret);
        $this->redis->set($key, 'x', ['EX' => 60]);

        $this->assertStoreFails(fn() => $this->store()->find($secret), 'find() should report the damaged record');
        $this->assertSame(1, $this->redis->exists($key), 'find() leaves it');

        $this->assertStoreFails(fn() => $this->store()->consume($secret), 'consume() should report the damaged record');
        $this->assertSame(0, $this->redis->exists($key), 'consume() removes it');

        $this->redis->sAdd($key, 'x');
        $this->store()->revoke($secret);
        $this->assertSame(0, $this->redis->exists($key), 'revoke() removes it');
    }

    public function testConcurrentConsumersGetTheTokenOnce(): void
    {
        $secret = $this->store()->issue('user-1', 600);
        $workers = $this->startWorkers(20, 'consume.php', $secret, microtime(true) + 0.5);

        $consumed = 0;
        foreach ($workers as $worker) {
            $consumed += $this->workerResult($worker);
        }

        $this->assertSame(1, $consumed);
    }

    #[DataProvider('endings')]
    public function testConcurrentExtensionsNeverReviveAnEndedToken(string $ending): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $startAt = microtime(true) + 0.5;
        $endAt = $startAt + 0.3;
        $stopAt = $startAt + 0.6;
        $workers = $this->startWorkers(8, 'extend.php', $secret, $startAt, $stopAt);

        time_sleep_until($endAt);
        match ($ending) {
            'revoke' => $store->revoke($secret),
            'revokeAll' => $store->revokeAll('user-1'),
            default => $this->assertNotNull($store->consume($secret)),
        };

        foreach ($workers as $worker) {
            $extensions = $this->workerResult($worker);
            $this->assertGreaterThan(0, $extensions, 'Every process should extend the token before it ends');
        }

        $this->assertNull($store->find($secret));
        $this->assertSame([], $this->keys('*'));
    }

    /** @return iterable<string, array{string}> */
    public static function endings(): iterable
    {
        yield 'revoked' => ['revoke'];
        yield 'revoked with all of its subject' => ['revokeAll'];
        yield 'consumed' => ['consume'];
    }

    /** @return list<array{resource|false, array<int, resource>}> */
    private function startWorkers(
        int $count,
        string $script,
        #[\SensitiveParameter] string $secret,
        float $startAt,
        ?float $stopAt = null,
    ): array {
        $command = [
            PHP_BINARY,
            dirname(__DIR__) . '/Support/' . $script,
            $this->host,
            (string) $this->port,
            $this->prefix,
            $secret,
            sprintf('%.6F', $startAt),
        ];
        if ($stopAt !== null) {
            $command[] = sprintf('%.6F', $stopAt);
        }

        $workers = [];
        for ($i = 0; $i < $count; $i++) {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $workers[] = [$process, $pipes];
        }

        return $workers;
    }

    /** @param array{resource|false, array<int, resource>} $worker */
    private function workerResult(array $worker): int
    {
        [$process, $pipes] = $worker;
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);

        return (int) $output;
    }

    /** @param \Closure(): mixed $operation */
    private function assertStoreFails(\Closure $operation, string $message): void
    {
        try {
            $operation();
        } catch (TokenStoreException) {
            return;
        }

        $this->fail($message);
    }

    private function tokenKey(string $secret): string
    {
        return $this->prefix . 'token:' . Secret::hash($secret);
    }

    private function indexKey(string $subject): string
    {
        return $this->prefix . 'subject:' . sha1($subject);
    }

    /** @return array<mixed> */
    private function indexScores(string $subject): array
    {
        $scores = $this->redis->zRange($this->indexKey($subject), 0, -1, true);
        $this->assertIsArray($scores);

        return $scores;
    }

    private function serverSetting(string $name): string
    {
        $config = $this->redis->config('GET', $name);
        $value = is_array($config) ? $config[$name] ?? null : null;
        $this->assertIsString($value);

        return $value;
    }

    private function redisNow(): int
    {
        $time = $this->redis->time();
        $this->assertIsArray($time);

        return (int) $time[0] * 1000 + intdiv((int) $time[1], 1000);
    }

    private function expireTime(string $key): int
    {
        $time = $this->redis->pexpiretime($key);
        $this->assertIsInt($time);
        $this->assertGreaterThan(0, $time, "Expected an expiring Redis key: {$key}");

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
