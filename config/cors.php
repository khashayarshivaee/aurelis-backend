<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['GET', 'HEAD', 'POST', 'OPTIONS'],
    'allowed_origins' => env('APP_ENV') === 'local'
        ? ['http://localhost:4200', 'http://localhost:8100', 'http://127.0.0.1:4200', 'http://127.0.0.1:8100']
        : array_values(array_filter([env('DASHBOARD_ORIGIN')])),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-XSRF-TOKEN', 'X-Requested-With', 'Range'],
    'exposed_headers' => ['Retry-After', 'Content-Range', 'Accept-Ranges'],
    'max_age' => 600,
    'supports_credentials' => true,
];
