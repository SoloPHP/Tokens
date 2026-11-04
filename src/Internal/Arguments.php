<?php

declare(strict_types=1);

namespace Solo\Tokens\Internal;

use Solo\Tokens\Exception\TokenStoreException;

/** @internal */
final class Arguments
{
    private const int MAX_TTL = 2_147_483_647;

    private const int MAX_DEPTH = 512;

    private const int JSON_ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public static function subject(string $subject): void
    {
        if ($subject === '') {
            throw new \InvalidArgumentException('The subject must not be empty');
        }
    }

    /**
     * Validate what issue() was given and return the data as stored.
     *
     * @param array<mixed> $data
     */
    public static function issue(string $subject, int $ttlSeconds, array $data): string
    {
        self::subject($subject);

        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL) {
            throw new \InvalidArgumentException(
                'The lifetime must be between 1 and ' . self::MAX_TTL . " seconds, {$ttlSeconds} given",
            );
        }

        try {
            return json_encode($data, self::JSON_ENCODE_FLAGS, self::MAX_DEPTH);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException("The token data cannot be encoded as JSON: {$e->getMessage()}", 0, $e);
        }
    }

    /** @return array<mixed> */
    public static function data(string $stored): array
    {
        try {
            // json_decode() counts one level more than json_encode() does for the same value.
            $data = json_decode($stored, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TokenStoreException("The stored token data is not valid JSON: {$e->getMessage()}", 0, $e);
        }

        if (!is_array($data)) {
            throw new TokenStoreException('The stored token data is not a JSON array or object');
        }

        return $data;
    }
}
