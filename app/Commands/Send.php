<?php

namespace App\Commands;

use App\Libraries\Drop;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use InvalidArgumentException;
use RuntimeException;

/** Sends ERG out of the faucet wallet (to move funds or empty it). Shows what it will do and asks first. */
class Send extends BaseCommand
{
    protected $group       = 'ErgoDrop';
    protected $name        = 'ergodrop:send';
    protected $description = 'Send ERG from the faucet wallet to an address (asks first).';
    protected $usage       = 'ergodrop:send <address> [<ERG>] [--keep <ERG>] [--dry-run] [--yes]';
    protected $arguments   = [
        'address' => 'Where to send.',
        'ERG'     => 'Amount in ERG (or --keep).',
    ];
    protected $options = [
        '--keep'    => 'Instead of an amount: send everything but this many ERG (--keep 0 empties the wallet).',
        '--dry-run' => 'Build and sign the transaction, do not send it.',
        '--yes'     => 'Do not ask for confirmation.',
    ];

    public function run(array $params)
    {
        try {
            // under the claims' lock: a claim at the same moment would pick a box this spends
            Drop::fromEnv()->locked(fn () => $this->send($params));
        } catch (RuntimeException|InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function send(array $params): void
    {
        $to = $params[0] ?? throw new InvalidArgumentException('usage: php spark ' . $this->usage);
        if (! Wallet::isValidAddress($to, Drop::network())) throw new InvalidArgumentException('not a ' . Drop::network() . " address: $to");
        $address = Drop::address();
        if ($to === $address) throw new InvalidArgumentException('that is the faucet address itself');
        $keep = CLI::getOption('keep');
        if ((($params[1] ?? null) === null) === ($keep === null)) throw new InvalidArgumentException('give an amount in ERG or --keep <ERG>, not both');

        $wallet = Drop::wallet();
        $total = (int) $wallet->balance($address)['nanoErgs'];
        $amount = $keep !== null ? $total - (int) Wallet::toNano((string) $keep) - Drop::FEE : (int) Wallet::toNano((string) $params[1]);
        if ($amount < 1_000_000) throw new RuntimeException('nothing to send (min 0.001 ERG): the faucet has ' . Wallet::fromNano((string) $total) . ' ERG');
        if ($amount + Drop::FEE > $total) {
            throw new RuntimeException(sprintf('the faucet has %s ERG: it cannot pay %s ERG + fee', Wallet::fromNano((string) $total), Wallet::fromNano((string) $amount)));
        }

        $dryRun = (bool) CLI::getOption('dry-run');
        CLI::write(sprintf('Send %s ERG to %s. The faucet keeps %s ERG.',
            Wallet::fromNano((string) $amount), $to, Wallet::fromNano((string) ($total - $amount - Drop::FEE))));
        if (! $dryRun && ! CLI::getOption('yes') && CLI::prompt('Send it?', ['n', 'y']) !== 'y') {
            CLI::write('Not sent.');
            return;
        }
        $r = $wallet->send($to, (string) $amount, fee: (string) Drop::FEE, dryRun: $dryRun);
        CLI::write('tx: ' . $r['txId'] . ($dryRun ? ' (dry run, not sent)' : ''));
    }
}
