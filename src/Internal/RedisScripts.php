<?php

declare(strict_types=1);

namespace Solo\Tokens\Internal;

/**
 * ARGV[1] is the key prefix and ARGV[2] the secret's hash or the subject. Keys are built here because
 * consume() and revoke() learn the subject's index only from the token itself. Times are Unix
 * milliseconds on the Redis clock.
 *
 * @internal
 */
final class RedisScripts
{
    private const string NOW = <<<'LUA'
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)

        LUA;

    private const string EXPIRE_INDEX = <<<'LUA'
        local function expireIndex(index)
            local longest = redis.call('ZRANGE', index, -1, -1, 'WITHSCORES')
            if longest[2] then
                redis.call('PEXPIREAT', index, longest[2])
            end
        end

        LUA;

    public const string ISSUE = self::NOW . self::EXPIRE_INDEX . <<<'LUA'
        local token = ARGV[1] .. 'token:' .. ARGV[2]
        local index = ARGV[1] .. 'subject:' .. redis.sha1hex(ARGV[3])
        local expires = string.format('%.0f', now + tonumber(ARGV[5]) * 1000)

        -- Redis does not roll back earlier writes when a command fails. Index the hash first.
        redis.call('ZREMRANGEBYSCORE', index, '-inf', now)
        redis.call('ZADD', index, expires, ARGV[2])
        expireIndex(index)
        redis.call('HSET', token, 'subject', ARGV[3], 'data', ARGV[4], 'expires', expires)
        redis.call('PEXPIREAT', token, expires)
        return {}
        LUA;

    private const string LOOKUP = <<<'LUA'
        local token = ARGV[1] .. 'token:' .. ARGV[2]
        local kind = redis.call('TYPE', token).ok
        if kind == 'none' then
            return {}
        end

        LUA;

    private const string TOKEN_INDEX = <<<'LUA'
        local index = subject and ARGV[1] .. 'subject:' .. redis.sha1hex(subject)

        LUA;

    private const string FETCH = self::LOOKUP . self::NOW . <<<'LUA'
        local subject, data, expires
        if kind == 'hash' then
            subject, data, expires = unpack(redis.call('HMGET', token, 'subject', 'data', 'expires'))
        end

        LUA . self::TOKEN_INDEX . <<<'LUA'
        local damaged = not subject or subject == '' or not data or not expires
            or not string.match(expires, '^%d+$') or redis.call('PTTL', token) < 0
        if not damaged and tonumber(expires) <= now then
            return {}
        end
        -- An evicted index must never let a token survive revokeAll().
        damaged = damaged or redis.call('ZSCORE', index, ARGV[2]) ~= expires

        LUA;

    private const string RESULT = <<<'LUA'
        if damaged then
            return redis.error_reply('Invalid token record')
        end
        return {subject, data, tonumber(expires)}
        LUA;

    private const string REMOVE = self::EXPIRE_INDEX . <<<'LUA'
        redis.call('DEL', token)
        if index and redis.call('ZREM', index, ARGV[2]) == 1 then
            expireIndex(index)
        end

        LUA;

    public const string FIND = self::FETCH . self::RESULT;

    public const string CONSUME = self::FETCH . self::REMOVE . self::RESULT;

    public const string REVOKE = self::LOOKUP . <<<'LUA'
        local subject = kind == 'hash' and redis.call('HGET', token, 'subject')

        LUA . self::TOKEN_INDEX . self::REMOVE . 'return {}';

    public const string REVOKE_ALL = <<<'LUA'
        local index = ARGV[1] .. 'subject:' .. redis.sha1hex(ARGV[2])
        for _, hash in ipairs(redis.call('ZRANGE', index, 0, -1)) do
            local token = ARGV[1] .. 'token:' .. hash
            local subject = redis.pcall('HGET', token, 'subject')
            if type(subject) == 'table' then
                -- Only a wrong key type identifies a damaged token. Propagate ACL and other errors.
                if not string.match(subject.err, '^WRONGTYPE ') then
                    return subject
                end
                subject = false
            end
            if not subject or subject == ARGV[2] then
                redis.call('DEL', token)
            end
        end
        redis.call('DEL', index)
        return {}
        LUA;
}
