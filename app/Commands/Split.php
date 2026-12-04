<?php

namespace App\Commands;

use App\Libraries\Drop;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use RuntimeException;

/**
 * Splits the faucet wallet into equal boxes in one transaction (one fee), so claims coming one after another each spend
 * their own confirmed box instead of chaining on the unconfirmed change of the previous claim. With --if-below it only
 * acts when few boxes can still pay a claim: meant for cron.
 */
class Split extends BaseCommand
{
    protected $group       = 'ErgoDrop';
    protected $name        = 'ergodrop:split';
    protected $description = 'Split the faucet wallet into equal boxes (one transaction, one fee).';
    protected $usage       = 'ergodrop:split [--size <ERG>] [--max-boxes <n>] [--if-below <n>] [--dry-run]';
    protected $options     = [
        '--size'      => 'Box size in ERG (default: 10 claims, 10 x (DROP_AMOUNT + fee)).',
        '--max-boxes' => 'At most this many boxes (default 20). The rest stays as one change box.',
        '--if-below'  => 'Only split when fewer than <n> boxes can pay a claim (for cron).',
        '--dry-run'   => 'Build and sign the transaction, do not send it.',
    ];

    private const MIN_BOX = 1_000_000; // smallest value a box may hold (0.001 ERG)

    public function run(array $params)
    {
        try {
            // under the claims' lock: a claim running at the same moment would pick one of the boxes split spends
            $drop = Drop::fromEnv();
            $drop->locked(fn () => $this->split($drop));
        } catch (RuntimeException|\InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function split(Drop $drop): void
    {
        $claim = $drop->amount + Drop::FEE;
        $size = (int) Wallet::toNano((string) (CLI::getOption('size') ?? Wallet::fromNano((string) (10 * $claim))));
        if ($size < $claim) throw new \InvalidArgumentException('--size must pay at least one claim (' . Wallet::fromNano((string) $claim) . ' ERG)');
        $maxBoxes = (int) (CLI::getOption('max-boxes') ?? 20);

        $wallet = Drop::wallet();
        $address = Drop::address();
        $boxes = array_values(array_filter($wallet->boxes($address), fn ($b) => empty($b['assets']))); // tokens stay where they are

        $ready = count(array_filter($boxes, fn ($b) => (int) $b['value'] >= $claim));
        $ifBelow = CLI::getOption('if-below');
        if ($ifBelow !== null && $ready >= (int) $ifBelow) {
            CLI::write("$ready boxes can pay a claim (>= $ifBelow): nothing to do.");
            return;
        }

        $total = array_sum(array_map(fn ($b) => (int) $b['value'], $boxes));
        $count = min($maxBoxes, intdiv(max($total - Drop::FEE, 0), $size));
        // what is left becomes the change box: it must be 0 or a valid box
        while ($count > 0 && ($rest = $total - Drop::FEE - $count * $size) > 0 && $rest < self::MIN_BOX) $count--;
        if ($count < 2) {
            throw new RuntimeException(sprintf('Not enough funds to split: %s ERG in %d boxes, need 2 x %s ERG + fee.',
                Wallet::fromNano((string) $total), count($boxes), Wallet::fromNano((string) $size)));
        }

        $r = $wallet->send(null, null, dryRun: (bool) CLI::getOption('dry-run'),
            inputs: array_column($boxes, 'boxId'),
            outs: array_fill(0, $count, [$address, (string) $size]));

        CLI::write(sprintf('%s %d boxes of %s ERG from %d boxes (%s ERG).', CLI::getOption('dry-run') ? 'Would split into' : 'Split into',
            $count, Wallet::fromNano((string) $size), count($boxes), Wallet::fromNano((string) $total)));
        CLI::write('tx: ' . $r['txId'] . (CLI::getOption('dry-run') ? ' (dry run, not sent)' : ''));
    }
}
