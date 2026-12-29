<?php

declare(strict_types=1);

namespace Solo\Tokens;

use Psr\Clock\ClockInterface;
use Solo\Tokens\Internal\Arguments;
use Solo\Tokens\Internal\SystemClock;
use Solo\Tokens\Internal\TokenRecord;

/**
 * Tokens in this object's memory, for tests and single-process tools. The contract is the one
 * RedisTokenStore keeps, data goes through the same JSON, and the clock decides when a token ends.
 */
final class InMemoryTokenStore implements TokenStore
{
    private const int MIN_PURGE_INTERVAL = 100;

    /** @var array<string, TokenRecord> */
    private array $tokens = [];

    private int $issuesUntilPurge = self::MIN_PURGE_INTERVAL;

    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
    }

    #[\Override]
    public function issue(string $subject, int $ttlSeconds, array $data = []): string
    {
        Arguments::issue($subject, $ttlSeconds);
        $stored = TokenRecord::encodeData($data);
        $now = $this->clock->now();

        if (--$this->issuesUntilPurge === 0) {
            $this->removeExpired($now);
        }

        $secret = Secret::generate();
        $hash = Secret::hash($secret) ?? throw new \LogicException('A generated secret must have a hash');
        $this->tokens[$hash] = new TokenRecord($subject, $stored, self::endAfter($now, $ttlSeconds));

        return $secret;
    }

    #[\Override]
    public function find(#[\SensitiveParameter] string $secret): ?Token
    {
        return $this->read($secret);
    }

    #[\Override]
    public function extend(#[\SensitiveParameter] string $secret, int $ttlSeconds): ?Token
    {
        Arguments::lifetime($ttlSeconds);

        return $this->read($secret, extendBy: $ttlSeconds);
    }

    #[\Override]
    public function consume(#[\SensitiveParameter] string $secret): ?Token
    {
        return $this->read($secret, consume: true);
    }

    #[\Override]
    public function revoke(#[\SensitiveParameter] string $secret): void
    {
        $hash = Secret::hash($secret);
        if ($hash !== null) {
            unset($this->tokens[$hash]);
        }
    }

    #[\Override]
    public function revokeAll(string $subject): void
    {
        Arguments::subject($subject);

        foreach ($this->tokens as $hash => $token) {
            if ($token->subject === $subject) {
                unset($this->tokens[$hash]);
            }
        }
    }

    /**
     * Remove expired tokens and return the number removed. issue() also sweeps periodically.
     */
    public function purgeExpired(): int
    {
        return $this->removeExpired($this->clock->now());
    }

    private function read(
        #[\SensitiveParameter] string $secret,
        bool $consume = false,
        ?int $extendBy = null,
    ): ?Token {
        $hash = Secret::hash($secret);
        if ($hash === null) {
            return null;
        }

        // Both now() and add() can suspend a fiber. Finish them before looking up the token.
        $now = $this->clock->now();
        $extended = $extendBy === null ? null : self::endAfter($now, $extendBy);

        $token = $this->tokens[$hash] ?? null;
        if ($token === null) {
            return null;
        }

        $expired = $token->expiresAt <= $now;
        if ($expired || $consume) {
            unset($this->tokens[$hash]);
        } elseif ($extended !== null && $extended > $token->expiresAt) {
            $token = $token->endingAt($extended);
            $this->tokens[$hash] = $token;
        }

        return $expired ? null : $token->toToken();
    }

    private static function endAfter(\DateTimeImmutable $now, int $seconds): \DateTimeImmutable
    {
        return $now->add(new \DateInterval("PT{$seconds}S"));
    }

    private function removeExpired(\DateTimeImmutable $now): int
    {
        $before = count($this->tokens);
        foreach ($this->tokens as $hash => $token) {
            if ($token->expiresAt <= $now) {
                unset($this->tokens[$hash]);
            }
        }

        // Space full scans by the number of live tokens so the amortized cost per issue stays constant.
        $this->issuesUntilPurge = max(self::MIN_PURGE_INTERVAL, count($this->tokens));

        return $before - count($this->tokens);
    }
}
