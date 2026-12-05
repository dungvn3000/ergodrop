<?php
/**
 * @var string $siteKey Cloudflare Turnstile site key
 * @var string $network mainnet | testnet
 * @var string $amount  ERG per claim
 * @var string $hours   cooldown, e.g. "24h 0m"
 * @var string $bonus   rare bigger drops, e.g. "1% 0.5 ERG · 9% 0.05 ERG" ('' = none)
 */
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'ErgoDrop — Free ERG faucet',
        'description' => 'Claim a little free ERG on the Ergo blockchain: paste your wallet address, pass a quick human check, and the faucet sends it in one transaction.',
        'path'        => '',
        'jsonld'      => [
            '@type'               => 'WebApplication',
            'name'                => 'ErgoDrop',
            'url'                 => site_url(),
            'description'         => 'Free ERG faucet for the Ergo blockchain.',
            'applicationCategory' => 'FinanceApplication',
            'operatingSystem'     => 'Web browser',
        ],
    ]) ?>
    <script type="importmap" {csp-script-nonce}>
    { "imports": { "alpinejs": "<?= asset('js/vendor/alpine.js') ?>" } }
    </script>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer {csp-script-nonce}></script>
</head>
<body class="min-h-screen bg-base-200">
<noscript>
    <div class="max-w-3xl mx-auto p-4"><div class="pixel-box bg-base-100 p-5 text-xl">ErgoDrop is a free ERG faucet for the Ergo blockchain: <?= esc($amount) ?> ERG per wallet, once a day. It needs JavaScript. <a class="link" href="<?= site_url('about') ?>">About ErgoDrop</a>.</div></div>
</noscript>
<main x-data="faucet" x-cloak class="max-w-3xl mx-auto p-4 space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 pt-2">
        <h1 class="font-pixel text-lg sm:text-2xl flex items-center gap-3 tracking-tight">
            <img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-8 h-8"> ERGODROP
            <span class="sr-only"> — free ERG faucet</span>
        </h1>
        <div class="flex flex-wrap items-center gap-3">
            <a class="pixel-btn btn btn-sm bg-base-100" href="<?= site_url('ecosystem') ?>"><?= icon('planet', 'w-4 h-4') ?> ECOSYSTEM</a>
            <a class="pixel-btn btn btn-sm bg-base-100" href="<?= site_url('stats') ?>"><?= icon('chart-bar', 'w-4 h-4') ?> STATS</a>
            <a class="pixel-btn btn btn-sm bg-base-100" href="<?= site_url('about') ?>"><?= icon('info-circle', 'w-4 h-4') ?> ABOUT</a>
            <button class="pixel-btn btn btn-sm btn-square bg-base-100" @click="toggleMute()" :aria-label="muted ? 'Sound on' : 'Sound off'" :title="muted ? 'Sound on' : 'Sound off'"><span x-show="!muted"><?= icon('volume') ?></span><span x-show="muted"><?= icon('volume-off') ?></span></button>
            <span class="font-pixel text-[0.6rem] px-2 py-1 border-2 border-base-content uppercase"><?= esc($network) ?></span>
        </div>
    </header>

    <div x-ref="alert" role="alert" class="scroll-mt-4 pixel-box alert alert-error bg-red-700 text-white text-lg hidden" :class="{ hidden: !error }">
        <span class="flex items-center gap-2"><?= icon('alert-triangle', 'w-6 h-6') ?><span x-text="error"></span></span>
        <button class="btn btn-sm btn-ghost rounded-none text-white" @click="error = ''" aria-label="Close"><?= icon('x') ?></button>
    </div>

    <!-- the drop -->
    <section class="pixel-box bg-base-100 p-5 flex flex-col items-center text-center gap-5">
        <div class="drop" :class="{ landing }" aria-hidden="true">
            <!-- cut from the og banner (nano-gpt), background made transparent: 340x470 shown at half size, sharp on retina -->
            <img src="<?= base_url('img/drop.webp') ?>" alt="" width="170" height="235" class="mx-auto">
        </div>

        <div>
            <p class="font-pixel text-base sm:text-xl">FREE <span x-text="s.amount == null ? <?= esc(json_encode($amount), 'attr') ?> : erg(s.amount)"><?= esc($amount) ?></span> ERG</p>
            <p class="text-xl mt-2 opacity-80">One drop per wallet every <span x-text="s.cooldown == null ? <?= esc(json_encode(preg_replace('/ 0m$/', '', $hours)), 'attr') ?> : hours(s.cooldown)"><?= esc(preg_replace('/ 0m$/', '', $hours)) ?></span>. Paste your address, pass the check, claim.</p>
            <?php if ($bonus): ?><p class="text-lg mt-1">Feeling lucky? Some drops are bigger: <?= esc($bonus) ?>. <a class="link" href="<?= site_url('about') ?>#lucky">How lucky drops work</a></p><?php endif ?>
        </div>

        <form class="w-full max-w-md space-y-3" @submit.prevent="claim()">
            <label class="block text-left">
                <span class="font-pixel text-[0.6rem]">YOUR <?= strtoupper(esc($network)) ?> ADDRESS</span>
                <input class="input w-full rounded-none border-4 border-base-content text-lg mt-1 font-mono" x-model.trim="address" placeholder="<?= $network === 'mainnet' ? '9…' : '3…' ?>" autocomplete="off" spellcheck="false" maxlength="120" required>
            </label>
            <button type="button" class="link text-lg inline-flex items-center gap-1" x-show="hasNautilus" @click="fromNautilus()" :disabled="busy"><?= icon('wallet', 'w-4 h-4') ?> use my Nautilus address</button>
            <div class="flex justify-center min-h-[65px]" id="human-check"></div> <!-- not id="turnstile": that would make window.turnstile this div until Cloudflare's script loads -->
            <button class="pixel-btn btn btn-primary btn-lg w-full" :disabled="busy || !address || !token || dryToday || dryHour">
                <span x-show="!busy" x-text="dryToday ? 'ALL GONE TODAY' : dryHour ? `MORE AT ${nextHour}` : 'CLAIM'"></span>
                <span x-show="busy" class="blink">SENDING…</span>
            </button>
        </form>
    </section>

    <!-- numbers -->
    <section class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="pixel-box bg-base-100 p-4">
            <div class="font-pixel text-[0.6rem] opacity-70">FAUCET HOLDS</div>
            <div class="text-2xl mt-1"><span x-text="erg(s.balance)"></span> ERG</div>
        </div>
        <div class="pixel-box bg-base-100 p-4">
            <div class="font-pixel text-[0.6rem] opacity-70">LEFT THIS HOUR</div>
            <div class="text-2xl mt-1"><span x-text="erg(leftHour)"></span> ERG</div>
            <div class="meter mt-2" role="img" :aria-label="`${pctLeft}% of the drops open so far left`"><i :style="`width: ${pctLeft}%`"></i></div>
        </div>
        <div class="pixel-box bg-base-100 p-4">
            <div class="font-pixel text-[0.6rem] opacity-70">DROPPED SO FAR</div>
            <div class="text-2xl mt-1"><span x-text="s.totals ? `${s.totals.count} drop${s.totals.count === 1 ? '' : 's'}` : '…'"></span> · <span x-text="erg(s.totals?.total)"></span> ERG</div>
        </div>
    </section>

    <!-- recent drops -->
    <section class="pixel-box bg-base-100 p-5">
        <h2 class="font-pixel text-base mb-3">RECENT DROPS</h2>
        <p class="text-lg opacity-70" x-show="s.recent && !s.recent.length">No drops yet. Be the first!</p>
        <div class="overflow-x-auto" x-show="s.recent?.length">
            <table class="table text-lg">
                <thead><tr class="font-pixel text-[0.6rem]"><th>WHEN</th><th>WALLET</th><th>ERG</th><th>TX</th></tr></thead>
                <tbody>
                    <template x-for="d in s.recent" :key="d.tx">
                        <tr>
                            <td x-text="ago(d.at)"></td>
                            <td class="font-mono" x-text="short(d.address)"></td>
                            <!-- shortcut: "lucky" = more than today's DROP_AMOUNT; lowering DROP_AMOUNT would mark older drops too -->
                            <td class="whitespace-nowrap"><span x-text="erg(d.amount)"></span>
                                <span x-show="coins(d)" class="align-middle" :title="coins(d) === 3 ? 'Jackpot!' : 'Lucky drop!'" role="img" :aria-label="coins(d) === 3 ? 'Jackpot' : 'Lucky drop'"><template x-for="i in coins(d)" :key="i"><img src="<?= base_url('img/coin-head.png') ?>" alt="" class="inline-block w-5 h-5"></template></span></td>
                            <td><a class="link" target="_blank" rel="noopener" x-effect="$el.href = explorer('transactions', d.tx)" x-text="short(d.tx)"></a></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <p class="text-lg mt-3 opacity-70">Keep the faucet dripping: send spare ERG to</p>
        <div>
            <p class="font-mono text-lg break-all select-all border-4 border-base-content bg-base-200 p-3 mt-1"><?= esc($address) ?></p>
        </div>
        <p class="text-lg mt-2"><a class="link" href="<?= esc($network === 'testnet' ? "https://testnet.ergoplatform.com/en/addresses/$address" : "https://ergexplorer.com/addresses/$address", 'attr') ?>" target="_blank" rel="noopener">See it on the explorer</a> · thank you!</p>
    </section>

    <!-- a successful claim -->
    <dialog id="result" class="modal" aria-labelledby="result-title">
        <div class="modal-box pixel-box text-center space-y-3">
            <span class="text-warning" x-show="!last?.bonus"><?= icon('trophy', 'w-16 h-16') ?></span>
            <span class="flex justify-center gap-2" x-show="last?.bonus"><template x-for="i in (last?.bonus ? coins(last) : 0)" :key="i"><img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-14 h-14"></template></span>
            <h3 id="result-title" class="font-pixel text-success text-lg" x-text="!last?.bonus ? 'INCOMING!' : coins(last) === 3 ? 'JACKPOT!' : 'LUCKY DROP!'">INCOMING!</h3>
            <p class="font-pixel text-xs text-warning" x-show="last?.chance" x-text="last?.chance && `Only 1 in ${Math.round(10000 / last.chance)} drops is this big!`"></p>
            <p class="text-2xl font-bold" x-text="last && `+${erg(last.amount)} ERG`"></p>
            <p>On its way to your wallet: it shows up within a block or two (about 2 minutes).</p>
            <p x-show="last"><a class="link" target="_blank" rel="noopener" x-effect="last && ($el.href = explorer('transactions', last.txId))">View the transaction</a></p>
            <p class="opacity-70" x-show="last">Next drop for this wallet in <span x-text="last && hours(last.next - Math.floor(Date.now() / 1000))"></span>.</p>
            <div class="modal-action justify-center"><form method="dialog"><button class="pixel-btn btn">NICE!</button></form></div>
        </div>
        <form method="dialog" class="modal-backdrop"><button aria-label="Close">close</button></form>
    </dialog>

    <?= view('_footer') ?>
</main>

<script type="module" {csp-script-nonce}>
import Alpine from "alpinejs";
import { play, unlock } from "<?= asset('js/sfx.js') ?>";

const CSRF = <?= json_encode(csrf_hash()) ?>;
const SITE_KEY = <?= json_encode($siteKey) ?>;
const NETWORK = <?= json_encode($network) ?>;
const COIN = <?= json_encode(base_url('img/coin-head.png')) ?>;
const store = {
    get: (k, d) => { try { return JSON.parse(localStorage.getItem('ergodrop.' + k)) ?? d; } catch { return d; } },
    set: (k, v) => localStorage.setItem('ergodrop.' + k, JSON.stringify(v)),
};

Alpine.data('faucet', () => ({
    s: {}, address: store.get('address', ''), token: '', widget: null, busy: false, error: '', last: null, landing: false,
    muted: store.get('muted', false), hasNautilus: false,

    async init() {
        this.refresh();
        setInterval(() => this.refresh(), 30000);
        // both arrive a moment after page scripts run (Turnstile's script loads async, Nautilus injects ergoConnector):
        // wait for each on its own, so visitors without Nautilus get the human check at once
        const until = async (ok, ms) => { for (let t = 0; t < ms && !ok(); t += 100) await new Promise((r) => setTimeout(r, 100)); };
        until(() => window.ergoConnector, 3000).then(() => { this.hasNautilus = !!window.ergoConnector?.nautilus; });
        await until(() => window.turnstile, 10000);
        this.renderTurnstile();
    },
    renderTurnstile() {
        if (!window.turnstile) { this.error = 'The human check did not load: disable blockers for challenges.cloudflare.com and reload.'; return; }
        this.widget = turnstile.render(document.getElementById('human-check'), {
            sitekey: SITE_KEY, theme: 'light', action: 'claim',
            callback: (t) => { this.token = t; },
            'expired-callback': () => { this.token = ''; },
            'error-callback': () => { this.token = ''; },
        });
    },
    async refresh() {
        try { this.s = await this.api('state'); } catch (e) { this.error = e.message; }
    },

    get leftToday() { return this.s.dailyLimit == null ? null : Math.max(0, this.s.dailyLimit - this.s.givenToday); },
    // the budget opens hour by hour and what is unused carries on: what can be claimed right now
    get leftHour() { return this.s.openNow == null ? null : Math.max(0, Math.min(this.s.dailyLimit, this.s.openNow) - this.s.givenToday); },
    get pctLeft() { return this.s.openNow ? Math.round(100 * this.leftHour / Math.min(this.s.dailyLimit, this.s.openNow)) : 0; },
    get dryHour() { return this.s.amount != null && this.leftHour < this.s.amount; },
    get nextHour() { return new Date(Math.ceil(Date.now() / 3600000) * 3600000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); },
    // bonus tiers spread over 1-3 coins, smallest to biggest: 2 tiers = 1 and 3, 3 tiers = 1, 2, 3; the jackpot always 3
    coins(d) {
        if (d.amount <= this.s.amount) return 0;
        const tiers = [...(this.s.bonus ?? [])].sort((a, b) => a - b);
        const i = tiers.findLastIndex((t) => d.amount >= t);
        if (i < 0) return 1;
        return tiers.length === 1 ? 3 : 1 + Math.round(2 * i / (tiers.length - 1));
    },
    get dryToday() { return this.s.amount != null && this.leftToday < this.s.amount; },

    async api(path, body) {
        const r = await fetch('<?= site_url('api') ?>/' + path, {
            method: body ? 'POST' : 'GET',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, 'X-Requested-With': 'XMLHttpRequest' },
            body: body && JSON.stringify(body),
        });
        // 403 only comes from the CSRF filter: the session (and its token) expired, e.g. a tab left open for hours
        if (r.status === 403) throw Object.assign(new Error('Your session expired: reload the page.'), { status: 403 });
        const data = await r.json().catch(() => ({ error: `HTTP ${r.status}` }));
        if (!r.ok || data.error) throw Object.assign(new Error(data.error || `HTTP ${r.status}`), { status: r.status });
        return data;
    },

    async fromNautilus() {
        this.error = '';
        try {
            if (!await ergoConnector.nautilus.connect()) throw new Error('Nautilus refused the connection');
            this.address = await ergo.get_change_address();
        } catch (e) { this.error = e?.message || e?.info || 'Nautilus did not answer'; }
    },

    async claim() {
        unlock(); // inside the click: browsers only start audio from a user gesture
        this.busy = true; this.error = '';
        store.set('address', this.address);
        try {
            this.last = await this.api('claim', { address: this.address, token: this.token });
            const tier = this.last.bonus ? this.coins(this.last) : 0;
            this.play(tier === 3 ? 'jackpot' : tier ? 'lucky' : 'coin');
            this.landing = false; requestAnimationFrame(() => { this.landing = true; });
            this.$nextTick(() => { document.getElementById('result').showModal(); if (tier) this.rain(tier * 12); });
            this.refresh();
        } catch (e) {
            this.error = e.message;
            this.play('denied');
            // the alert is at the top: on a phone the claim button is far below it (:class, not x-show: x-show shows it a tick too late to scroll to)
            this.$nextTick(() => this.$refs.alert.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }));
        } finally {
            this.busy = false;
            this.token = ''; // a Turnstile token is good for one check: get a fresh one
            if (this.widget != null) turnstile.reset(this.widget);
        }
    },

    // inside the dialog: a modal sits in the top layer, above anything outside it
    rain(n) {
        const box = Object.assign(document.createElement('div'), { className: 'coin-rain' });
        box.setAttribute('aria-hidden', 'true');
        for (let i = 0; i < n; i++) {
            const img = Object.assign(new Image(), { src: COIN, alt: '' });
            img.style.left = `${Math.random() * 96}%`;
            img.style.animationDelay = `${Math.random() * 1.2}s`;
            box.append(img);
        }
        document.getElementById('result').prepend(box);
        setTimeout(() => box.remove(), 4000);
    },

    play(name) { if (!this.muted) play(name).catch((e) => console.warn('[ergodrop] sound', e)); },
    toggleMute() { this.muted = !this.muted; store.set('muted', this.muted); if (!this.muted) { unlock(); this.play('coin'); } },
    erg(n) { return n == null ? '…' : (Number(n) / 1e9).toLocaleString('en', { maximumFractionDigits: 9 }); },
    hours(sec) { if (sec == null) return '…'; const h = Math.floor(sec / 3600), m = Math.ceil((sec % 3600) / 60); return h ? `${h}h${m ? ` ${m}m` : ''}` : `${m}m`; },
    ago(t) { const s = Math.max(0, Math.floor(Date.now() / 1000) - t); return s < 60 ? 'just now' : s < 3600 ? `${Math.floor(s / 60)}m ago` : s < 86400 ? `${Math.floor(s / 3600)}h ago` : `${Math.floor(s / 86400)}d ago`; },
    short(x) { return x ? `${x.slice(0, 6)}…${x.slice(-4)}` : ''; },
    // ergexplorer.com has no testnet host to link to: testnet uses the official explorer
    explorer(kind, id) { return NETWORK === 'testnet' ? `https://testnet.ergoplatform.com/en/${kind}/${id}` : `https://ergexplorer.com/${kind}/${id}`; },
}));
Alpine.start();
</script>
</body>
</html>
