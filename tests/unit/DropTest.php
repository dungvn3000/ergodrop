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
        $d = $this->drop(amount: 4 * self::ERG / 10, daily: self::ERG); // 0.4 ERG each, 1 ERG a day: two drops
        $d->claim('9a', '1.1.1.1', self::NOW);
        $d->claim('9b', '1.1.1.2', self::NOW);
        $this->refused(fn () => $d->claim('9c', '1.1.1.3', self::NOW), "Today's drops are all gone");
        $d->claim('9c', '1.1.1.3', self::NOW + self::DAY / 2); // after 00:00 UTC
        $this->assertCount(3, $this->sent);
    }

    public function testFailedSendRecordsNothing(): void
    {
        $d = $this->drop(send: fn () => throw new \Ergo\WalletError('not enough', \Ergo\WalletError::INSUFFICIENT_INPUTS));
        $this->refused(fn () => $d->claim('9a', '1.1.1.1', self::NOW), 'The faucet is empty');
        $this->assertSame(0, $d->waitFor('9a', '1.1.1.1', self::NOW)); // may try again
        $this->assertSame(['count' => 0, 'total' => 0], $d->totals());
    }

    public function testDuration(): void
    {
        $this->assertSame('5m', Drop::duration(300));
        $this->assertSame('1h 0m', Drop::duration(3599));
        $this->assertSame('24h 0m', Drop::duration(self::DAY));
    }
}
