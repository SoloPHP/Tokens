<?php

declare(strict_types=1);

namespace Solo\Tokens\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Solo\Tokens\Secret;
use Solo\Tokens\Token;
use Solo\Tokens\TokenStore;

abstract class TokenStoreContract extends TestCase
{
    abstract protected function store(): TokenStore;

    abstract protected function elapse(int $seconds): void;

    abstract protected function now(): \DateTimeImmutable;

    public function testAnIssuedSecretFindsItsToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600, ['purpose' => 'reset']);

        $token = $store->find($secret);

        $this->assertNotNull($token);
        $this->assertSame('user-1', $token->subject);
        $this->assertSame(['purpose' => 'reset'], $token->data);
        $this->assertExpiresIn(600, $token);
    }

    public function testFindingLeavesTheTokenUsable(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);

        $this->assertNotNull($store->find($secret));
        $this->assertNotNull($store->find($secret));
        $this->assertNotNull($store->consume($secret));
    }

    public function testEachIssueHandsOutItsOwnSecret(): void
    {
        $store = $this->store();
        $first = $store->issue('user-1', 600);
        $second = $store->issue('user-1', 600);

        $this->assertNotSame($first, $second);
        $this->assertNotNull(Secret::hash($first));
        $this->assertNotNull(Secret::hash($second));
    }

    public function testATokenIsConsumedOnce(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600, ['email' => 'a@example.com']);

        $token = $store->consume($secret);

        $this->assertNotNull($token);
        $this->assertSame(['email' => 'a@example.com'], $token->data);
        $this->assertNull($store->consume($secret));
        $this->assertNull($store->find($secret));
    }

    public function testRevokingEndsOneToken(): void
    {
        $store = $this->store();
        $revoked = $store->issue('user-1', 600);
        $kept = $store->issue('user-1', 600);

        $store->revoke($revoked);

        $this->assertNull($store->find($revoked));
        $this->assertNotNull($store->find($kept));
    }

    public function testRevokingAllEndsEveryTokenOfTheSubjectAndNoOther(): void
    {
        $store = $this->store();
        $first = $store->issue('user-1', 600);
        $second = $store->issue('user-1', 60);
        $other = $store->issue('user-2', 600);

        $store->revokeAll('user-1');

        $this->assertNull($store->find($first));
        $this->assertNull($store->find($second));
        $this->assertNotNull($store->find($other));
    }

    public function testATokenIssuedAfterRevokingAllWorks(): void
    {
        $store = $this->store();
        $store->issue('user-1', 600);
        $store->revokeAll('user-1');

        $secret = $store->issue('user-1', 600);

        $this->assertNotNull($store->find($secret));
    }

    public function testRevokingAllForASubjectWithoutTokensIsHarmless(): void
    {
        $store = $this->store();
        $store->revokeAll('nobody');

        $this->assertNull($store->find(Secret::generate()));
    }

    public function testATokenConsumedOrRevokedLeavesTheOthersOfItsSubjectToRevokeAll(): void
    {
        $store = $this->store();
        $consumed = $store->issue('user-1', 600);
        $revoked = $store->issue('user-1', 600);
        $left = $store->issue('user-1', 600);
        $store->consume($consumed);
        $store->revoke($revoked);

        $store->revokeAll('user-1');

        $this->assertNull($store->find($left));
    }

    public function testATokenLivesUntilItsLifetimeEnds(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 3);
        $this->elapse(1);

        $token = $store->find($secret);

        $this->assertNotNull($token);
        $this->assertExpiresIn(2, $token);
    }

    public function testAnExpiredTokenIsGone(): void
    {
        $store = $this->store();
        $found = $store->issue('user-1', 2);
        $consumed = $store->issue('user-1', 2);
        $this->elapse(2);

        $this->assertNull($store->find($found));
        $this->assertNull($store->consume($consumed));
    }

    public function testExtendingKeepsTheTokenLongerUnderTheSameSecret(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 5, ['role' => 3]);

        $extended = $store->extend($secret, 600);

        $this->assertNotNull($extended);
        $this->assertSame('user-1', $extended->subject);
        $this->assertSame(['role' => 3], $extended->data);
        $this->assertExpiresIn(600, $extended);
        $this->assertEquals($extended, $store->find($secret));

        $this->elapse(10);
        $this->assertNotNull($store->find($secret));
    }

    public function testAnExtendedTokenStillEnds(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 5);
        $store->extend($secret, 60);
        $this->elapse(60);

        $this->assertNull($store->find($secret));
        $this->assertNull($store->extend($secret, 60));
        $this->assertNull($store->find($secret));
    }

    public function testExtendingNeverShortensAToken(): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);
        $issued = $store->find($secret);

        $this->assertEquals($issued, $store->extend($secret, 60));
        $this->assertEquals($issued, $store->find($secret));
    }

    public function testExtendingLeavesTheOtherTokensAlone(): void
    {
        $store = $this->store();
        $extended = $store->issue('user-1', 60);
        $same = $store->issue('user-1', 60);
        $other = $store->issue('user-2', 60);

        $store->extend($extended, 600);
        $this->elapse(60);

        $this->assertNotNull($store->find($extended));
        $this->assertNull($store->find($same));
        $this->assertNull($store->find($other));
    }

    public function testAnEndedTokenCannotBeExtended(): void
    {
        $store = $this->store();
        $consumed = $store->issue('user-1', 600);
        $revoked = $store->issue('user-1', 600);
        $revokedWithAll = $store->issue('user-1', 600);
        $store->consume($consumed);
        $store->revoke($revoked);
        $store->revokeAll('user-1');

        foreach ([$consumed, $revoked, $revokedWithAll] as $secret) {
            $this->assertNull($store->extend($secret, 1200));
            $this->assertNull($store->find($secret));
        }
    }

    public function testAnExtendedTokenCanBeRevokedAndConsumed(): void
    {
        $store = $this->store();
        $secrets = [];
        for ($i = 0; $i < 3; $i++) {
            $secrets[$i] = $store->issue('user-1', 60);
            $store->extend($secrets[$i], 600);
        }

        $store->revoke($secrets[0]);
        $this->assertNull($store->find($secrets[0]));

        $this->assertNotNull($store->consume($secrets[1]));
        $this->assertNull($store->find($secrets[1]));

        $store->revokeAll('user-1');
        $this->assertNull($store->find($secrets[2]));
    }

    #[DataProvider('invalidLifetimes')]
    public function testAnInvalidExtensionIsRefused(int $ttlSeconds): void
    {
        $store = $this->store();
        $secret = $store->issue('user-1', 600);

        $this->expectException(\InvalidArgumentException::class);

        $store->extend($secret, $ttlSeconds);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidLifetimes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'too long' => [2_147_483_648];
    }

    public function testATokenCanBeExtendedToTheLongestLifetime(): void
    {
        $store = $this->store();
        $extended = $store->extend($store->issue('user-1', 600), 2_147_483_647);

        $this->assertNotNull($extended);
        $this->assertExpiresIn(2_147_483_647, $extended);
    }

    #[DataProvider('malformedSecrets')]
    public function testAMalformedSecretFindsNothing(string $secret): void
    {
        $store = $this->store();
        $store->issue('user-1', 600);

        $store->revoke($secret);

        $this->assertNull($store->find($secret));
        $this->assertNull($store->extend($secret, 600));
        $this->assertNull($store->consume($secret));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedSecrets(): iterable
    {
        $secret = Secret::generate();

        yield 'empty' => [''];
        yield 'short' => [substr($secret, 0, 62)];
        yield 'odd length' => [$secret . 'a'];
        yield 'too long' => [Secret::generate(Secret::MAX_BYTES) . 'ab'];
        yield 'upper case' => [strtoupper($secret)];
        yield 'not hex' => [str_repeat('g', 64)];
        yield 'trailing newline' => [$secret . "\n"];
    }

    public function testAnUnknownSecretFindsNothing(): void
    {
        $store = $this->store();
        $store->issue('user-1', 600);
        $unknown = Secret::generate();

        $store->revoke($unknown);

        $this->assertNull($store->find($unknown));
        $this->assertNull($store->extend($unknown, 600));
        $this->assertNull($store->find($unknown));
        $this->assertNull($store->consume($unknown));
    }

    public function testDataComesBackAsIssued(): void
    {
        $data = [
            'int' => 7,
            'float' => 1.0,
            'text' => 'Привіт / "quoted" <b>',
            'list' => [3, 1, 2],
            'nested' => ['none' => null, 'yes' => true],
            'empty' => [],
        ];
        $store = $this->store();

        $token = $store->find($store->issue('user-1', 600, $data));

        $this->assertNotNull($token);
        $this->assertSame($data, $token->data);
    }

    public function testDataDefaultsToEmpty(): void
    {
        $store = $this->store();

        $this->assertSame([], $store->find($store->issue('user-1', 600))?->data);
    }

    public function testDataIsASnapshotOfTheIssuedJson(): void
    {
        $store = $this->store();
        $object = (object) ['id' => 1];
        $secret = $store->issue('user-1', 600, ['account' => $object]);
        $object->id = 2;

        $this->assertSame(['account' => ['id' => 1]], $store->find($secret)?->data);
        $this->assertSame(['account' => ['id' => 1]], $store->consume($secret)?->data);
    }

    /** @param array<mixed> $data */
    #[DataProvider('invalidIssues')]
    public function testAnInvalidIssueIsRefused(string $subject, int $ttlSeconds, array $data): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store()->issue($subject, $ttlSeconds, $data);
    }

    /** @return iterable<string, array{string, int, array<mixed>}> */
    public static function invalidIssues(): iterable
    {
        yield 'empty subject' => ['', 600, []];
        yield 'zero lifetime' => ['user-1', 0, []];
        yield 'negative lifetime' => ['user-1', -1, []];
        yield 'lifetime too long' => ['user-1', 2_147_483_648, []];
        yield 'data JSON cannot encode' => ['user-1', 600, ['value' => NAN]];
        yield 'invalid UTF-8 in data' => ['user-1', 600, ['value' => "\xB1\x31"]];
        yield 'data nested too deep' => ['user-1', 600, self::nested(513)];
    }

    public function testTheDeepestDataComesBack(): void
    {
        $data = self::nested(512);
        $store = $this->store();
        $secret = $store->issue('user-1', 600, $data);

        $this->assertSame($data, $store->find($secret)?->data);
        $this->assertSame($data, $store->consume($secret)?->data);
    }

    /** @return array<mixed> an array $levels deep, counting itself */
    private static function nested(int $levels): array
    {
        $data = [];
        for ($level = 1; $level < $levels; $level++) {
            $data = [$data];
        }

        return $data;
    }

    public function testTheLongestLifetimeIsAccepted(): void
    {
        $store = $this->store();

        $this->assertNotNull($store->find($store->issue('user-1', 2_147_483_647)));
    }

    public function testRevokingAllRefusesAnEmptySubject(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store()->revokeAll('');
    }

    protected function assertExpiresIn(int $seconds, Token $token, float $delta = 1.0): void
    {
        $left = (float) $token->expiresAt->format('U.u') - (float) $this->now()->format('U.u');

        $this->assertEqualsWithDelta($seconds, $left, $delta);
    }
}
