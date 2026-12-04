<?php

namespace App\Commands;

use App\Libraries\Drop;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use RuntimeException;

/** Shows the drop wallet (address to fund it, balance) and the faucet's settings and numbers. */
class DropInfo extends BaseCommand
{
    protected $group       = 'ErgoDrop';
    protected $name        = 'ergodrop:info';
    protected $description = 'Show the drop wallet address, balance and faucet numbers.';

    public function run(array $params)
    {
        try {
            $drop = Drop::fromEnv();
            $address = Drop::address();
            $b = Drop::wallet()->balance($address);
            $erg = fn (int|string $n) => Wallet::fromNano((string) $n) . ' ERG';
            CLI::write('Network:   ' . Drop::network());
            CLI::write('Address:   ' . CLI::color($address, 'green'));
            CLI::write('Balance:   ' . $erg($b['nanoErgs']) . ($b['unconfirmed']['nanoErgs'] ? ' (pending ' . $erg($b['unconfirmed']['nanoErgs']) . ')' : ''));
            $claims = intdiv(max(0, (int) $b['nanoErgs'] - Drop::FEE), $drop->amount + Drop::FEE);
            CLI::write('Per claim: ' . $erg($drop->amount) . " + fee ($claims claims left in the wallet)");
            CLI::write('Cooldown:  ' . Drop::duration($drop->cooldown) . ' per address and per IP');
            $today = $drop->daily(1)[0];
            CLI::write('Today:     ' . $erg($today['amount']) . ' paid in ' . $today['count'] . ' claim(s); budget used ' . $erg($drop->givenToday()) . ' of ' . $erg($drop->dailyLimit) . ' (bonuses on top)');
            $t = $drop->totals();
            CLI::write('All time:  ' . $t['count'] . ' claims, ' . $erg($t['total']));
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }
}
