<?php
/**
 * @var array $totals ['count', 'total' nanoERG] paid claims
 * @var int   $wallets distinct wallets paid
 * @var array $daily [['day', 'count', 'amount']] last 30 days, oldest first
 * @var int   $givenToday nanoERG
 * @var int   $dailyLimit nanoERG
 */
use Ergo\Wallet;

$max = max(1, ...array_column($daily, 'count'));
$month = array_sum(array_column($daily, 'count'));
$tiles = [
    'DROPS SO FAR'   => number_format($totals['count']),
    'ERG GIVEN AWAY' => Wallet::fromNano($totals['total']),
    'WALLETS HELPED' => number_format($wallets),
    'TODAY'          => Wallet::fromNano($givenToday) . ' / ' . Wallet::fromNano($dailyLimit) . ' ERG',
];
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'ErgoDrop stats — free ERG given away',
        'description' => 'How much ERG the ErgoDrop faucet has given away: drops, wallets and the last 30 days, day by day.',
        'path'        => 'stats',
        'jsonld'      => ['@type' => 'WebPage', 'name' => 'ErgoDrop stats', 'url' => site_url('stats')],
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

    <h1 class="font-pixel text-base">STATS</h1>

    <section class="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <?php foreach ($tiles as $label => $value): ?>
        <div class="pixel-box bg-base-100 p-4">
            <div class="font-pixel text-[0.6rem] opacity-70"><?= $label ?></div>
            <div class="text-2xl mt-1"><?= esc($value) ?></div>
        </div>
        <?php endforeach ?>
    </section>

    <section class="pixel-box bg-base-100 p-5 space-y-3 text-xl">
        <h2 class="font-pixel text-base">DROPS PER DAY</h2>
        <p class="text-lg opacity-80">Last 30 days (UTC): <?= number_format($month) ?> drop<?= $month === 1 ? '' : 's' ?>.</p>
        <div class="flex items-end gap-[2px] h-40 border-b-2 border-base-content/40" role="img" aria-label="Drops per day, last 30 days: see the table below">
            <?php foreach ($daily as $d): $tip = "{$d['day']}: {$d['count']} drop" . ($d['count'] === 1 ? '' : 's') . ', ' . Wallet::fromNano($d['amount']) . ' ERG'; ?>
            <div class="flex-1 h-full flex items-end group" title="<?= esc($tip, 'attr') ?>">
                <div class="w-full bg-primary rounded-t group-hover:opacity-70" style="height: <?= $d['count'] ? max(2, round(100 * $d['count'] / $max)) : 0 ?>%"></div>
            </div>
            <?php endforeach ?>
        </div>
        <div class="flex justify-between text-base opacity-70">
            <span><?= esc($daily[0]['day']) ?></span><span>max <?= $max ?>/day</span><span><?= esc(end($daily)['day']) ?></span>
        </div>
        <details>
            <summary class="cursor-pointer text-lg">Show as a table</summary>
            <table class="table table-sm text-lg mt-2">
                <thead><tr><th>Day (UTC)</th><th>Drops</th><th>ERG</th></tr></thead>
                <tbody>
                <?php foreach (array_reverse($daily) as $d): ?>
                    <tr><td><?= esc($d['day']) ?></td><td><?= $d['count'] ?></td><td><?= esc(Wallet::fromNano($d['amount'])) ?></td></tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </details>
    </section>

    <?= view('_footer') ?>
</main>
</body>
</html>
