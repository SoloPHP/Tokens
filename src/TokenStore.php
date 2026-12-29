<?php

declare(strict_types=1);

namespace Solo\Tokens;

use Solo\Tokens\Exception\TokenStoreException;

/**
 * Tokens of one kind: a store for reset links, another for sessions. Only the hash of each secret is
 * stored, so reading the store gives nobody a usable token.
 */
interface TokenStore
{
    /**
     * Issue a token for $subject and return its secret, to put in a link or a cookie.
     *
     * @param array<mixed> $data stored with the token, encodable as JSON
     * @throws \InvalidArgumentException for an empty subject, a lifetime outside 1 to 2_147_483_647 seconds
     *         or data JSON cannot encode
     * @throws TokenStoreException when the store fails
     */
    public function issue(string $subject, int $ttlSeconds, array $data = []): string;

    /**
     * The live token behind $secret, which stays usable, or null. A damaged record is reported and kept.
     *
     * @throws TokenStoreException when the store fails or the token's record is damaged
     */
    public function find(#[\SensitiveParameter] string $secret): ?Token;

    /**
     * Atomically extend a live token to the later of its current expiry and now plus $ttlSeconds.
     * Return the token with that expiry, keeping its secret, subject and data unchanged.
     * A missing, expired, consumed or revoked token returns null. A damaged record keeps its expiry.
     *
     * @throws \InvalidArgumentException for a lifetime outside 1 to 2_147_483_647 seconds
     * @throws TokenStoreException when the store fails or the token's record is damaged
     */
    public function extend(#[\SensitiveParameter] string $secret, int $ttlSeconds): ?Token;

    /**
     * The live token behind $secret, removed in the same step: of concurrent calls, one gets it.
     * A token whose record is damaged is removed as well, then reported.
     *
     * @throws TokenStoreException when the store fails or the token's record is damaged
     */
    public function consume(#[\SensitiveParameter] string $secret): ?Token;

    /**
     * End the token behind $secret, a damaged one included.
     *
     * @throws TokenStoreException when the store fails
     */
    public function revoke(#[\SensitiveParameter] string $secret): void;

    /**
     * Revoke every token issued for $subject.
     *
     * @throws \InvalidArgumentException for an empty subject
     * @throws TokenStoreException when the store fails
     */
    public function revokeAll(string $subject): void;
}
