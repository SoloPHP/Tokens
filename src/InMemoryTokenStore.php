<?php

declare(strict_types=1);

namespace Solo\Tokens;

use Psr\Clock\ClockInterface;
use Solo\Tokens\Internal\Arguments;
use Solo\Tokens\Internal\SystemClock;
use Solo\Tokens\Internal\Time;

/**
 * Tokens in this object's memory, for tests and single-process tools. The contract is the one
 * RedisTokenStore keeps, data goes through the same JSON, and the clock decides when a token ends.
 */
final class InMemoryTokenStore implements TokenStore
{
    private const int MIN_PURGE_INTERVAL = 100;

    /** @var array<string, array{subject: string, data: string, expiresAt: \DateTimeImmutable}> */
    private array $tokens = [];

    private int $issuesUntilPurge = self::MIN_PURGE_INTERVAL;

    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
    }

    #[\Override]
    public function issue(string $subject, int $ttlSeconds, array $data = []): string
    {
        $stored = Arguments::issue($subject, $ttlSeconds, $data);
        $now = $this->clock->now();

        if (--$this->issuesUntilPurge === 0) {
            $this->removeExpired($now);
        }

        $secret = Secret::generate();
        $hash = Secret::hash($secret) ?? throw new \LogicException('A generated secret must have a hash');
        $this->tokens[$hash] = [
            'subject' => $subject,
            'data' => $stored,
            'expiresAt' => Time::after($now, $ttlSeconds * 1000),
        ];

        return $secret;
    }

    #[\Override]
    public function find(#[\SensitiveParameter] string $secret): ?Token
    {
        $hash = $this->liveHash($secret);

        return $hash === null ? null : $this->token($this->tokens[$hash]);
    }

    #[\Override]
    public function consume(#[\SensitiveParameter] string $secret): ?Token
    {
        $hash = $this->liveHash($secret);
        if ($hash === null) {
            return null;
        }

        $record = $this->tokens[$hash];
        unset($this->tokens[$hash]);

        return $this->token($record);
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

        $this->tokens = array_filter($this->tokens, static fn(array $record): bool => $record['subject'] !== $subject);
    }

    /**
     * Remove expired tokens and return the number removed. issue() also sweeps periodically.
     */
    public function purgeExpired(): int
    {
        return $this->removeExpired($this->clock->now());
    }

    private function liveHash(#[\SensitiveParameter] string $secret): ?string
    {
        $hash = Secret::hash($secret);
        if ($hash === null || !isset($this->tokens[$hash])) {
            return null;
        }

        if ($this->tokens[$hash]['expiresAt'] <= $this->clock->now()) {
            unset($this->tokens[$hash]);

            return null;
        }

        return $hash;
    }

    /** @param array{subject: string, data: string, expiresAt: \DateTimeImmutable} $record */
    private function token(array $record): Token
    {
        return new Token($record['subject'], Arguments::data($record['data']), $record['expiresAt']);
    }

    private function removeExpired(\DateTimeImmutable $now): int
    {
        $before = count($this->tokens);
        $this->tokens = array_filter($this->tokens, static fn(array $record): bool => $record['expiresAt'] > $now);

        // Space full scans by the number of live tokens so the amortized cost per issue stays constant.
        $this->issuesUntilPurge = max(self::MIN_PURGE_INTERVAL, count($this->tokens));

        return $before - count($this->tokens);
    }
}
