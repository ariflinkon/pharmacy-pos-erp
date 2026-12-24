<?php

// The phone app is a page of its own and asks this server from these two addresses, with a token and never with a cookie.
return [
    'paths' => ['api/*'],
    'allowed_origins' => ['https://localhost', 'capacitor://localhost', ...(env('APP_ENV') === 'local' ? ['http://localhost:8011'] : [])],
    'allowed_origins_patterns' => [],
    'allowed_methods' => ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-PH', 'X-PH-Branch'],
    'exposed_headers' => ['Content-Disposition'],
    'max_age' => 7200,
    'supports_credentials' => false,
];
