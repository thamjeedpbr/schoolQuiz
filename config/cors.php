<?php

declare(strict_types=1);

/*
 * Who may call the API from a browser.
 *
 * The default is the local dev frontend plus a wildcard fallback for local work.
 * In production set CORS_ALLOWED_ORIGINS to the real site origin(s),
 * comma-separated - a wildcard there means any website a student visits can call
 * the API with a token stolen through that site.
 *
 * supports_credentials stays false: auth is a bearer header, never a cookie, so
 * nothing here should ever ask the browser to attach credentials cross-origin.
 */
return [
    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*')),
    ),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 3600,

    'supports_credentials' => false,
];
