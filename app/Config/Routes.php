<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Faucet::index', ['filter' => 'csrf']);
$routes->get('about', 'Faucet::about');
$routes->get('robots.txt', 'Faucet::robots');
$routes->get('sitemap.xml', 'Faucet::sitemap');
$routes->group('api', static function ($routes) {
    $routes->get('state', 'Faucet::state', ['filter' => 'throttle:api']);
    $routes->post('claim', 'Faucet::claim', ['filter' => ['csrf', 'throttle:claim']]);
});
