<?php

declare(strict_types=1);

namespace Solo\Tokens\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Solo\Tokens\Exception\TokenStoreException;
use Solo\Tokens\RedisTokenStore;
use Solo\Tokens\Secret;

#[RequiresPhpExtension('redis')]
final class RedisTokenStoreFailureTest extends TestCase
{
    public function testARedisErrorIsReportedWithItsCause(): void
    {
        $cause = new \RedisException('Connection lost');
        $redis = $this->redis();
        $redis->method('eval')->willThrowException($cause);

        try {
            (new RedisTokenStore($redis, 'test:'))->issue('user-1', 60);
            $this->fail('The Redis error should surface');
        } catch (TokenStoreException $e) {
            $this->assertSame($cause, $e->getPrevious());
            $this->assertStringContainsString('Connection lost', $e->getMessage());
        }
    }

    public function testAFailedScriptReportsTheServerError(): void
    {
        $redis = $this->redis();
        $redis->method('eval')->willReturn(false);
        $redis->method('getLastError')->willReturn('ERR Invalid token record');

        $this->expectException(TokenStoreException::class);
        $this->expectExceptionMessage('ERR Invalid token record');

        (new RedisTokenStore($redis, 'test:'))->find(Secret::generate());
    }

    #[DataProvider('nonAtomicModes')]
    public function testAConnectionInATransactionOrPipelineIsRefused(int $mode): void
    {
        $redis = $this->mock($mode);
        $redis->expects($this->never())->method('eval');

        $this->expectException(TokenStoreException::class);

        (new RedisTokenStore($redis, 'test:'))->issue('user-1', 60);
    }

    /** @return iterable<string, array{int}> */
    public static function nonAtomicModes(): iterable
    {
        yield 'transaction' => [\Redis::MULTI];
        yield 'pipeline' => [\Redis::PIPELINE];
    }

    /** @param array{int, int} $options */
    #[DataProvider('valueTransforms')]
    public function testAConnectionThatSerializesOrCompressesIsRefused(array $options): void
    {
        $redis = $this->mock(serializer: $options[0], compression: $options[1]);
        $redis->expects($this->never())->method('eval');

        $this->expectException(TokenStoreException::class);

        (new RedisTokenStore($redis, 'test:'))->find(Secret::generate());
    }

    /** @return iterable<string, array{array{int, int}}> */
    public static function valueTransforms(): iterable
    {
        yield 'PHP serializer' => [[\Redis::SERIALIZER_PHP, \Redis::COMPRESSION_NONE]];
        yield 'JSON serializer' => [[\Redis::SERIALIZER_JSON, \Redis::COMPRESSION_NONE]];
        yield 'compression' => [[\Redis::SERIALIZER_NONE, 1]];
    }

    /** @param array<mixed> $reply */
    #[DataProvider('malformedReadReplies')]
    public function testAMalformedReadReplyIsReported(array $reply): void
    {
        $redis = $this->redis();
        $redis->method('eval')->willReturn($reply);
        $store = new RedisTokenStore($redis, 'test:');

        $this->expectException(TokenStoreException::class);

        $store->consume(Secret::generate());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function malformedReadReplies(): iterable
    {
        yield 'too short' => [['user-1', '[]']];
        yield 'too long' => [['user-1', '[]', 1000, 'extra']];
        yield 'not a list' => [['subject' => 'user-1', 'data' => '[]', 'ttl' => 1000]];
        yield 'empty subject' => [['', '[]', 1000]];
        yield 'subject not a string' => [[7, '[]', 1000]];
        yield 'data not a string' => [['user-1', null, 1000]];
        yield 'end at zero' => [['user-1', '[]', 0]];
        yield 'end before the epoch' => [['user-1', '[]', -1]];
        yield 'end not an integer' => [['user-1', '[]', '1000']];
        yield 'data not JSON' => [['user-1', '{', 1000]];
        yield 'data a JSON string' => [['user-1', '"text"', 1000]];
    }

    public function testAnUnexpectedExtensionReplyIsReported(): void
    {
        $redis = $this->redis();
        $redis->method('eval')->willReturn(['user-1', '[]', 1000], ['invalid expiry']);

        $this->expectException(TokenStoreException::class);

        (new RedisTokenStore($redis, 'test:'))->extend(Secret::generate(), 60);
    }

    public function testAnUnexpectedWriteReplyIsReported(): void
    {
        $redis = $this->redis();
        $redis->method('eval')->willReturn([1]);

        $this->expectException(TokenStoreException::class);

        (new RedisTokenStore($redis, 'test:'))->revokeAll('user-1');
    }

    public function testTheSecretStaysOutOfTheTrace(): void
    {
        $secret = Secret::generate();
        $redis = $this->redis();
        $redis->method('eval')->willThrowException(new \RedisException('Connection lost'));

        try {
            (new RedisTokenStore($redis, 'test:'))->consume($secret);
            $this->fail('The Redis error should surface');
        } catch (TokenStoreException $e) {
            $this->assertStringNotContainsString($secret, $e->getMessage());
            foreach ($e->getTrace() as $frame) {
                $this->assertNotContains($secret, $frame['args'] ?? []);
            }
        }
    }

    public function testTheClientPrefixComesFirst(): void
    {
        $redis = $this->mock(prefix: 'client:');
        $redis->expects($this->once())
            ->method('eval')
            ->with($this->anything(), $this->callback(static fn(array $args): bool => $args[0] === 'client:test:'), 0)
            ->willReturn([]);

        (new RedisTokenStore($redis, 'test:'))->revokeAll('user-1');
    }

    private function redis(): \Redis&Stub
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('getMode')->willReturn(\Redis::ATOMIC);
        $redis->method('getOption')->willReturnCallback(self::options());

        return $redis;
    }

    private function mock(
        int $mode = \Redis::ATOMIC,
        string $prefix = '',
        int $serializer = \Redis::SERIALIZER_NONE,
        int $compression = \Redis::COMPRESSION_NONE,
    ): \Redis&MockObject {
        $redis = $this->createMock(\Redis::class);
        $redis->method('getMode')->willReturn($mode);
        $redis->method('getOption')->willReturnCallback(self::options($prefix, $serializer, $compression));

        return $redis;
    }

    /** @return \Closure(int): (int|string) */
    private static function options(
        string $prefix = '',
        int $serializer = \Redis::SERIALIZER_NONE,
        int $compression = \Redis::COMPRESSION_NONE,
    ): \Closure {
        return static fn(int $option): int|string => match ($option) {
            \Redis::OPT_PREFIX => $prefix,
            \Redis::OPT_SERIALIZER => $serializer,
            \Redis::OPT_COMPRESSION => $compression,
            default => 0,
        };
    }
}
