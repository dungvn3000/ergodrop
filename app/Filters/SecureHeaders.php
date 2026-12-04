<?php

namespace App\Filters;

/**
 * CodeIgniter's secure headers, with the browsers' default Referrer-Policy: "same-origin" would send no referrer to
 * challenges.cloudflare.com, and Turnstile may need the page's origin.
 */
class SecureHeaders extends \CodeIgniter\Filters\SecureHeaders
{
    protected $headers = [
        'X-Frame-Options'                   => 'SAMEORIGIN',
        'X-Content-Type-Options'            => 'nosniff',
        'X-Download-Options'                => 'noopen',
        'X-Permitted-Cross-Domain-Policies' => 'none',
        'Referrer-Policy'                   => 'strict-origin-when-cross-origin',
    ];
}
