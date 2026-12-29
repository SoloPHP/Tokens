<?php

declare(strict_types=1);

namespace Solo\Tokens\Tests\Unit;

use Psr\Clock\ClockInterface;
use Solo\Tokens\InMemoryTokenStore;
use Solo\Tokens\Tests\Support\FrozenClock;
use Solo\Tokens\Tests\TokenStoreContract;
use Solo\Tokens\TokenStore;

final class InMemoryTokenStoreTest extends TokenStoreContract
{
    private FrozenClock $clock;
    private InMemoryTokenStore $store;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
        $this->store = new InMemoryTokenStore($this->clock);
    }

    protected function store(): TokenStore
    {
        return $this->store;
    }

    protected function elapse(int $seconds): void
    {
        $this->clock->advance($seconds);
    }

    protected function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function testTheLifetimeEndsExactlyOnTheClock(): void
    {
        $secret = $this->store->issue('user-1', 60);
        $token = $this->store->find($secret);

        $this->assertNotNull($token);
        $this->assertEquals(new \DateTimeImmutable('2026-01-01 00:01:00'), $token->expiresAt);

        $this->clock->advanceMicroseconds(59_999_999);
        $this->assertNotNull($this->store->find($secret));

        $this->clock->advanceMicroseconds(1);
        $this->assertNull($this->store->find($secret));
    }

    public function testALifetimeAcrossADaylightSavingChangeIsElapsedTime(): void
    {
        $clock = new FrozenClock(new \DateTimeImmutable('2026-03-28 12:00:00', new \DateTimeZone('Europe/Kyiv')));
        $store = new InMemoryTokenStore($clock);

        $secret = $store->issue('user-1', 86_400);
        $token = $store->find($secret);

        $this->assertNotNull($token);
        $this->assertSame(86_400, $token->expiresAt->getTimestamp() - $clock->now()->getTimestamp());
        $this->assertSame('Europe/Kyiv', $token->expiresAt->getTimezone()->getName());

        $clock->advance(86_399);
        $this->assertNotNull($store->find($secret));
        $clock->advance(1);
        $this->assertNull($store->find($secret));
    }

    public function testTheRepeatedHourPreservesElapsedSecondsAndMicroseconds(): void
    {
        $start = new \DateTimeImmutable('2026-10-25 02:30:00.123456', new \DateTimeZone('Europe/Kyiv'));
        $store = new InMemoryTokenStore(new FrozenClock($start));

        $token = $store->find($store->issue('user-1', 7200));

        $this->assertNotNull($token);
        $this->assertSame(7200, $token->expiresAt->getTimestamp() - $start->getTimestamp());
        $this->assertSame('123456', $token->expiresAt->format('u'));
    }

    private static function suspendingClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                if (\Fiber::getCurrent() !== null) {
                    \Fiber::suspend();
                }

                return new \DateTimeImmutable();
            }
        };
    }

    public function testAClockThatSuspendsCannotLetTwoConsumersTakeOneToken(): void
    {
        $store = new InMemoryTokenStore(self::suspendingClock());
        $secret = $store->issue('user-1', 60);
        $consumer = new \Fiber(static fn() => $store->consume($secret));

        $consumer->start();
        $this->assertNotNull($store->consume($secret));
        $consumer->resume();

        $this->assertNull($consumer->getReturn());
    }

    public function testAClockThatYieldsCannotLetAnExtensionReviveARevokedToken(): void
    {
        $store = new InMemoryTokenStore(self::suspendingClock());
        $secret = $store->issue('user-1', 60);
        $extension = new \Fiber(static fn() => $store->extend($secret, 600));

        $extension->start();
        $store->revokeAll('user-1');
        $extension->resume();

        $this->assertNull($extension->getReturn());
        $this->assertNull($store->find($secret));
    }

    public function testRevokingDuringExpiryCalculationCannotRestoreTheToken(): void
    {
        // A PSR-20 clock can return a DateTimeImmutable subclass with a user-defined add().
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new class ('2026-01-01 00:00:00 UTC') extends \DateTimeImmutable {
                    #[\Override]
                    public function add(\DateInterval $interval): static
                    {
                        if (\Fiber::getCurrent() !== null) {
                            \Fiber::suspend();
                        }

                        return parent::add($interval);
                    }
                };
            }
        };
        $store = new InMemoryTokenStore($clock);
        $secret = $store->issue('user-1', 60);
        $extension = new \Fiber(static fn() => $store->extend($secret, 600));

        $extension->start();
        $store->revokeAll('user-1');
        $this->assertNull($store->find($secret));
        while ($extension->isSuspended()) {
            $extension->resume();
        }

        $this->assertNull($store->find($secret));
    }

    public function testPurgingRemovesOnlyExpiredTokens(): void
    {
        $this->store->issue('user-1', 10);
        $this->store->issue('user-2', 10);
        $kept = $this->store->issue('user-3', 60);
        $this->clock->advance(10);

        $this->assertSame(2, $this->store->purgeExpired());
        $this->assertSame(0, $this->store->purgeExpired());
        $this->assertNotNull($this->store->find($kept));
    }

    public function testIssuingSweepsExpiredTokensPeriodically(): void
    {
        for ($i = 0; $i < 99; $i++) {
            $this->store->issue("user-{$i}", 1);
        }
        $this->clock->advance(1);

        $this->store->issue('fresh', 60);

        $this->assertSame(0, $this->store->purgeExpired());
    }

    public function testStoresDoNotShareTokens(): void
    {
        $secret = $this->store->issue('user-1', 60);

        $this->assertNull((new InMemoryTokenStore($this->clock))->find($secret));
    }

    public function testTheSystemClockIsTheDefault(): void
    {
        $store = new InMemoryTokenStore();
        $before = new \DateTimeImmutable();

        $token = $store->find($store->issue('user-1', 60));

        $this->assertNotNull($token);
        $this->assertGreaterThanOrEqual($before->modify('+60 seconds'), $token->expiresAt);
        $this->assertLessThanOrEqual((new \DateTimeImmutable())->modify('+60 seconds'), $token->expiresAt);
    }
}
