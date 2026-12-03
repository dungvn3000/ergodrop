<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Cloudflare Turnstile: the page shows the widget with the site key, the server checks its one-time token here.
 * Outside production, missing keys fall back to Cloudflare's test keys, which always pass.
 */
final class Turnstile
{
    private const TEST_SITE_KEY = '1x00000000000000000000AA';
    private const TEST_SECRET = '1x0000000000000000000000000000000AA';
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public static function siteKey(): string
    {
        return env('TURNSTILE_SITE_KEY') ?: (ENVIRONMENT === 'production' ? throw new RuntimeException('TURNSTILE_SITE_KEY is not set') : self::TEST_SITE_KEY);
    }

    /** Throws BadRequest unless Cloudflare accepts $token for this site (each token is valid once). */
    public static function verify(?string $token, string $ip): void
    {
        if (! is_string($token) || $token === '' || strlen($token) > 2048) throw new BadRequest('Please complete the human check first');
        $secret = env('TURNSTILE_SECRET') ?: (ENVIRONMENT === 'production' ? throw new RuntimeException('TURNSTILE_SECRET is not set') : self::TEST_SECRET);
        $r = service('curlrequest')->post(self::VERIFY_URL, [
            'form_params' => ['secret' => $secret, 'response' => $token, 'remoteip' => $ip],
            'timeout'     => 10,
            'http_errors' => false,
        ]);
        $body = json_decode($r->getBody(), true);
        if (! is_array($body)) throw new RuntimeException('Turnstile: HTTP ' . $r->getStatusCode());
        if (empty($body['success'])) {
            log_message('info', 'ergodrop turnstile rejected: {codes}', ['codes' => implode(',', $body['error-codes'] ?? [])]);
            throw new BadRequest('The human check failed or expired, please try again');
        }
        // a token solved on another site that embeds our site key, or for another form: refused (the test secret
        // answers hostname example.com and no action, so it is not checked with it)
        if ($secret !== self::TEST_SECRET && (($body['hostname'] ?? '') !== self::hostname() || ($body['action'] ?? '') !== 'claim')) {
            log_message('warning', 'ergodrop turnstile token for {host} / {action}', ['host' => $body['hostname'] ?? '?', 'action' => $body['action'] ?? '?']);
            throw new BadRequest('The human check failed or expired, please try again');
        }
    }

    /** The site's host, from app.baseURL. */
    public static function hostname(): string
    {
        return (string) parse_url(config('App')->baseURL, PHP_URL_HOST);
    }
}
