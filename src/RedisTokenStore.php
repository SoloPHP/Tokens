<?php

declare(strict_types=1);

namespace Solo\Tokens;

use Solo\Tokens\Exception\TokenStoreException;
use Solo\Tokens\Internal\Arguments;
use Solo\Tokens\Internal\RedisScripts;
use Solo\Tokens\Internal\TokenRecord;

/**
 * Tokens in Redis through phpredis, each change one Lua script on the Redis clock. A token lives at
 * `$prefix . 'token:' . hash` and expires with itself; `$prefix . 'subject:' . sha1(subject)` lists the
 * subject's tokens for revokeAll() and drops the expired ones whenever a token is issued or gets a later
 * end. The client's OPT_PREFIX comes before `$prefix`.
 */
final readonly class RedisTokenStore implements TokenStore
{
    public function __construct(private \Redis $redis, private string $prefix)
    {
    }

    #[\Override]
    public function issue(string $subject, int $ttlSeconds, array $data = []): string
    {
        Arguments::issue($subject, $ttlSeconds);
        $stored = TokenRecord::encodeData($data);
        $secret = Secret::generate();
        $hash = Secret::hash($secret) ?? throw new \LogicException('A generated secret must have a hash');

        $this->expectNothing('issue', RedisScripts::ISSUE, [$hash, $subject, $stored, $ttlSeconds]);

        return $secret;
    }

    #[\Override]
    public function find(#[\SensitiveParameter] string $secret): ?Token
    {
        $hash = Secret::hash($secret);

        return $hash === null ? null : $this->read('find', RedisScripts::FIND, $hash)?->toToken();
    }

    #[\Override]
    public function extend(#[\SensitiveParameter] string $secret, int $ttlSeconds): ?Token
    {
        Arguments::lifetime($ttlSeconds);

        $hash = Secret::hash($secret);
        if ($hash === null) {
            return null;
        }

        $record = $this->read('find', RedisScripts::FIND, $hash);
        if ($record === null) {
            return null;
        }

        // Decode once in PHP. Redis checks the same bytes and the current expiry before writing.
        $token = $record->toToken();
        $reply = $this->evaluate('extend', RedisScripts::EXTEND, [$hash, $ttlSeconds, $token->subject, $record->json]);
        if ($reply === []) {
            return null;
        }
        if (!array_is_list($reply) || count($reply) !== 1 || !is_int($reply[0]) || $reply[0] < 1) {
            throw new TokenStoreException('Unexpected reply from the extend script');
        }

        return new Token($token->subject, $token->data, $this->expiresAt($reply[0]));
    }

    #[\Override]
    public function consume(#[\SensitiveParameter] string $secret): ?Token
    {
        $hash = Secret::hash($secret);

        return $hash === null ? null : $this->read('consume', RedisScripts::CONSUME, $hash)?->toToken();
    }

    #[\Override]
    public function revoke(#[\SensitiveParameter] string $secret): void
    {
        $hash = Secret::hash($secret);
        if ($hash !== null) {
            $this->expectNothing('revoke', RedisScripts::REVOKE, [$hash]);
        }
    }

    #[\Override]
    public function revokeAll(string $subject): void
    {
        Arguments::subject($subject);

        $this->expectNothing('revokeAll', RedisScripts::REVOKE_ALL, [$subject]);
    }

    private function read(string $operation, string $script, string $hash): ?TokenRecord
    {
        $reply = $this->evaluate($operation, $script, [$hash]);
        if ($reply === []) {
            return null;
        }

        if (
            !array_is_list($reply)
            || count($reply) !== 3
            || !is_string($reply[0]) || $reply[0] === ''
            || !is_string($reply[1])
            || !is_int($reply[2]) || $reply[2] < 1
        ) {
            throw new TokenStoreException("Unexpected reply from the {$operation} script");
        }

        return new TokenRecord($reply[0], $reply[1], $this->expiresAt($reply[2]));
    }

    /** @param list<int|string> $args */
    private function expectNothing(string $operation, string $script, array $args): void
    {
        if ($this->evaluate($operation, $script, $args) !== []) {
            throw new TokenStoreException("Unexpected reply from the {$operation} script");
        }
    }

    /**
     * @param list<int|string> $args
     * @return array<mixed>
     */
    private function evaluate(string $operation, string $script, array $args): array
    {
        try {
            if ($this->redis->getMode() !== \Redis::ATOMIC) {
                throw new TokenStoreException('The Redis connection must not be in a transaction or pipeline');
            }
            if (
                $this->redis->getOption(\Redis::OPT_SERIALIZER) !== \Redis::SERIALIZER_NONE
                || $this->redis->getOption(\Redis::OPT_COMPRESSION) !== \Redis::COMPRESSION_NONE
            ) {
                throw new TokenStoreException('The Redis connection must not serialize or compress values');
            }
            $clientPrefix = $this->redis->getOption(\Redis::OPT_PREFIX);
            $prefix = (is_string($clientPrefix) ? $clientPrefix : '') . $this->prefix;
            $reply = $this->redis->eval($script, [$prefix, ...$args], 0);
        } catch (\RedisException $e) {
            throw new TokenStoreException("Redis failed to run the {$operation} script: {$e->getMessage()}", 0, $e);
        }

        if (!is_array($reply)) {
            $error = $this->redis->getLastError() ?? 'no error reported';
            throw new TokenStoreException("The {$operation} script failed: {$error}");
        }

        return $reply;
    }

    private function expiresAt(int $milliseconds): \DateTimeImmutable
    {
        $timestamp = sprintf('@%d.%03d', intdiv($milliseconds, 1000), $milliseconds % 1000);

        return (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
