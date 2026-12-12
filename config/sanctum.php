<?php

return [
    'stateful' => env('APP_ENV') === 'local'
        ? ['localhost:4200', 'localhost:8100', '127.0.0.1:4200', '127.0.0.1:8100']
        : array_values(array_filter(array_map('trim', explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS'))))),
];
