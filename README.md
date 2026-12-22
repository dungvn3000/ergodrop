# ErgoDrop

[![ErgoDrop: free ERG faucet](public/img/og-banner.jpg)](https://ergodrop.org)

A free ERG faucet for the [Ergo](https://ergoplatform.org) blockchain, in the same retro pixel style as
[ErgoFlip](https://ergoflip.app). Visitors paste a wallet address (or take it from Nautilus), pass a Cloudflare
Turnstile check, and the faucet sends a small amount of ERG in one transaction. Now and then a drop is a lucky one,
with Ergo coins raining over the result.

Pages: the faucet, **Stats** (totals and the last 30 days), **Ecosystem** (community projects to try with the ERG) and
**About** (how it works, lucky drop odds, the donation address).

Live at **https://ergodrop.org**.

## Rules

- **One claim per address and per network** within the cooldown (`DROP_COOLDOWN_HOURS`, 24 by default): IPv4 counts
  per `/24`, so a bot cannot just hop to the next address of its block, and IPv6 per `/64`, since one home or phone
  gets a whole /64 to rotate in. People behind the same /24 (an office, a carrier's NAT) share one claim a day.
- **A daily budget** (`DROP_DAILY_LIMIT` ERG per UTC day), all of it open from 00:00 UTC: once the day is spent,
  "come back tomorrow". Lucky drops count against it like any drop.
- **No lucky drops from servers or VPNs**: a claim from a hosting/VPN network gets a normal drop. The ranges come from
  `php spark ergodrop:datacenters` (weekly cron) and are checked locally: no visitor IP leaves the server.
- **Wallet addresses only** (P2PK). Contract addresses and the faucet's own address are refused.
- **Cloudflare Turnstile** on every claim, checked on the server (`siteverify`): each token is valid once, and must
  be solved on this site (hostname of `app.baseURL`) for the `claim` action.
- **Rate limit per network** (/24, /64) on the API (`THROTTLE_CLAIM_PER_MIN`, 5 by default).
- The check, the send and the record run under one file lock (shared with `ergodrop:split` and `ergodrop:send`), so
  two transactions can neither both pass the cooldown nor spend the same wallet box.
- A claim is recorded before it is paid. If the wallet cannot cover it, nothing was sent: the record is dropped and
  the visitor may try again. If the outcome is unknown (node timeout), the record stays `pending` and keeps the
  cooldown, so a retry is never paid twice.
- **Browser side**: CSRF token on `/api/claim`, a Content-Security-Policy (own scripts and Turnstile only, no framing),
  `nosniff` and `X-Frame-Options`.

Claims are kept in SQLite (`writable/drops.sqlite`). The page only shows public data (time, address, amount, tx):
IPs never leave the server.

## Stack

CodeIgniter 4 (PHP 8.5), [ergo_php](https://github.com/dungvn3000/ergo_php) for the wallet (Fleet SDK CLI + node
client), Alpine.js, Tailwind CSS + daisyUI (retro theme). Every asset is self-hosted (`npm run build`), except the
Turnstile widget, which must load from Cloudflare.

## Setup

```bash
composer install            # also installs ergo_php's CLI (npm ci in vendor/dungvn3000/ergo_php)
cp env .env                 # then fill in the ERGODROP section
php spark ergodrop:info     # the drop wallet address: send it the ERG to give away
```

`.env`:

```ini
CI_ENVIRONMENT = production
app.baseURL = 'https://your-domain/'
DROP_MNEMONIC = '<12-24 words>'       # a wallet used for nothing else
ERGO_NETWORK = mainnet
ERGO_NODE_URL = https://node1.example,https://node2.example
DROP_AMOUNT = 0.01
DROP_COOLDOWN_HOURS = 24
DROP_DAILY_LIMIT = 1
DROP_BONUS = '0.05:8, 0.1:1.5, 0.5:0.5'   # optional: lucky drops
NOTIFY_EMAIL = you@example.com          # optional: low balance mail (+ email.* SMTP, see env)
TURNSTILE_SITE_KEY = 0x...            # dash.cloudflare.com > Turnstile > add the domain
TURNSTILE_SECRET = 0x...
```

Outside production, missing Turnstile keys fall back to Cloudflare's test keys, which always pass.

Behind Cloudflare, the server must see the visitor's real IP (the cooldown and rate limit depend on it): for example
Caddy with `trusted_proxies` for Cloudflare's ranges and `client_ip_headers CF-Connecting-IP`, as ErgoFlip does.

Only `writable/` needs to be writable by the web server user (the database, cache, logs and the lock file). Run
spark commands as that user too (`runuser -u www-data -- php spark ...`): a lock file created by root would make
claims fail.

Cron (`/etc/cron.d/ergodrop`, user `www-data`):

```
*/10 * * * * www-data cd /path && php spark ergodrop:watch >> writable/logs/watch.log 2>&1
*/10 * * * * www-data cd /path && php spark ergodrop:split --if-below 5 >> writable/logs/split.log 2>&1
17 4 * * 1   www-data cd /path && php spark ergodrop:datacenters >> writable/logs/datacenters.log 2>&1
```

Local preview: `php spark serve` (static files need CodeIgniter's router; plain `php -S` with `public/index.php` does
not serve the CSS).

## Lucky drops

Set `DROP_BONUS = '0.05:8, 0.1:1.5, 0.5:0.5'` (ERG:percent) and 8% of claims get 0.05 ERG, 1.5% get 0.1, 0.5% get 0.5
(the jackpot), the rest `DROP_AMOUNT`. Unset, every drop is `DROP_AMOUNT`.

- The server rolls `random_int` at claim time: nothing the visitor sends changes the odds.
- A bonus counts against the daily budget like any drop. If what is left of today's budget cannot hold it, the claim
  is paid as a normal drop, and shown as one: the visitor never hears of the bonus they missed.
- A jackpot uses that much of the day's budget, leaving fewer drops for the rest of the day.
- If the wallet cannot cover a bonus, the claim is paid as a normal drop.
- Every tier must be bigger than `DROP_AMOUNT` and the chances may not add up to more than 100%, or the app refuses
  to serve (the error is in the log).
- On the page: the odds under the title and on About, a LUCKY DROP! / JACKPOT! dialog with its own sound and a rain
  of coins, and 1 to 3 Ergo coins next to lucky drops in the recent list.

## Commands

- `php spark ergodrop:info`: drop wallet address, balance, how many claims it can still pay, today's total and
  all-time numbers.
- `php spark ergodrop:send <address> <ERG>` (or `--keep <ERG>`): move ERG out of the faucet wallet. Shows what it
  will do and asks first; `--dry-run` signs without sending.
- `php spark ergodrop:pay-pending`: pay the claims whose payment failed. Lists them and asks first: check on the
  explorer that none of them went out, or it is paid twice.
- `php spark ergodrop:split [--size <ERG>] [--max-boxes 20] [--if-below <n>] [--dry-run]`: split the wallet into
  equal boxes in one transaction, so claims in a row each spend their own confirmed box. With `--if-below` it only
  acts when fewer boxes can pay a claim (for cron).
- `php spark ergodrop:datacenters`: download the IP ranges of hosting/VPN networks (no lucky drops from there): IP to
  network from [iptoasn.com](https://iptoasn.com) (public domain), hosting/VPN networks from
  [bad-asn-list](https://github.com/brianhama/bad-asn-list) plus a few big clouds it misses. Until it has run once,
  every IP counts as a home connection. If a download looks broken it keeps the old ranges (for cron, weekly).
- `php spark ergodrop:watch`: mail `NOTIFY_EMAIL` when the wallet is under `DROP_LOW_BALANCE` (default
  `DROP_DAILY_LIMIT`), at most every 6 hours while it lasts (for cron).

## Tests

```bash
composer test                     # unit tests: cooldowns, IPv4 /24 and IPv6 /64, budget, lucky drops, datacenter IPs, failed sends, lock, mail (no node)
node tests/e2e-fake-node.mjs      # real app + ergo_php CLI against ergo_php's fake node (needs ../ergo_php with dev deps)
```

The e2e test checks a real Turnstile token with Cloudflare's test secret, so it needs the internet, but no account.

## Project layout

```
app/Libraries/Drop.php        faucet rules, lucky drops, SQLite store, the drop wallet, the lock
app/Libraries/Turnstile.php   Cloudflare Turnstile check
app/Libraries/Notifier.php    operator mail (low balance)
app/Controllers/Faucet.php    the pages, /api/state, /api/claim
app/Filters/Throttle.php      rate limit per network (/24 for IPv4, /64 for IPv6)
app/Filters/SecureHeaders.php nosniff, X-Frame-Options, Referrer-Policy
app/Commands/                 ergodrop:info, send, pay-pending, split, watch, datacenters
app/Views/faucet.php          the faucet page (Alpine.js)
app/Views/                    about, stats, ecosystem
public/js/sfx.js              sounds (coin, lucky, jackpot), synthesized with Web Audio
```

## Author

Made by [@dungvn3000](https://x.com/dungvn3000).

## License

MIT
