<?php

declare(strict_types=1);

namespace Solo\Tokens\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Tokens\Secret;

final class SecretTest extends TestCase
{
    public function testASecretIsThirtyTwoRandomBytesInHex(): void
    {
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', Secret::generate());
    }

    public function testASecretCanTakeUpToSixtyFourBytes(): void
    {
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{128}\z/', Secret::generate(Secret::MAX_BYTES));
    }

    public function testSecretsDoNotRepeat(): void
    {
        $secrets = array_map(static fn(): string => Secret::generate(), range(1, 100));

        $this->assertCount(100, array_unique($secrets));
    }

    #[DataProvider('outOfRangeLengths')]
    public function testALengthOutsideTheRangeIsRefused(int $bytes): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Secret::generate($bytes);
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRangeLengths(): iterable
    {
        yield 'too short' => [Secret::MIN_BYTES - 1];
        yield 'too long' => [Secret::MAX_BYTES + 1];
    }

    public function testTheHashIsTheSha256OfTheSecret(): void
    {
        $secret = Secret::generate();

        $this->assertSame(hash('sha256', $secret), Secret::hash($secret));
    }

    public function testEveryLengthGenerateMakesHashes(): void
    {
        foreach (range(Secret::MIN_BYTES, Secret::MAX_BYTES) as $bytes) {
            $this->assertNotNull(Secret::hash(Secret::generate($bytes)), "{$bytes} bytes");
        }
    }

    public function testAValueGenerateCouldNotMakeHasNoHash(): void
    {
        $this->assertNull(Secret::hash(''));
        $this->assertNull(Secret::hash(str_repeat('a', 63)));
        $this->assertNull(Secret::hash(str_repeat('A', 64)));
        $this->assertNull(Secret::hash(str_repeat('a', 130)));
    }
}
