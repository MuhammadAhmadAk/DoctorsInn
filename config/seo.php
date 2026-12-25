<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Canonical site origin
    |--------------------------------------------------------------------------
    | Used for canonical links, Open Graph URLs, JSON-LD and the XML sitemap.
    | Set SEO_CANONICAL_URL to the public HTTPS origin in production.
    */
    'canonical_base_url' => env('SEO_CANONICAL_URL', env('APP_URL', 'http://localhost')),
];
