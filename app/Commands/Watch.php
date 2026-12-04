<?php

namespace App\Commands;

use App\Libraries\Drop;
use App\Libraries\Notifier;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use RuntimeException;

/** Cron (every 10 minutes): mails NOTIFY_EMAIL when the faucet wallet drops under DROP_LOW_BALANCE. */
class Watch extends BaseCommand
{
    protected $group       = 'ErgoDrop';
    protected $name        = 'ergodrop:watch';
    protected $description = 'Mail the operator when the faucet wallet runs low (cron).';

    public function run(array $params)
    {
        if (! Notifier::enabled()) {
            CLI::write('NOTIFY_EMAIL is not set: nothing to do.');
            return EXIT_SUCCESS;
        }
        try {
            $drop = Drop::fromEnv();
            $address = Drop::address();
            // unspent boxes as the mempool sees them, like the page: pending claims are already taken out
            $balance = array_sum(array_map(fn ($b) => (int) $b['value'], Drop::wallet()->boxes($address)));
            // default: less than one day of drops left
            $threshold = (int) Wallet::toNano((string) env('DROP_LOW_BALANCE', Wallet::fromNano((string) $drop->dailyLimit)));
            $file = WRITEPATH . 'notify.json';
            $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
            $mail = Notifier::lowBalance($balance, $threshold, $drop->amount, $address, $state, time());
            if (! $mail) CLI::write(sprintf("Balance %s ERG (alert under %s ERG): no mail.", Wallet::fromNano((string) $balance), Wallet::fromNano((string) $threshold)));
            if ($mail && Notifier::send(...$mail)) {
                $state['lowAt'] = time();
                CLI::write('Mailed: ' . $mail[0]);
            }
            file_put_contents($file, json_encode($state), LOCK_EX);
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }
}
