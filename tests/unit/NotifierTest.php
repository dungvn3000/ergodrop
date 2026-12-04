<?php

use App\Libraries\Notifier;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class NotifierTest extends CIUnitTestCase
{
    private const ERG = 1_000_000_000;

    public function testLowBalanceMailsThenWaitsThenResetsOnRefill(): void
    {
        $state = [];
        $low = function (int $balance, int $now) use (&$state) { return Notifier::lowBalance($balance, self::ERG, 10_000_000, '9addr', $state, $now); };
        $this->assertNull($low(2 * self::ERG, 1000)); // enough
        $mail = $low(self::ERG / 2, 1000);
        $this->assertStringContainsString('0.5 ERG', $mail[0]);
        $this->assertStringContainsString('9addr', $mail[1]);
        $state['lowAt'] = 1000; // sent
        $this->assertNull($low(self::ERG / 2, 1000 + 3600)); // not again within 6 hours
        $this->assertNotNull($low(self::ERG / 2, 1000 + Notifier::REPEAT)); // still low 6 hours later
        $this->assertNull($low(2 * self::ERG, 1000 + Notifier::REPEAT)); // refilled
        $this->assertArrayNotHasKey('lowAt', $state);
    }
}
