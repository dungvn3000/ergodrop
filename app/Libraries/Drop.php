<?php

namespace App\Libraries;

use Closure;
use Ergo\Wallet;
use PDO;
use RuntimeException;

/**
 * The faucet: one claim (a fixed ERG amount, now and then a rare bonus) per address and per IP within the cooldown, under a daily budget.
 * Claims live in SQLite. The check, the send and the insert run under one file lock, so two requests can neither both
 * pass the check nor spend the same wallet box.
 */
final class Drop
{
    public const FEE = 1_100_000;
    public const PENDING = 'pending'; // tx of a claim being paid, or whose payment failed with an unknown outcome

    /** @param Closure(string $to, int $nano): string $send pays and returns the tx id */
    public function __construct(
        private readonly PDO $db,
        public readonly int $amount,       // nanoERG per claim
        public readonly int $cooldown,     // seconds
        public readonly int $dailyLimit,   // nanoERG per UTC day
        private readonly Closure $send,
        private readonly ?string $lockFile = null,
        public readonly array $bonus = [],  // [[nanoERG, chance in 1/10000]]: rare bigger drops, else $amount
        private readonly ?Closure $roll = null, // tests: returns 0..9999 instead of random_int
    ) {
        foreach ($bonus as [$nano]) {
            if ($nano <= $amount) throw new RuntimeException('DROP_BONUS: every bonus must be bigger than DROP_AMOUNT');
        }
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE IF NOT EXISTS claims (at INTEGER NOT NULL, address TEXT NOT NULL, ip TEXT NOT NULL, amount INTEGER NOT NULL, tx TEXT NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS claims_at ON claims (at)');
        // IP ranges of hosting/VPN networks (php spark ergodrop:datacenters), as 16-byte keys: see ipBin()
        $db->exec('CREATE TABLE IF NOT EXISTS datacenters (start BLOB PRIMARY KEY, end BLOB NOT NULL) WITHOUT ROWID');
    }

    /** The faucet of .env, paying from the drop wallet. */
    public static function fromEnv(): self
    {
        $file = env('DROP_DB') ?: WRITEPATH . 'drops.sqlite';
        return new self(
            new PDO('sqlite:' . $file),
            (int) Wallet::toNano((string) env('DROP_AMOUNT', '0.01')),
            (int) round((float) env('DROP_COOLDOWN_HOURS', 24) * 3600),
            (int) Wallet::toNano((string) env('DROP_DAILY_LIMIT', '1')),
            fn (string $to, int $nano) => self::wallet()->send($to, (string) $nano, fee: (string) self::FEE)['txId'],
            $file . '.lock',
            self::parseBonus((string) env('DROP_BONUS', '')),
        );
    }

    /** "0.05:9, 0.5:1" (ERG:percent) -> [[50000000, 900], [500000000, 100]]. */
    public static function parseBonus(string $spec): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $spec))) as $part) {
            [$erg, $pct] = array_map('trim', explode(':', $part) + [1 => '']);
            if (! is_numeric($erg) || ! is_numeric($pct) || $pct <= 0) throw new RuntimeException("DROP_BONUS: bad entry \"$part\" (want ERG:percent)");
            $out[] = [(int) Wallet::toNano($erg), (int) round($pct * 100)];
        }
        if (array_sum(array_column($out, 1)) > 10000) throw new RuntimeException('DROP_BONUS: chances add up to more than 100%');
        return $out;
    }

    /**
     * Pays $address unless it (or $ip) claimed within the cooldown or today's budget is spent.
     * Returns ['txId', 'amount' (nanoERG), 'bonus' (a rare bigger drop), 'chance' (its odds in 1/10000, else null), 'next' (unix time of the next allowed claim)].
     */
    public function claim(string $address, string $ip, ?int $now = null): array
    {
        $now ??= time();
        return $this->locked(function () use ($address, $ip, $now) {
            if ($wait = $this->waitFor($address, $ip, $now)) {
                throw new PublicError('Already claimed: come back in ' . self::duration($wait));
            }
            // a bot runs from servers and VPNs: from there, a normal drop only, never a bonus
            $amount = $this->datacenter($ip) ? $this->amount : $this->pick($now);
            $given = $this->givenToday($now) + $amount;
            if ($given > $this->dailyLimit) {
                throw new PublicError("Today's drops are all gone: come back after 00:00 UTC");
            }
            // recorded before paying: a send that fails after the tx went out (timeout, crash) or a failed update
            // still counts for the cooldown and the budget, so a retry cannot be paid twice
            $this->db->prepare('INSERT INTO claims (at, address, ip, amount, tx) VALUES (?, ?, ?, ?, ?)')
                ->execute([$now, $address, self::ipKey($ip), $amount, self::PENDING]);
            $id = (int) $this->db->lastInsertId();
            try {
                try {
                    $tx = ($this->send)($address, $amount);
                } catch (\Ergo\WalletError $e) {
                    // a bonus the wallet cannot cover: nothing was sent, pay a normal drop instead
                    if ($amount === $this->amount || $e->reason !== \Ergo\WalletError::INSUFFICIENT_INPUTS) throw $e;
                    $amount = $this->amount;
                    $this->db->prepare('UPDATE claims SET amount = ? WHERE rowid = ?')->execute([$amount, $id]);
                    $tx = ($this->send)($address, $amount);
                }
            } catch (\Ergo\WalletError $e) {
                // nothing was sent: forget the claim so the user may try again
                if ($e->reason === \Ergo\WalletError::INSUFFICIENT_INPUTS) {
                    $this->db->prepare('DELETE FROM claims WHERE rowid = ?')->execute([$id]);
                    throw new PublicError('The faucet is empty right now, please come back later');
                }
                throw $e; // outcome unknown: the row stays pending (check the explorer, see the log)
            }
            $this->db->prepare('UPDATE claims SET tx = ? WHERE rowid = ?')->execute([$tx, $id]);
            $bonus = $amount !== $this->amount;
            return ['txId' => $tx, 'amount' => $amount, 'bonus' => $bonus, 'chance' => $bonus ? array_column($this->bonus, 1, 0)[$amount] : null, 'next' => $now + $this->cooldown];
        });
    }

    /** Claims recorded but not known to be paid, oldest first. Call it inside locked(): a claim being paid right now is pending too. */
    public function pending(): array
    {
        return $this->db->query("SELECT rowid AS id, at, address, amount FROM claims WHERE tx = '" . self::PENDING . "' ORDER BY at, rowid")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Pays a row of pending(), inside the same locked(). Its time stays, so the cooldown does not start over. Returns the tx id. */
    public function payPending(array $claim): string
    {
        $tx = ($this->send)($claim['address'], (int) $claim['amount']);
        $this->db->prepare('UPDATE claims SET tx = ? WHERE rowid = ?')->execute([$tx, $claim['id']]);
        return $tx;
    }

    /** This claim's amount: a bonus by its chance, if today's budget still holds it; else $amount. */
    private function pick(int $now): int
    {
        $r = $this->roll ? ($this->roll)() : random_int(0, 9999);
        foreach ($this->bonus as [$nano, $chance]) {
            if (($r -= $chance) < 0) {
                return $this->givenToday($now) + $nano <= $this->dailyLimit ? $nano : $this->amount;
            }
        }
        return $this->amount;
    }

    /**
     * Runs $fn under the faucet's file lock: every transaction from the drop wallet (claims, ergodrop:split) goes
     * through it, so two of them never pick the same box.
     */
    public function locked(callable $fn): mixed
    {
        // never run unlocked: a lock file we cannot open (e.g. created by root) is an error, not a skipped lock
        $lock = $this->lockFile ? (@fopen($this->lockFile, 'c') ?: throw new RuntimeException('cannot open ' . $this->lockFile)) : null;
        if ($lock && ! flock($lock, LOCK_EX)) throw new RuntimeException('cannot lock ' . $this->lockFile);
        try {
            return $fn();
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** Whether $ip is in a hosting/VPN network (false until ergodrop:datacenters loaded the ranges). */
    public function datacenter(string $ip): bool
    {
        if (($key = self::ipBin($ip)) === null) return false;
        $q = $this->db->prepare('SELECT end FROM datacenters WHERE start <= ? ORDER BY start DESC LIMIT 1');
        $q->bindValue(1, $key, PDO::PARAM_LOB);
        $q->execute();
        $end = $q->fetchColumn();
        return $end !== false && strcmp($end, $key) >= 0;
    }

    /** Replaces the datacenter ranges with $ranges ([[first IP, last IP], ...]), in one transaction. Returns how many. */
    public function loadDatacenters(iterable $ranges): int
    {
        $this->db->beginTransaction();
        try {
            $this->db->exec('DELETE FROM datacenters');
            $q = $this->db->prepare('INSERT OR REPLACE INTO datacenters (start, end) VALUES (?, ?)');
            $n = 0;
            foreach ($ranges as [$from, $to]) {
                $a = self::ipBin($from) ?? throw new RuntimeException("bad IP: $from");
                $b = self::ipBin($to) ?? throw new RuntimeException("bad IP: $to");
                $q->bindValue(1, $a, PDO::PARAM_LOB);
                $q->bindValue(2, $b, PDO::PARAM_LOB);
                $q->execute();
                $n++;
            }
            $this->db->commit();
            return $n;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** An IP as 16 bytes that sort in address order: IPv6 as is, IPv4 mapped (::ffff:a.b.c.d); null if not an IP. */
    private static function ipBin(string $ip): ?string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return null;
        return strlen($bin) === 4 ? str_repeat("\0", 10) . "\xff\xff" . $bin : $bin;
    }

    /** Seconds until $address and $ip may claim again (0 = now). */
    public function waitFor(string $address, string $ip, ?int $now = null): int
    {
        $now ??= time();
        $q = $this->db->prepare('SELECT MAX(at) FROM claims WHERE (address = ? OR ip = ?) AND at > ?');
        $q->execute([$address, self::ipKey($ip), $now - $this->cooldown]);
        $last = $q->fetchColumn();
        return $last ? (int) $last + $this->cooldown - $now : 0;
    }

    /** nanoERG paid since 00:00 UTC (pending claims included). */
    public function givenToday(?int $now = null): int
    {
        $q = $this->db->prepare('SELECT COALESCE(SUM(amount), 0) FROM claims WHERE at >= ?');
        $q->execute([intdiv($now ?? time(), 86400) * 86400]);
        return (int) $q->fetchColumn();
    }

    /** The newest paid claims, public fields only (no IP). */
    public function recent(int $n = 10): array
    {
        $q = $this->db->prepare("SELECT at, address, amount, tx FROM claims WHERE tx != '" . self::PENDING . "' ORDER BY at DESC, rowid DESC LIMIT ?");
        $q->execute([$n]);
        return array_map(fn ($r) => ['at' => (int) $r['at'], 'address' => $r['address'], 'amount' => (int) $r['amount'], 'tx' => $r['tx']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** ['count', 'total' nanoERG] of every paid claim. */
    public function totals(): array
    {
        $r = $this->db->query("SELECT COUNT(*) c, COALESCE(SUM(amount), 0) t FROM claims WHERE tx != '" . self::PENDING . "'")->fetch(PDO::FETCH_ASSOC);
        return ['count' => (int) $r['c'], 'total' => (int) $r['t']];
    }

    /** Distinct wallets ever paid. */
    public function wallets(): int
    {
        return (int) $this->db->query("SELECT COUNT(DISTINCT address) FROM claims WHERE tx != '" . self::PENDING . "'")->fetchColumn();
    }

    /** Paid claims per UTC day for the last $days days, oldest first, days without claims included: [['day', 'count', 'amount']]. */
    public function daily(int $days = 30, ?int $now = null): array
    {
        $today = intdiv($now ?? time(), 86400);
        $q = $this->db->prepare("SELECT at / 86400 d, COUNT(*) c, SUM(amount) a FROM claims WHERE at >= ? AND tx != '" . self::PENDING . "' GROUP BY d");
        $q->execute([($today - $days + 1) * 86400]);
        $rows = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'd');
        $out = [];
        for ($d = $today - $days + 1; $d <= $today; $d++) {
            $out[] = ['day' => gmdate('Y-m-d', $d * 86400), 'count' => (int) ($rows[$d]['c'] ?? 0), 'amount' => (int) ($rows[$d]['a'] ?? 0)];
        }
        return $out;
    }

    /**
     * The network a cooldown applies to: IPv4 by its /24, so a bot cannot just hop to the next address of its block;
     * IPv6 by its /64 (one home or phone gets a whole /64 to rotate in).
     */
    public static function ipKey(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return $ip;
        if (strlen($bin) === 4) return inet_ntop(substr($bin, 0, 3) . "\0") . '/24';
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    public static function duration(int $s): string
    {
        $h = intdiv($s, 3600);
        $m = (int) ceil(($s % 3600) / 60);
        if ($m === 60) { $h++; $m = 0; }
        return $h ? "{$h}h {$m}m" : "{$m}m";
    }

    // ---- the drop wallet and settings from .env

    public static function wallet(): Wallet
    {
        static $wallet; // one per process: its node client keeps the connection alive
        return $wallet ??= new Wallet(
            env('ERGO_CLI') ?: ROOTPATH . 'vendor/dungvn3000/ergo_php/ergo-wallet.mjs',
            trim((string) env('DROP_MNEMONIC'), " \"'") ?: throw new RuntimeException('DROP_MNEMONIC is not set'),
            self::network(),
            env('NODE_BIN', 'node'),
            env('ERGO_NODE_URL') ?: null,
        );
    }

    /** Drop wallet address (index 0), cached: deriving it spawns the CLI. */
    public static function address(): string
    {
        $key = 'ergodrop_wallet_' . hash('sha256', env('DROP_MNEMONIC') . self::network());
        return cache()->remember($key, 30 * 86400, fn () => self::wallet()->addresses()[0]['address']);
    }

    public static function network(): string
    {
        return env('ERGO_NETWORK', 'mainnet');
    }
}
