<?php

declare(strict_types=1);

namespace Solo\Tokens;

/**
 * The string a token is known by outside the store: random hex to hand out, stored only as its SHA-256.
 * Use it directly when a token belongs in a row of your own, such as an invitation on an account.
 */
final class Secret
{
    public const int MIN_BYTES = 32;
    public const int MAX_BYTES = 64;

    private const string FORMAT = '/\A(?:[0-9a-f]{2}){32,64}\z/';

    public static function generate(int $bytes = self::MIN_BYTES): string
    {
        if ($bytes < self::MIN_BYTES || $bytes > self::MAX_BYTES) {
            throw new \InvalidArgumentException(
                'A secret takes ' . self::MIN_BYTES . ' to ' . self::MAX_BYTES . " random bytes, {$bytes} given",
            );
        }

        return bin2hex(random_bytes($bytes));
    }

    /**
     * The hash to store and look up, or null when the value is not a secret generate() could have made.
     */
    public static function hash(#[\SensitiveParameter] string $secret): ?string
    {
        return preg_match(self::FORMAT, $secret) === 1 ? hash('sha256', $secret) : null;
    }
}
