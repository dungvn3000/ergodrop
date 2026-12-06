<?php
/**
 * @var string $address the faucet's wallet address (donations)
 * @var string $network mainnet | testnet
 * @var int    $amount  nanoERG of a normal drop
 * @var array  $tiers   bonus drops, [[nanoERG, chance in 1/10000]] ([] = none)
 */
use Ergo\Wallet;

usort($tiers, fn ($a, $b) => $a[0] <=> $b[0]);
$n = count($tiers);
// as on the home page: tiers spread over 1-3 coins, smallest to biggest, the jackpot always 3
$coins = fn (int $i) => $n === 1 ? 3 : 1 + (int) round(2 * $i / ($n - 1));
$explorer = $network === 'testnet' ? "https://testnet.ergoplatform.com/en/addresses/$address" : "https://ergexplorer.com/addresses/$address";
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'About ErgoDrop — Free ERG faucet',
        'description' => 'Who made ErgoDrop and how the faucet works: one drop per wallet a day, a human check, a daily budget. By the author of ErgoFlip, ErgoFishing and Learn Me An Ergo.',
        'path'        => 'about',
        'jsonld'      => ['@type' => 'AboutPage', 'name' => 'About ErgoDrop', 'url' => site_url('about')],
    ]) ?>
</head>
<body class="min-h-screen bg-base-200">
<main class="max-w-3xl mx-auto p-4 space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 pt-2">
        <a href="<?= site_url() ?>" class="font-pixel text-lg sm:text-2xl flex items-center gap-3 tracking-tight">
            <img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-8 h-8"> ERGODROP
        </a>
        <a class="pixel-btn btn btn-sm bg-base-100" href="<?= site_url() ?>">GET A DROP</a>
    </header>

    <section class="pixel-box bg-base-100 p-5 space-y-3 text-xl">
        <h1 class="font-pixel text-base">ABOUT</h1>
        <p>ErgoDrop is made by <a class="link" href="https://x.com/dungvn3000" target="_blank" rel="noopener author">@dungvn3000</a>, who also built:</p>
        <ul class="space-y-2">
            <li><a class="link font-bold" href="https://ergoflip.app" target="_blank" rel="noopener">ErgoFlip</a>: a provably fair coin flip on Ergo. Both stakes go into one smart-contract box and the winner takes all.</li>
            <li><a class="link font-bold" href="https://ergofishing.com" target="_blank" rel="noopener">ErgoFishing</a>: pixel fishing on Ergo. Cast a line, the contract picks the fish from your salt and the house secret, and pays the prize.</li>
            <li><a class="link font-bold" href="https://learnmeanergo.com" target="_blank" rel="noopener">Learn Me An Ergo</a>: Ergo explained for everyone, from boxes and eUTXO to ErgoScript and Autolykos, illustrated with live mainnet data. In English and Vietnamese.</li>
            <li><a class="link font-bold" href="https://github.com/dungvn3000/ergo_php" target="_blank" rel="noopener">ergo_php</a>: an Ergo wallet library for PHP apps, built on Fleet SDK. ErgoDrop, ErgoFlip and ErgoFishing send their transactions with it.</li>
        </ul>
        <p class="opacity-80">New to Ergo? Grab a drop, then learn what you can do with it.</p>
    </section>

    <section class="pixel-box bg-base-100 p-5 space-y-3 text-xl">
        <h2 class="font-pixel text-base">HOW THE FAUCET WORKS</h2>
        <ul class="list-disc pl-6 space-y-2">
            <li>One drop per wallet address, and per internet connection, every day.</li>
            <li>A quick human check (Cloudflare Turnstile) keeps bots out.</li>
            <li>A daily budget: once it is spent, come back after 00:00 UTC.</li>
            <li>Each drop is one transaction on the Ergo blockchain: you can follow it on the explorer.</li>
            <li>Your IP is only used for the daily limit and never shown. The page lists time, address, amount and transaction only.</li>
        </ul>
        <p>The code is open source on <a class="link" href="https://github.com/dungvn3000/ergodrop" target="_blank" rel="noopener">GitHub</a>.</p>
    </section>

<?php if ($tiers): ?>
    <section id="lucky" class="pixel-box bg-base-100 p-5 space-y-3 text-xl">
        <h2 class="font-pixel text-base">LUCKY DROPS</h2>
        <p>Every claim is a small lottery ticket. Most drops are <?= Wallet::fromNano((string) $amount) ?> ERG, but now and then one is bigger:</p>
        <div class="overflow-x-auto">
            <table class="table text-lg">
                <thead><tr class="font-pixel text-[0.6rem]"><th>DROP</th><th>CHANCE</th><th>IN RECENT DROPS</th></tr></thead>
                <tbody>
                    <tr><td><?= Wallet::fromNano((string) $amount) ?> ERG</td><td><?= (10000 - array_sum(array_column($tiers, 1))) / 100 ?>%</td><td class="opacity-70">normal drop</td></tr>
<?php foreach ($tiers as $i => [$nano, $chance]): ?>
                    <tr>
                        <td class="font-bold"><?= Wallet::fromNano((string) $nano) ?> ERG<?= $i === $n - 1 ? ' (jackpot)' : '' ?></td>
                        <td><?= $chance / 100 ?>%</td>
                        <td role="img" aria-label="<?= $coins($i) ?> coins"><?= str_repeat('<img src="' . base_url('img/coin-head.png') . '" alt="" class="inline-block w-5 h-5">', $coins($i)) ?></td>
                    </tr>
<?php endforeach ?>
                </tbody>
            </table>
        </div>
        <ul class="list-disc pl-6 space-y-2">
            <li>The server rolls the dice the moment you claim. Nothing you do changes the odds: no address, time or trick picks a bigger drop.</li>
            <li>The usual rules still apply: one claim per wallet and per connection a day, whatever it paid.</li>
            <li>Claims from servers, data centers and VPNs get a normal drop, never a lucky one. Turn off your VPN to play.</li>
            <li>A bonus is paid only while the day's budget can still hold it. Otherwise you get a normal drop.</li>
            <li>Lucky winners get Ergo coins next to their drop in the recent drops list.</li>
        </ul>
    </section>

<?php endif ?>
    <section id="donate" class="pixel-box bg-base-100 p-5 space-y-3 text-xl">
        <h2 class="font-pixel text-base">KEEP IT DRIPPING</h2>
        <p>The faucet runs on donations: spare ERG sent to its address goes back out as drops.</p>
        <div>
            <div class="font-pixel text-[0.6rem] opacity-70">FAUCET ADDRESS (<?= strtoupper(esc($network)) ?>)</div>
            <p class="font-mono text-lg break-all select-all border-4 border-base-content bg-base-200 p-3 mt-1"><?= esc($address) ?></p>
        </div>
        <p><a class="link" href="<?= esc($explorer, 'attr') ?>" target="_blank" rel="noopener">See it on the explorer</a> · thank you!</p>
    </section>

    <?= view('_footer') ?>
</main>
</body>
</html>
