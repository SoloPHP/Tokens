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

    private const string LONGEST_EXPIRY = <<<'LUA'
        local function longestExpiry(index)
            local expires = redis.call('ZRANGE', index, -1, -1, 'WITHSCORES')[2]
            if expires and not string.match(expires, '^%d+$') then
                error('Invalid subject index expiry')
            end
            return expires
        end

        LUA;

    public const string ISSUE = self::NOW . self::LONGEST_EXPIRY . <<<'LUA'
        local token = ARGV[1] .. 'token:' .. ARGV[2]
        local index = ARGV[1] .. 'subject:' .. redis.sha1hex(ARGV[3])
        local expires = string.format('%.0f', now + tonumber(ARGV[5]) * 1000)

        -- Redis does not roll back failed scripts. Check the index before creating either entry.
        redis.call('ZREMRANGEBYSCORE', index, '-inf', now)
        local longest = longestExpiry(index)
        local indexExpires = longest and tonumber(longest) > tonumber(expires) and longest or expires
        if redis.acl_check_cmd then
            if not redis.acl_check_cmd('PEXPIREAT', token, expires)
                or not redis.acl_check_cmd('PEXPIREAT', index, indexExpires) then
                return redis.error_reply('NOPERM Missing permission for PEXPIREAT')
            end
            if not redis.acl_check_cmd('ZADD', index, expires, ARGV[2]) then
                return redis.error_reply('NOPERM Missing permission for ZADD')
            end
        else
            -- Before Redis 7, check both commands without creating the fresh key or member.
            redis.call('PEXPIREAT', token, expires)
            redis.call('ZADD', index, 'XX', expires, ARGV[2])
        end
        redis.call('HSET', token, 'subject', ARGV[3], 'data', ARGV[4], 'expires', expires)
        redis.call('PEXPIREAT', token, expires)
        redis.call('ZADD', index, expires, ARGV[2])
        redis.call('PEXPIREAT', index, indexExpires)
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
        if not damaged then
            if tonumber(expires) <= now then
                return {}
            end
            -- An evicted index must never let a token survive revokeAll().
            local score = redis.pcall('ZSCORE', index, ARGV[2])
            if type(score) == 'table' then
                if not string.match(score.err, '^WRONGTYPE ') then
                    return score
                end
                -- consume() still deletes the damaged token, but cannot ZREM from this key.
                index = nil
            end
            damaged = score ~= expires
        end

        LUA;

    private const string RESULT = <<<'LUA'
        if damaged then
            return redis.error_reply('Invalid token record')
        end
        return {subject, data, tonumber(expires)}
        LUA;

    private const string REMOVE = self::LONGEST_EXPIRY . <<<'LUA'
        redis.call('DEL', token)
        if index and redis.call('ZREM', index, ARGV[2]) == 1 then
            local expires = longestExpiry(index)
            if expires then
                redis.call('PEXPIREAT', index, expires)
            end
        end

        LUA;

    public const string FIND = self::FETCH . self::RESULT;

    public const string EXTEND = self::FETCH . self::LONGEST_EXPIRY . <<<'LUA'
        -- Another extension may have moved the expiry. The subject and data must still match the read.
        if damaged or subject ~= ARGV[4] or data ~= ARGV[5] then
            return redis.error_reply('Invalid token record')
        end
        local extended = string.format('%.0f', now + tonumber(ARGV[3]) * 1000)
        if tonumber(extended) <= tonumber(expires) then
            return {tonumber(expires)}
        end

        local longest = longestExpiry(index)
        local indexExpires = tonumber(longest) > tonumber(extended) and longest or extended
        -- Redis does not roll back failed scripts. Check key-specific permissions before the first write.
        if redis.acl_check_cmd and (
            not redis.acl_check_cmd('PEXPIREAT', token, extended)
            or not redis.acl_check_cmd('PEXPIREAT', index, indexExpires)
            or not redis.acl_check_cmd('HSET', token, 'expires', extended)
            or not redis.acl_check_cmd('ZADD', index, 'XX', extended, ARGV[2])
        ) then
            return redis.error_reply('NOPERM Missing permission to extend token')
        end

        -- Start with a removal so Redis can still extend an existing token at its memory limit.
        redis.call('ZREMRANGEBYSCORE', index, '-inf', now)
        if not redis.acl_check_cmd then
            -- Before Redis 7, check write access with the old values. PEXPIREAT applies to both keys or neither.
            redis.call('HSET', token, 'expires', expires)
            redis.call('ZADD', index, 'XX', expires, ARGV[2])
        end
        redis.call('PEXPIREAT', index, indexExpires)
        redis.call('PEXPIREAT', token, extended)
        redis.call('HSET', token, 'expires', extended)
        redis.call('ZADD', index, 'XX', extended, ARGV[2])
        return {tonumber(extended)}
        LUA;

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
