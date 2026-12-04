<?php

use App\Libraries\Drop;
use App\Libraries\PublicError;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Faucet rules on an in-memory database with a fake sender (no node, no CLI).
 *
 * @internal
 */
final class DropTest extends CIUnitTestCase
{
    private const ERG = 1_000_000_000;
    private const DAY = 86400;
    private const NOW = 1_800_000_000 - 1_800_000_000 % self::DAY + 12 * 3600; // noon UTC

    private array $sent = [];

    private function drop(int $amount = 10_000_000, int $cooldown = self::DAY, int $daily = self::ERG, ?Closure $send = null): Drop
    {
        return new Drop(new PDO('sqlite::memory:'), $amount, $cooldown, $daily, $send ?? function (string $to, int $nano) {
            $this->sent[] = [$to, $nano];
            return str_repeat(dechex(count($this->sent)), 64);
        });
    }

    private function refused(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail('expected a refusal');
        } catch (PublicError $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testPaysAndRecords(): void
    {
        $d = $this->drop();
        $r = $d->claim('9addr1', '1.2.3.4', self::NOW);
        $this->assertSame([['9addr1', 10_000_000]], $this->sent);
        $this->assertSame(10_000_000, $r['amount']);
        $this->assertSame(self::NOW + self::DAY, $r['next']);
        $this->assertSame(10_000_000, $d->givenToday(self::NOW));
        $this->assertSame(['count' => 1, 'total' => 10_000_000], $d->totals());
        $this->assertSame(['at', 'address', 'amount', 'tx'], array_keys($d->recent()[0])); // no IP in public data
    }

    public function testCooldownPerAddressAndPerIp(): void
    {
        $d = $this->drop();
        $d->claim('9addr1', '1.2.3.4', self::NOW);
        $this->refused(fn () => $d->claim('9addr1', '5.6.7.8', self::NOW + 60), 'come back in 23h 59m');
        $this->refused(fn () => $d->claim('9addr2', '1.2.3.4', self::NOW + 3600), 'come back in 23h 0m');
        $this->assertCount(1, $this->sent);
        $d->claim('9addr2', '5.6.7.8', self::NOW + 60); // someone else
        $d->claim('9addr1', '1.2.3.4', self::NOW + self::DAY); // the cooldown is over
        $this->assertCount(3, $this->sent);
    }

    public function testIpv6CountsPerSlash64(): void
    {
        $this->assertSame('2405:4802:80b9:2ff0::/64', Drop::ipKey('2405:4802:80b9:2ff0:c144:468e:9188:cb2e'));
        $this->assertSame('1.2.3.4', Drop::ipKey('1.2.3.4'));
        $d = $this->drop();
        $d->claim('9addr1', '2405:4802:80b9:2ff0:c144:468e:9188:cb2e', self::NOW);
        $this->refused(fn () => $d->claim('9addr2', '2405:4802:80b9:2ff0:157b:d1bf:5aa9:ea97', self::NOW), 'Already claimed');
    }

    public function testDailyBudget(): void
    {
        $late = self::NOW + 11 * 3600; // 23:00 UTC: the whole day's budget is open
        $d = $this->drop(amount: 4 * self::ERG / 10, daily: self::ERG); // 0.4 ERG each, 1 ERG a day: two drops
        $d->claim('9a', '1.1.1.1', $late);
        $d->claim('9b', '1.1.1.2', $late);
        $this->refused(fn () => $d->claim('9c', '1.1.1.3', $late), "Today's drops are all gone");
        $d->claim('9c', '1.1.1.3', $late + 3600); // after 00:00 UTC
        $this->assertCount(3, $this->sent);
    }

    public function testBudgetOpensHourByHour(): void
    {
        $midnight = self::NOW - 12 * 3600;
        $d = $this->drop(amount: self::ERG / 100, daily: 24 * 3 * self::ERG / 100); // 0.01 ERG each, 3 drops per hour
        foreach (['9a', '9b', '9c'] as $i => $a) $d->claim($a, "1.1.1.$i", $midnight + 60);
        $this->refused(fn () => $d->claim('9d', '1.1.1.9', $midnight + 120), "This hour's drops are gone: more at 01:00 UTC");
        $d->claim('9d', '1.1.1.9', $midnight + 3600);
        $this->assertCount(4, $this->sent);
        // nothing claimed until 05:00: the unused hours carry on (6 hours x 3 = 18 drops open)
        $d2 = $this->drop(amount: self::ERG / 100, daily: 24 * 3 * self::ERG / 100);
        for ($i = 0; $i < 18; $i++) $d2->claim("9x$i", "2.2.2.$i", $midnight + 5 * 3600);
        $this->refused(fn () => $d2->claim('9y', '3.3.3.3', $midnight + 5 * 3600), "This hour's drops are gone");
        // a claim bigger than an hour's share still gets through, once
        $this->assertSame(self::ERG, $this->drop(amount: self::ERG, daily: self::ERG)->budgetSoFar($midnight));
    }

    public function testFailedSendRecordsNothing(): void
    {
        $d = $this->drop(send: fn () => throw new \Ergo\WalletError('not enough', \Ergo\WalletError::INSUFFICIENT_INPUTS));
        $this->refused(fn () => $d->claim('9a', '1.1.1.1', self::NOW), 'The faucet is empty');
        $this->assertSame(0, $d->waitFor('9a', '1.1.1.1', self::NOW)); // may try again
        $this->assertSame(['count' => 0, 'total' => 0], $d->totals());
    }

    public function testUnknownSendOutcomeKeepsTheCooldown(): void
    {
        $d = $this->drop(send: fn () => throw new \RuntimeException('node timeout')); // the tx may have gone out
        try { $d->claim('9a', '1.1.1.1', self::NOW); $this->fail('expected the error'); } catch (\RuntimeException) {}
        $this->refused(fn () => $d->claim('9a', '2.2.2.2', self::NOW + 60), 'Already claimed'); // not paid twice
        $this->assertSame(10_000_000, $d->givenToday(self::NOW)); // counts for the budget
        $this->assertSame(['count' => 0, 'total' => 0], $d->totals()); // but is not shown as paid
        $this->assertSame([], $d->recent());
    }

    public function testDailyAndWallets(): void
    {
        $d = $this->drop();
        $d->claim('9a', '1.1.1.1', self::NOW - self::DAY);
        $d->claim('9a', '1.1.1.1', self::NOW);
        $d->claim('9b', '1.1.1.2', self::NOW);
        $days = $d->daily(3, self::NOW);
        $this->assertSame([0, 1, 2], array_column($days, 'count'));
        $this->assertSame(gmdate('Y-m-d', self::NOW), $days[2]['day']);
        $this->assertSame(20_000_000, $days[2]['amount']);
        $this->assertSame(2, $d->wallets());
    }

    public function testLockedIsExclusiveAndReturnsTheResult(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'drop');
        $d = new Drop(new PDO('sqlite::memory:'), 1, 1, 1, fn () => '', $file);
        $held = $d->locked(function () use ($file) {
            $other = fopen($file, 'c'); // what a claim (or ergodrop:split) in another process would try
            return flock($other, LOCK_EX | LOCK_NB);
        });
        $this->assertFalse($held, 'the lock is taken while $fn runs');
        $this->assertSame(42, $d->locked(fn () => 42));
        unlink($file);
    }

    public function testDuration(): void
    {
        $this->assertSame('5m', Drop::duration(300));
        $this->assertSame('1h 0m', Drop::duration(3599));
        $this->assertSame('24h 0m', Drop::duration(self::DAY));
    }

    private function lucky(int $roll, int $daily = self::ERG): Drop
    {
        return new Drop(new PDO('sqlite::memory:'), 10_000_000, self::DAY, $daily, function (string $to, int $nano) {
            $this->sent[] = [$to, $nano];
            return str_repeat('a', 64);
        }, null, Drop::parseBonus('0.05:9, 0.5:1'), fn () => $roll);
    }

    public function testBonusByRoll(): void
    {
        foreach ([0 => 50_000_000, 899 => 50_000_000, 900 => 500_000_000, 999 => 500_000_000, 1000 => 10_000_000, 9999 => 10_000_000] as $roll => $want) {
            $r = $this->lucky($roll)->claim('9addr1', '1.2.3.4', self::NOW);
            $this->assertSame($want, $r['amount'], "roll $roll");
            $this->assertSame($want !== 10_000_000, $r['bonus']);
            $this->assertSame([50_000_000 => 900, 500_000_000 => 100][$want] ?? null, $r['chance']);
        }
    }

    public function testBonusIsPaidOnTopOfTheBudget(): void
    {
        $late = self::NOW + 11 * 3600; // 23:00 UTC: the whole day's budget is open
        $d = $this->lucky(950, 20_000_000); // a 0.5 ERG jackpot, 0.02 ERG a day
        $r = $d->claim('9addr1', '1.1.1.1', $late);
        $this->assertSame(500_000_000, $r['amount']);
        $this->assertSame(500_000_000, end($this->sent)[1]);
        $this->assertSame(10_000_000, $d->givenToday($late)); // only the normal amount counts
        $d->claim('9addr2', '2.2.2.2', $late);
        $this->refused(fn () => $d->claim('9addr3', '3.3.3.3', $late), "Today's drops are all gone"); // the budget still holds for claims
    }

    public function testBonusTheWalletCannotCoverPaysANormalDrop(): void
    {
        $d = new Drop(new PDO('sqlite::memory:'), 10_000_000, self::DAY, self::ERG, function (string $to, int $nano) {
            if ($nano > 300_000_000) throw new \Ergo\WalletError('not enough', \Ergo\WalletError::INSUFFICIENT_INPUTS); // 0.3 ERG left
            $this->sent[] = [$to, $nano];
            return str_repeat('a', 64);
        }, null, Drop::parseBonus('0.5:1'), fn () => 0);
        $r = $d->claim('9addr1', '1.1.1.1', self::NOW);
        $this->assertSame(10_000_000, $r['amount']);
        $this->assertFalse($r['bonus']);
        $this->assertNull($r['chance']);
        $this->assertSame([['9addr1', 10_000_000]], $this->sent);
        $this->assertSame(10_000_000, $d->recent()[0]['amount']); // recorded as what was paid
    }

    public function testBonusMustBeBiggerThanANormalDrop(): void
    {
        foreach (['0.005:10', '0.01:10', '0.05:5, 0.01:1'] as $spec) {
            try {
                new Drop(new PDO('sqlite::memory:'), 10_000_000, self::DAY, self::ERG, fn () => '', null, Drop::parseBonus($spec));
                $this->fail("accepted $spec");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('bigger than DROP_AMOUNT', $e->getMessage());
            }
        }
    }

    public function testLockedRefusesToRunWithoutItsLock(): void
    {
        $d = new Drop(new PDO('sqlite::memory:'), 1, 1, 1, fn () => '', sys_get_temp_dir() . '/no-such-dir-' . uniqid() . '/drops.lock');
        $ran = false;
        try {
            $d->locked(function () use (&$ran) { $ran = true; });
            $this->fail('ran without the lock');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cannot open', $e->getMessage());
        }
        $this->assertFalse($ran);
    }

    public function testParseBonus(): void
    {
        $this->assertSame([[50_000_000, 900], [500_000_000, 100]], Drop::parseBonus(' 0.05:9 , 0.5:1 '));
        $this->assertSame([[1_000_000_000, 50]], Drop::parseBonus('1:0.5'));
        $this->assertSame([], Drop::parseBonus(''));
        foreach (['0.05', 'x:1', '0.1:0', '1:60, 2:50'] as $bad) {
            try { Drop::parseBonus($bad); $this->fail("accepted $bad"); } catch (RuntimeException) { $this->addToAssertionCount(1); }
        }
    }
}
