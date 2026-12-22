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

    public function testIpCountsPerNetwork(): void
    {
        $this->assertSame('2405:4802:80b9:2ff0::/64', Drop::ipKey('2405:4802:80b9:2ff0:c144:468e:9188:cb2e'));
        $this->assertSame('1.2.3.0/24', Drop::ipKey('1.2.3.4'));
        $this->assertSame('1.2.3.0/24', Drop::ipKey('1.2.3.255'));
        $this->assertSame('1.2.4.0/24', Drop::ipKey('1.2.4.1'));
        $d = $this->drop();
        $d->claim('9addr0', '1.2.3.4', self::NOW);
        $this->refused(fn () => $d->claim('9addr3', '1.2.3.99', self::NOW), 'Already claimed');
        $d->claim('9addr4', '1.2.4.4', self::NOW); // next block
        $d = $this->drop();
        $d->claim('9addr1', '2405:4802:80b9:2ff0:c144:468e:9188:cb2e', self::NOW);
        $this->refused(fn () => $d->claim('9addr2', '2405:4802:80b9:2ff0:157b:d1bf:5aa9:ea97', self::NOW), 'Already claimed');
    }

    public function testDailyBudget(): void
    {
        $late = self::NOW + 11 * 3600; // 23:00 UTC
        $d = $this->drop(amount: 4 * self::ERG / 10, daily: self::ERG); // 0.4 ERG each, 1 ERG a day: two drops
        $d->claim('9a', '1.1.1.1', $late);
        $d->claim('9b', '1.1.2.1', $late);
        $this->refused(fn () => $d->claim('9c', '1.1.3.1', $late), "Today's drops are all gone");
        $d->claim('9c', '1.1.3.1', $late + 3600); // after 00:00 UTC
        $this->assertCount(3, $this->sent);
    }

    public function testWholeBudgetOpenAtMidnight(): void
    {
        $midnight = self::NOW - 12 * 3600;
        $d = $this->drop(amount: self::ERG / 100, daily: 3 * self::ERG / 100); // 3 drops a day
        foreach (['9a', '9b', '9c'] as $i => $a) $d->claim($a, "1.1.$i.1", $midnight + 60);
        $this->refused(fn () => $d->claim('9d', '1.1.9.1', $midnight + 120), "Today's drops are all gone");
        $this->assertCount(3, $this->sent);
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

    public function testPayPending(): void
    {
        $down = true;
        $d = $this->drop(send: function (string $to, int $nano) use (&$down) {
            if ($down) throw new \RuntimeException('node 400');
            $this->sent[] = [$to, $nano];
            return str_repeat('b', 64);
        });
        foreach (['9a' => '1.1.1.1', '9b' => '1.1.2.1'] as $a => $ip) {
            try { $d->claim($a, $ip, self::NOW); $this->fail('expected the error'); } catch (\RuntimeException) {}
        }
        try { $d->payPending($d->pending()[0]); $this->fail('expected the error'); } catch (\RuntimeException) {}
        $this->assertCount(2, $d->pending()); // a failed payment stays pending
        $down = false;
        foreach ($d->pending() as $c) $d->payPending($c);
        $this->assertSame([['9a', 10_000_000], ['9b', 10_000_000]], $this->sent);
        $this->assertSame([], $d->pending());
        $this->assertSame(['count' => 2, 'total' => 20_000_000], $d->totals());
        $this->assertSame(self::DAY - 60, $d->waitFor('9a', '9.9.9.9', self::NOW + 60)); // the cooldown runs from the claim
    }

    public function testDailyAndWallets(): void
    {
        $d = $this->drop();
        $d->claim('9a', '1.1.1.1', self::NOW - self::DAY);
        $d->claim('9a', '1.1.1.1', self::NOW);
        $d->claim('9b', '1.1.2.1', self::NOW);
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

    public function testBonusFallsBackWhenTheBudgetCannotHoldIt(): void
    {
        $r = $this->lucky(950, (int) (0.2 * self::ERG))->claim('9addr1', '1.2.3.4', self::NOW); // 0.5 ERG jackpot > 0.2 ERG a day
        $this->assertSame(10_000_000, $r['amount']);
        $this->assertFalse($r['bonus']);
        $this->assertSame(10_000_000, end($this->sent)[1]);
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

    public function testDatacenterIpsGetNoBonus(): void
    {
        $asns = \App\Commands\Datacenters::asns("ASN,Entity\n14061,\"Digitalocean\"\n16509,\"Amazon, Inc.\"\n");
        $this->assertArrayHasKey(14061, $asns);
        $this->assertArrayHasKey(396982, $asns); // EXTRA: Google Cloud
        $tsv = ["1.0.0.0\t1.0.0.255\t13335\tUS\tCLOUDFLARENET", "5.6.0.0\t5.6.255.255\t14061\tUS\tDIGITALOCEAN",
            "2a03:b0c0::\t2a03:b0c0:ffff:ffff:ffff:ffff:ffff:ffff\t14061\tUS\tDIGITALOCEAN", "bad line"];
        $ranges = iterator_to_array(\App\Commands\Datacenters::ranges($tsv, $asns), false);
        $this->assertSame([['5.6.0.0', '5.6.255.255'], ['2a03:b0c0::', '2a03:b0c0:ffff:ffff:ffff:ffff:ffff:ffff']], $ranges);

        $d = $this->lucky(950); // a roll that wins the jackpot
        $this->assertFalse($d->datacenter('5.6.1.2')); // nothing loaded yet
        $this->assertSame(2, $d->loadDatacenters($ranges));
        foreach (['5.6.0.0', '5.6.1.2', '5.6.255.255', '2a03:b0c0:1:2::5'] as $ip) $this->assertTrue($d->datacenter($ip), $ip);
        foreach (['5.5.255.255', '5.7.0.0', '1.0.0.1', '2a03:b0c1::1', '::1', 'junk'] as $ip) $this->assertFalse($d->datacenter($ip), $ip);
        $this->assertFalse($d->claim('9addr1', '5.6.1.2', self::NOW)['bonus']);
        $this->assertSame(10_000_000, end($this->sent)[1]);
        $this->assertTrue($d->claim('9addr2', '8.8.4.4', self::NOW)['bonus']); // home connection: the roll counts
        $this->assertSame(1, $d->loadDatacenters([['9.9.9.0', '9.9.9.255']])); // a reload replaces the old ranges
        $this->assertFalse($d->datacenter('5.6.1.2'));
    }
}
