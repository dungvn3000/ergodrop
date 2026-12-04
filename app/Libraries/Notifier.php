<?php

namespace App\Libraries;

use Ergo\Wallet;

/**
 * Operator e-mail when the faucet wallet runs low, sent by the ergodrop:watch cron. Recipient from .env NOTIFY_EMAIL
 * (unset = off), SMTP from CodeIgniter's email.* settings. NOTIFY_OUTBOX=<file> appends the mails to that file instead
 * of sending them (local development, tests).
 */
final class Notifier
{
    public const REPEAT = 6 * 3600; // while the wallet stays low, mail again at most this often

    public static function enabled(): bool
    {
        return (bool) env('NOTIFY_EMAIL');
    }

    /** Sends a plain-text mail; false (logged) on failure, so the caller retries on its next run. */
    public static function send(string $subject, string $body): bool
    {
        if ($outbox = env('NOTIFY_OUTBOX')) {
            return file_put_contents($outbox, "To: " . env('NOTIFY_EMAIL') . "\nSubject: $subject\n\n$body\n---\n", FILE_APPEND | LOCK_EX) !== false;
        }
        $email = service('email');
        $email->setTo(env('NOTIFY_EMAIL'));
        $email->setSubject($subject);
        $email->setMailType('text');
        $email->setMessage($body);
        if ($email->send(false)) return true;
        log_message('error', 'ergodrop notify: mail not sent: {debug}', ['debug' => $email->printDebugger(['headers'])]);
        return false;
    }

    /**
     * The low-balance mail to send now, or null: when $balance (nanoERG) is under $threshold and none went out within
     * REPEAT. $state['lowAt'] remembers the last one and is cleared once the wallet is refilled.
     */
    public static function lowBalance(int $balance, int $threshold, int $perClaim, string $address, array &$state, int $now): ?array
    {
        if ($balance >= $threshold) {
            unset($state['lowAt']);
            return null;
        }
        if (isset($state['lowAt']) && $now - $state['lowAt'] < self::REPEAT) return null;
        $claims = intdiv(max(0, $balance - Drop::FEE), $perClaim + Drop::FEE);
        $explorer = Drop::network() === 'testnet' ? "https://testnet.ergoplatform.com/en/addresses/$address" : "https://ergexplorer.com/addresses/$address";
        return [
            sprintf('ErgoDrop: faucet low (%s ERG, %d claims left)', Wallet::fromNano((string) $balance), $claims),
            sprintf("The faucet wallet is under %s ERG.\nBalance: %s ERG, enough for %d more claims.\n\nFund it: %s\n%s\n",
                Wallet::fromNano((string) $threshold), Wallet::fromNano((string) $balance), $claims, $address, $explorer),
        ];
    }
}
