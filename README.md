# ErgoDrop

[![ErgoDrop: free ERG faucet](public/img/og-banner.jpg)](https://ergodrop.org)

A free ERG faucet for the [Ergo](https://ergoplatform.org) blockchain, in the same retro pixel style as
[ErgoFlip](https://ergoflip.app). Visitors paste a wallet address (or take it from Nautilus), pass a Cloudflare
Turnstile check, and the faucet sends a fixed amount of ERG in one transaction.

Live at **https://ergodrop.org**.

## Rules

- **One claim per address and per IP** within the cooldown (`DROP_COOLDOWN_HOURS`, 24 by default). IPv6 counts per
  `/64`, since one home or phone gets a whole /64 to rotate in.
- **A daily budget** (`DROP_DAILY_LIMIT` ERG per UTC day) that opens hour by hour: 1/24 more each UTC hour, unused
  hours carry on. A farm cannot empty the day in its first minutes; once the day is spent, "come back tomorrow".
- **Wallet addresses only** (P2PK). Contract addresses and the faucet's own address are refused.
- **Cloudflare Turnstile** on every claim, checked on the server (`siteverify`): each token is valid once, and must
  be solved on this site (hostname of `app.baseURL`) for the `claim` action.
- **Rate limit per IP** on the API (`THROTTLE_CLAIM_PER_MIN`, 5 by default).
- The check, the send and the record run under one file lock, so two requests can neither both pass the cooldown nor
  spend the same wallet box. A failed send records nothing: the visitor can simply try again.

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
TURNSTILE_SITE_KEY = 0x...            # dash.cloudflare.com > Turnstile > add the domain
TURNSTILE_SECRET = 0x...
```

Outside production, missing Turnstile keys fall back to Cloudflare's test keys, which always pass.

Behind Cloudflare, the server must see the visitor's real IP (the cooldown and rate limit depend on it): for example
Caddy with `trusted_proxies` for Cloudflare's ranges and `client_ip_headers CF-Connecting-IP`, as ErgoFlip does.

Only `writable/` needs to be writable by the web server user (the database, cache, logs and the lock file).

Local preview: `php spark serve` (static files need CodeIgniter's router; plain `php -S` with `public/index.php` does
not serve the CSS).

## Bonus drops

Set `DROP_BONUS = '0.05:8, 0.1:1.5, 0.5:0.5'` (ERG:percent) and 8% of claims get 0.05 ERG, 1.5% get 0.1, 0.5% get 0.5 (the jackpot), the rest `DROP_AMOUNT`. Recent drops show 1 to 3 coins by tier. The server rolls the dice. Bonuses are paid on top of the daily budget: each claim counts only `DROP_AMOUNT` against it, so the cooldown and the claim count are the limits. Unset, every drop is `DROP_AMOUNT`.

## Commands

- `php spark ergodrop:info`: drop wallet address, balance, how many claims it can still pay, today's total and all-time numbers.
- `php spark ergodrop:send <address> <ERG>` (or `--keep <ERG>`): move ERG out of the faucet wallet. Shows what it will do and asks first; `--dry-run` signs without sending.

## Tests

```bash
composer test                     # unit tests: cooldowns, IPv6 /64, daily budget, failed send (no node)
node tests/e2e-fake-node.mjs      # real app + ergo_php CLI against ergo_php's fake node (needs ../ergo_php with dev deps)
```

The e2e test checks a real Turnstile token with Cloudflare's test secret, so it needs the internet, but no account.

## Project layout

```
app/Libraries/Drop.php        faucet rules, SQLite store, the drop wallet
app/Libraries/Turnstile.php   Cloudflare Turnstile check
app/Controllers/Faucet.php    the page, /api/state, /api/claim
app/Commands/DropInfo.php     php spark ergodrop:info
app/Commands/Send.php         php spark ergodrop:send
app/Views/faucet.php          the page (Alpine.js)
public/js/sfx.js              sounds, synthesized with Web Audio
```

## Author

Made by [@dungvn3000](https://x.com/dungvn3000).

## License

MIT
