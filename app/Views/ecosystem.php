<?php
// Community projects on Ergo, by what you would do with your drop. Links checked 2026-12-04.
$groups = [
    'WALLETS' => [
        ['Nautilus', 'https://github.com/nautls/nautilus-wallet', 'Browser extension wallet: connect it to dApps (and to this faucet).'],
        ['Ergo Wallet', 'https://github.com/ergoplatform/ergo-wallet-app', 'The mobile and desktop wallet, with cold wallet support.'],
        ['Satergo', 'https://satergo.com', 'Desktop wallet that can run its own full node.'],
        ['Minotaur', 'https://github.com/minotaur-ergo/minotaur-wallet', 'Multi-platform wallet (Android, iOS, desktop) with read-only and cold wallets and built-in dApps.'],
    ],
    'DEFI' => [
        ['ErgoDEX', 'https://ergodex.io', 'Decentralized exchange: swap ERG and tokens, provide liquidity.'],
        ['SigmaUSD', 'https://sigmausd.io', 'Algorithmic stablecoin backed by ERG (AgeUSD protocol).'],
        ['SigmaFi', 'https://sigmafi.app', 'Peer-to-peer bonds: lend or borrow against tokens.'],
        ['Duckpools', 'https://duckpools.io', 'Lending pools: earn interest or take a loan.'],
        ['Rosen Bridge', 'https://rosen.tech', 'Bridge between Ergo and other chains such as Cardano and Bitcoin.'],
        ['Mew Finance', 'https://mewfinance.com', 'Marketplace and DeFi tools for Ergo tokens.'],
    ],
    'NFTS & DAOS' => [
        ['SkyHarbor', 'https://skyharbor.io', 'NFT marketplace.'],
        ['Paideia', 'https://paideia.im', 'Create and run DAOs on Ergo.'],
    ],
    'MINING' => [
        ['Lithos', 'https://lithosprotocol.org', 'Decentralized mining pool: miners build their own blocks and smart contracts pay them, no operator.'],
        ['soat-miner', 'https://github.com/blindrun/soat-miner', 'Open-source GPU miner for Autolykos2 with no dev fee: AMD (Vulkan) and NVIDIA (CUDA), Linux and Windows.'],
    ],
    'TOOLS & EXPLORERS' => [
        ['Ergo Explorer', 'https://explorer.ergoplatform.com', 'The official blockchain explorer.'],
        ['ErgExplorer', 'https://ergexplorer.com', 'Explorer with token, NFT and address views.'],
        ['ErgoScan', 'https://ergoscan.me', 'Explorer with mempool, oracles, DeFi and charts: it explains transactions in plain words.'],
        ['Crux Finance', 'https://cruxfinance.io', 'Charts and portfolio tracking for Ergo tokens.'],
        ['ergo.watch', 'https://ergo.watch', 'On-chain metrics: supply distribution, addresses, contracts.'],
        ['ErgoMixer', 'https://github.com/ergoMixer', 'Non-custodial mixer for private ERG and tokens.'],
    ],
    'PLAY & LEARN' => [
        ['ErgoFlip', 'https://ergoflip.app', 'Provably fair coin flip in one smart-contract box.'],
        ['ErgoFishing', 'https://ergofishing.com', 'Pixel fishing game: commit-reveal catches paid by the contract.'],
        ['Learn Me An Ergo', 'https://learnmeanergo.com', 'Ergo explained with live mainnet data, in English and Vietnamese.'],
        ['Sigmaverse', 'https://sigmaverse.io', 'The big directory of Ergo dApps: find more here.'],
        ['ergoplatform.org', 'https://ergoplatform.org', 'The official site: docs, news and where to get ERG.'],
    ],
];
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'Ergo ecosystem — what to do with your ERG | ErgoDrop',
        'description' => 'Community projects on Ergo: wallets, DEX, stablecoin, lending, bridge, NFTs, DAOs, explorers and places to learn.',
        'path'        => 'ecosystem',
        'jsonld'      => ['@type' => 'CollectionPage', 'name' => 'Ergo ecosystem', 'url' => site_url('ecosystem')],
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

    <section class="pixel-box bg-base-100 p-5 space-y-2 text-xl">
        <h1 class="font-pixel text-base">ECOSYSTEM</h1>
        <p>Got your drop? Here is what the Ergo community has built to use it with. These are independent projects, not run by ErgoDrop: look around before you trust any of them with real money.</p>
    </section>

    <?php foreach ($groups as $name => $projects): ?>
    <section class="pixel-box bg-base-100 p-5 space-y-3 text-xl">
        <h2 class="font-pixel text-base"><?= esc($name) ?></h2>
        <ul class="grid sm:grid-cols-2 gap-3">
            <?php foreach ($projects as [$title, $url, $about]): ?>
            <li class="border-4 border-base-content bg-base-200 p-3">
                <a class="link font-bold" href="<?= esc($url, 'attr') ?>" target="_blank" rel="noopener"><?= esc($title) ?></a>
                <p class="text-lg opacity-80 leading-snug"><?= esc($about) ?></p>
            </li>
            <?php endforeach ?>
        </ul>
    </section>
    <?php endforeach ?>

    <p class="text-center text-lg opacity-80">Missing a project? <a class="link" href="https://github.com/dungvn3000/ergodrop/issues" target="_blank" rel="noopener">Open an issue</a>.</p>

    <?= view('_footer') ?>
</main>
</body>
</html>
