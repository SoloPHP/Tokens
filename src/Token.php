<?php

declare(strict_types=1);

namespace Solo\Tokens;

/** What a store knows about a live token: who it was issued for, what came with it, and when it ends. */
final readonly class Token
{
    /** @param array<mixed> $data */
    public function __construct(
        public string $subject,
        public array $data,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
