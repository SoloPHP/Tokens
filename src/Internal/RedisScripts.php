<?php

declare(strict_types=1);

namespace Solo\Tokens\Internal;

/**
 * ARGV[1] is the key prefix and ARGV[2] the secret's hash or the subject. Keys are built here rather than
 * passed in, because consume() and revoke() learn the subject's index only from the token itself. Times are
 * Unix milliseconds on the Redis clock.
 *
 * @internal
 */
final class RedisScripts
{
    private const string NOW = <<<'LUA'
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)

        LUA;

    public const string ISSUE = self::NOW . <<<'LUA'
        local token = ARGV[1] .. 'token:' .. ARGV[2]
        local index = ARGV[1] .. 'subject:' .. redis.sha1hex(ARGV[3])
        local expires = string.format('%.0f', now + tonumber(ARGV[5]) * 1000)
        redis.call('HSET', token, 'subject', ARGV[3], 'data', ARGV[4], 'expires', expires)
        redis.call('PEXPIREAT', token, expires)
        redis.call('ZREMRANGEBYSCORE', index, '-inf', now)
        redis.call('ZADD', index, expires, ARGV[2])
        local longest = redis.call('ZRANGE', index, -1, -1, 'WITHSCORES')
        redis.call('PEXPIREAT', index, longest[2])
        return {}
        LUA;

    private const string FETCH = self::NOW . <<<'LUA'
        local token = ARGV[1] .. 'token:' .. ARGV[2]
        local kind = redis.call('TYPE', token)['ok']
        if kind == 'none' then
            return {}
        end
        local record = {false, false, false}
        if kind == 'hash' then
            record = redis.call('HMGET', token, 'subject', 'data', 'expires')
        end
        local damaged = not record[1] or not record[2] or not record[3]
            or not string.match(record[3], '^%d+$') or redis.call('PTTL', token) < 0
        local function remove()
            redis.call('DEL', token)
            if record[1] then
                redis.call('ZREM', ARGV[1] .. 'subject:' .. redis.sha1hex(record[1]), ARGV[2])
            end
        end

        LUA;

    private const string LIVE = <<<'LUA'
        local expires = tonumber(record[3])
        if expires <= now then
            return {}
        end

        LUA;

    public const string FIND = self::FETCH . <<<'LUA'
        if damaged then
            return redis.error_reply('Invalid token record')
        end

        LUA . self::LIVE . <<<'LUA'
        return {record[1], record[2], expires}
        LUA;

    public const string CONSUME = self::FETCH . <<<'LUA'
        if damaged then
            remove()
            return redis.error_reply('Invalid token record')
        end

        LUA . self::LIVE . <<<'LUA'
        remove()
        return {record[1], record[2], expires}
        LUA;

    public const string REVOKE = self::FETCH . <<<'LUA'
        remove()
        return {}
        LUA;

    public const string REVOKE_ALL = <<<'LUA'
        local index = ARGV[1] .. 'subject:' .. redis.sha1hex(ARGV[2])
        for _, hash in ipairs(redis.call('ZRANGE', index, 0, -1)) do
            redis.call('DEL', ARGV[1] .. 'token:' .. hash)
        end
        redis.call('DEL', index)
        return {}
        LUA;
}
