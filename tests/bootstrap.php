<?php

require dirname(__DIR__).'/vendor/autoload.php';

$testStorage = sys_get_temp_dir().'/wasla-tests-'.getmypid();
$baseParts = explode('/', str_replace('\\', '/', dirname(__DIR__)));
$tempParts = explode('/', str_replace('\\', '/', $testStorage));
if (PHP_OS_FAMILY === 'Windows' && strcasecmp($baseParts[0], $tempParts[0]) !== 0) {
    throw new LogicException('Set TEMP to a writable directory on the project drive for isolated test caches.');
}
while ($baseParts !== [] && $tempParts !== [] && strcasecmp($baseParts[0], $tempParts[0]) === 0) {
    array_shift($baseParts);
    array_shift($tempParts);
}
$testCache = str_repeat('../', count($baseParts)).implode('/', $tempParts);
foreach (['app/private', 'app/public', 'framework/cache/data', 'framework/views', 'framework/sessions', 'logs'] as $directory) {
    if (! is_dir($testStorage.'/'.$directory)) {
        mkdir($testStorage.'/'.$directory, 0700, true);
    }
}

foreach ([
    'APP_ENV' => 'testing',
    'APP_BASE_PATH' => dirname(__DIR__),
    'APP_CONFIG_CACHE' => $testCache.'/config.php',
    'APP_ROUTES_CACHE' => $testCache.'/routes.php',
    'APP_EVENTS_CACHE' => $testCache.'/events.php',
    'LARAVEL_STORAGE_PATH' => $testStorage,
    'DB_URL' => '',
    'DB_QUEUE_CONNECTION' => getenv('DB_CONNECTION') ?: 'sqlite',
    'DB_CACHE_CONNECTION' => getenv('DB_CONNECTION') ?: 'sqlite',
    'DB_CACHE_LOCK_CONNECTION' => getenv('DB_CONNECTION') ?: 'sqlite',
    'WASLA_PRIVATE_DISK' => 'local',
    'PREVIEW_ACCESS_KEY' => '',
    'MAIL_MAILER' => 'array',
    'LOG_CHANNEL' => 'single',
    'WASLA_ALLOW_NATIVE_TOKENS' => 'true',
    'PAO_DISABLE' => '1',
] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
