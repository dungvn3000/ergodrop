<?php

namespace App\Controllers;

use App\Libraries\BadRequest;
use App\Libraries\Drop;
use App\Libraries\PublicError;
use App\Libraries\Turnstile;
use CodeIgniter\HTTP\ResponseInterface;
use Ergo\Wallet;
use RuntimeException;

/** The faucet page and its JSON API: state (public numbers) and claim (Turnstile + address -> a tx). */
class Faucet extends BaseController
{
    public function index(): string
    {
        $drop = Drop::fromEnv();
        // rendered into the HTML too (Alpine takes over): crawlers and link previews see the real numbers, not "…"
        return view('faucet', [
            'siteKey' => Turnstile::siteKey(),
            'network' => Drop::network(),
            'address' => Drop::address(),
            'amount' => Wallet::fromNano($drop->amount),
            'hours' => Drop::duration($drop->cooldown),
            'bonus' => self::luck($drop),
        ]);
    }

    /** "1% get 0.5 ERG · 9% get 0.05 ERG", biggest first, or '' without bonus drops. */
    private static function luck(Drop $drop): string
    {
        $b = $drop->bonus;
        usort($b, fn ($x, $y) => $y[0] <=> $x[0]);
        $parts = array_map(fn ($x) => ($x[1] / 100) . '% get ' . Wallet::fromNano((string) $x[0]) . ' ERG', $b);
        return $parts ? implode(' · ', $parts) : '';
    }

    public function about(): string
    {
        $drop = Drop::fromEnv();
        return view('about', ['address' => Drop::address(), 'network' => Drop::network(), 'amount' => $drop->amount, 'tiers' => $drop->bonus]);
    }

    public function ecosystem(): string
    {
        return view('ecosystem');
    }

    public function stats(): string
    {
        $drop = Drop::fromEnv();
        return view('stats', ['totals' => $drop->totals(), 'wallets' => $drop->wallets(), 'daily' => $drop->daily(30),
            'givenToday' => $drop->givenToday(), 'dailyLimit' => $drop->dailyLimit]);
    }

    public function state(): ResponseInterface
    {
        return $this->api(fn () => cache()->remember('ergodrop_state', 15, function () {
            $drop = Drop::fromEnv();
            $address = Drop::address();
            return [
                'network'    => Drop::network(),
                'address'    => $address,
                // unspent boxes as the mempool sees them: claims still pending are already taken out
                'balance'    => array_sum(array_map(fn ($b) => (int) $b['value'], Drop::wallet()->boxes($address))),
                'amount'     => $drop->amount,
                'bonus'      => array_column($drop->bonus, 0), // nanoERG of each bonus drop: the biggest is the jackpot
                'cooldown'   => $drop->cooldown,
                'dailyLimit' => $drop->dailyLimit,
                'givenToday' => $drop->givenToday(),
                'openNow'    => $drop->budgetSoFar(), // the day's budget opened by this hour
                'totals'     => $drop->totals(),
                'recent'     => $drop->recent(10),
            ];
        }));
    }

    public function claim(): ResponseInterface
    {
        return $this->api(function () {
            $address = trim((string) $this->request->getJsonVar('address'));
            $network = Drop::network();
            if (! Wallet::isValidAddress($address, $network)) throw new BadRequest("Not a valid $network address");
            if (Wallet::publicKey($address, $network) === null) throw new BadRequest('Use a wallet address (P2PK, it starts with ' . ($network === 'mainnet' ? '9' : '3') . '), not a contract');
            if ($address === Drop::address()) throw new BadRequest('That is the faucet itself');
            $ip = $this->request->getIPAddress();
            Turnstile::verify($this->request->getJsonVar('token'), $ip);
            $r = Drop::fromEnv()->claim($address, $ip);
            cache()->delete('ergodrop_state');
            return $r;
        });
    }

    public function robots(): ResponseInterface
    {
        return $this->response->setContentType('text/plain')->setBody("User-agent: *\nDisallow: /api/\n\nSitemap: " . site_url('sitemap.xml') . "\n");
    }

    public function sitemap(): ResponseInterface
    {
        $pages = ['' => 'faucet', 'about' => 'about', 'ecosystem' => 'ecosystem', 'stats' => 'stats']; // path => view, lastmod = when the view last changed
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($pages as $path => $view) {
            $xml .= '  <url><loc>' . esc(site_url($path)) . '</loc><lastmod>' . date('Y-m-d', filemtime(APPPATH . "Views/$view.php")) . "</lastmod></url>\n";
        }
        return $this->response->setContentType('application/xml')->setBody($xml . "</urlset>\n");
    }

    private function api(callable $fn): ResponseInterface
    {
        try {
            return $this->response->setJSON($fn());
        } catch (BadRequest $e) {
            return $this->response->setStatusCode(400)->setJSON(['error' => $e->getMessage()]);
        } catch (PublicError $e) {
            // not 502/504: Cloudflare replaces those bodies with its own error page
            return $this->response->setStatusCode(409)->setJSON(['error' => $e->getMessage()]);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            // may carry node output, paths or config details: logged, never shown
            log_message('error', 'ergodrop: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(503)->setJSON(['error' => 'Service temporarily unavailable, please try again']);
        } catch (\Throwable $e) {
            // never CodeIgniter's error page: in development it dumps $_SERVER, which holds DROP_MNEMONIC
            log_message('critical', 'ergodrop {class}: {msg} at {file}:{line}', ['class' => $e::class, 'msg' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return $this->response->setStatusCode(500)->setJSON(['error' => 'Internal error, please try again']);
        }
    }
}
