<?php

namespace App\Filters;

use App\Libraries\Drop;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Per-IP rate limit for the JSON API ('throttle:<bucket>'): every /api/claim checks Turnstile and may spawn the wallet CLI. Limits per minute from .env THROTTLE_<BUCKET>_PER_MIN (0 disables), defaults below.
 * Behind a reverse proxy, set Config\App::$proxyIPs so the client IP is used, not the proxy's.
 */
class Throttle implements FilterInterface
{
    private const DEFAULTS = ['claim' => 5, 'api' => 120];

    public function before(RequestInterface $request, $arguments = null)
    {
        $bucket = $arguments[0] ?? 'api';
        $limit = (int) env('THROTTLE_' . strtoupper($bucket) . '_PER_MIN', self::DEFAULTS[$bucket] ?? 120);
        if ($limit <= 0) return null;

        $throttler = service('throttler');
        if ($throttler->check("ergodrop-$bucket-" . md5(Drop::ipKey($request->getIPAddress())) /* by /24 or /64, like the cooldown */, $limit, MINUTE)) return null;

        return service('response')->setStatusCode(429)
            ->setHeader('Retry-After', (string) max(1, $throttler->getTokenTime()))
            ->setJSON(['error' => 'Too many requests, please wait a moment and try again']);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
