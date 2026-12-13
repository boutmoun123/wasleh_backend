<?php

$production = env('APP_ENV', 'production') === 'production';
$configuredOrigins = env('FRONTEND_URLS', env('FRONTEND_URL', $production ? '' : 'http://localhost:5173'));
$allowedOrigins = [];
foreach (explode(',', (string) $configuredOrigins) as $configuredOrigin) {
    $origin = strtolower(rtrim(trim($configuredOrigin), '/'));
    $scheme = $production ? 'https' : 'https?';
    if (preg_match('~\A'.$scheme.'://(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]+)?\z~', $origin)
        && filter_var($origin, FILTER_VALIDATE_URL) !== false) {
        $allowedOrigins[] = $origin;
    }
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_unique($allowedOrigins)),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['Retry-After', 'Content-Disposition'],
    'max_age' => 0,
    'supports_credentials' => true,
];
