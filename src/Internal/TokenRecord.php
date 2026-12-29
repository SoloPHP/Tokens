<?php

declare(strict_types=1);

namespace Solo\Tokens\Internal;

use Solo\Tokens\Exception\TokenStoreException;
use Solo\Tokens\Token;

/** @internal */
final readonly class TokenRecord
{
    private const int MAX_DEPTH = 512;

    private const int JSON_ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(
        public string $subject,
        public string $json,
        public \DateTimeImmutable $expiresAt,
    ) {
    }

    /** @param array<mixed> $data */
    public static function encodeData(array $data): string
    {
        try {
            return json_encode($data, self::JSON_ENCODE_FLAGS, self::MAX_DEPTH);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException("The token data cannot be encoded as JSON: {$e->getMessage()}", 0, $e);
        }
    }

    public function endingAt(\DateTimeImmutable $expiresAt): self
    {
        return new self($this->subject, $this->json, $expiresAt);
    }

    public function toToken(): Token
    {
        try {
            // json_decode() counts one level more than json_encode() does for the same value.
            $data = json_decode($this->json, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TokenStoreException("The stored token data is not valid JSON: {$e->getMessage()}", 0, $e);
        }

        if (!is_array($data)) {
            throw new TokenStoreException('The stored token data is not a JSON array or object');
        }

        return new Token($this->subject, $data, $this->expiresAt);
    }
}
