<?php

declare(strict_types=1);

namespace Solo\Tokens\Internal;

/** @internal */
final class Arguments
{
    private const int MAX_TTL = 2_147_483_647;

    public static function subject(string $subject): void
    {
        if ($subject === '') {
            throw new \InvalidArgumentException('The subject must not be empty');
        }
    }

    public static function issue(string $subject, int $ttlSeconds): void
    {
        self::subject($subject);
        self::lifetime($ttlSeconds);
    }

    public static function lifetime(int $ttlSeconds): void
    {
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL) {
            throw new \InvalidArgumentException(
                'The lifetime must be between 1 and ' . self::MAX_TTL . " seconds, {$ttlSeconds} given",
            );
        }
    }
}
