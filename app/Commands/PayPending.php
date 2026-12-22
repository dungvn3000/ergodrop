<?php

namespace App\Commands;

use App\Libraries\Drop;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use InvalidArgumentException;
use RuntimeException;

/** Pays the claims left pending by a failed send. Shows them and asks first: one that did go out would be paid twice. */
class PayPending extends BaseCommand
{
    protected $group       = 'ErgoDrop';
    protected $name        = 'ergodrop:pay-pending';
    protected $description = 'Pay the claims whose payment failed (asks first).';
    protected $usage       = 'ergodrop:pay-pending';

    public function run(array $params)
    {
        try {
            $drop = Drop::fromEnv();
            $drop->locked(fn () => $this->pay($drop));
        } catch (RuntimeException|InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            CLI::error('Stopped. Before running it again, check on the explorer that the last claim shown was not paid.');
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function pay(Drop $drop): void
    {
        $claims = $drop->pending();
        if (! $claims) {
            CLI::write('No pending claims.');
            return;
        }
        foreach ($claims as $c) CLI::write(sprintf('#%d  %s UTC  %s  %s ERG', $c['id'], gmdate('Y-m-d H:i:s', (int) $c['at']), $c['address'], Wallet::fromNano((string) $c['amount'])));
        $total = array_sum(array_column($claims, 'amount'));
        CLI::write(sprintf('%d claims, %s ERG + %s ERG fees. Check first that none of them is already paid on chain.',
            count($claims), Wallet::fromNano((string) $total), Wallet::fromNano((string) (count($claims) * Drop::FEE))));
        if (CLI::prompt('Pay them?', ['n', 'y']) !== 'y') {
            CLI::write('Not paid.');
            return;
        }
        foreach ($claims as $c) {
            CLI::write("#{$c['id']} {$c['address']}");
            CLI::write('  tx: ' . $drop->payPending($c));
        }
    }
}
