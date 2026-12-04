// End-to-end self-check: the real app (php -S) + the ergo_php CLI against ergo_php's fake node, which verifies every
// submitted tx with sigmastate. No real ERG. Turnstile uses Cloudflare's always-pass test secret, so this needs the
// internet (challenges.cloudflare.com) but no Cloudflare account.
// Run: node tests/e2e-fake-node.mjs   (the fake node needs ergo_php's dev dependencies: ERGO_PHP_DIR, default ../ergo_php)
import { spawn, execFile, execFileSync } from "node:child_process";
import { createRequire } from "node:module";
import { resolve } from "node:path";
import assert from "node:assert/strict";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { createServer } from "node:net";

const app = resolve(import.meta.dirname, "..");
const ergoPhp = resolve(process.env.ERGO_PHP_DIR ?? `${app}/../ergo_php`);
const req = createRequire(`${ergoPhp}/package.json`);
const { ErgoAddress } = await import(req.resolve("@fleet-sdk/core"));
const { startFakeNode } = await import(`${ergoPhp}/fake-node.mjs`);

const cli = `${app}/vendor/dungvn3000/ergo_php/ergo-wallet.mjs`; // the CLI the app ships with
const newWallet = () => JSON.parse(execFileSync("node", [cli, "new"]));
const drop = newWallet();
const node = await startFakeNode();
node.fund(ErgoAddress.fromBase58(drop.address).ergoTree, 1_000_000_000);
const pending = async (a) => Number((await (await fetch(`${node.url}/blockchain/balance`, { method: "POST", body: JSON.stringify(a) })).json()).unconfirmed.nanoErgs);

const dir = mkdtempSync(`${tmpdir()}/ergodrop-e2e-`);
process.on("exit", () => rmSync(dir, { recursive: true, force: true }));
// variables_order=EGPCS fills $_ENV from these, so a local .env cannot override them
const env = {
  ...process.env, CI_ENVIRONMENT: "development", ERGO_CLI: cli, ERGO_NETWORK: "mainnet", ERGO_NODE_URL: node.url,
  DROP_MNEMONIC: drop.mnemonic, DROP_DB: `${dir}/drops.sqlite`, DROP_AMOUNT: "0.25", DROP_DAILY_LIMIT: "0.5",
  DROP_BONUS: " ", // no bonus drops; a space because CodeIgniter's .env replaces empty values
  TURNSTILE_SITE_KEY: "", TURNSTILE_SECRET: "", THROTTLE_CLAIM_PER_MIN: "0", THROTTLE_API_PER_MIN: "0",
};
const port = await new Promise((ok) => { const s = createServer().listen(0, "127.0.0.1", () => { const p = s.address().port; s.close(() => ok(p)); }); });
const php = spawn("php", ["-d", "variables_order=EGPCS", "-S", `127.0.0.1:${port}`, "-t", "public", "public/index.php"], { cwd: app, env, stdio: "ignore" });
process.on("exit", () => php.kill());
const base = `http://127.0.0.1:${port}`;
for (let i = 0; ; i++) { try { await fetch(`${base}/robots.txt`); break; } catch { if (i > 50) throw new Error("php did not start"); await new Promise((r) => setTimeout(r, 200)); } }

// a visitor: the page gives the CSRF token (and its cookie)
async function visitor() {
  const r = await fetch(`${base}/`);
  assert.equal(r.status, 200);
  const html = await r.text();
  const csrf = JSON.parse(html.match(/const CSRF = (".*?");/)[1]);
  assert.match(html, /challenges\.cloudflare\.com\/turnstile/);
  const cookie = r.headers.getSetCookie().map((c) => c.split(";")[0]).join("; ");
  return (address, token = "XXXX.DUMMY.TOKEN.XXXX") => fetch(`${base}/api/claim`, {
    method: "POST", body: JSON.stringify({ address, token }),
    headers: { "content-type": "application/json", "x-csrf-token": csrf, "x-requested-with": "XMLHttpRequest", cookie },
  }).then(async (r) => ({ status: r.status, body: await r.json() }));
}
const claim = await visitor();
const alice = newWallet().address, bob = newWallet().address;

let r = await claim(alice, "");
assert.equal(r.status, 400, "no Turnstile token");
r = await claim("9notAnAddress", undefined);
assert.equal(r.status, 400);
r = await claim(drop.address);
assert.match(r.body.error, /faucet itself/);

r = await claim(alice);
assert.equal(r.status, 200, JSON.stringify(r.body));
assert.match(r.body.txId, /^[0-9a-f]{64}$/);
assert.equal(await pending(alice), 250_000_000, "alice got 0.25 ERG (in the mempool)");

r = await claim(alice);
assert.equal(r.status, 409);
assert.match(r.body.error, /Already claimed/);
r = await claim(bob); // same IP (127.0.0.1)
assert.match(r.body.error, /Already claimed/, "one claim per IP");

const state = await (await fetch(`${base}/api/state`)).json();
assert.equal(state.givenToday, 250_000_000);
assert.equal(state.recent[0].address, alice);
assert.equal(state.recent[0].ip, undefined);

const sparkOut = await new Promise((ok) => execFile("php", ["-d", "variables_order=EGPCS", "spark", "ergodrop:info"], { cwd: app, env }, (e, out, err) => ok(out + err)));
assert.match(sparkOut, /Today: +0\.25 ERG paid in 1 claim\(s\); budget used 0\.25 ERG of 0\.5 ERG/, sparkOut);

console.log("e2e ok: claim paid, cooldown per address and per IP, state, ergodrop:info");
process.exit(0);
