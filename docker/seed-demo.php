<?php

// Demo data: an application whose client document is served by the stand itself on loopback.
declare(strict_types=1);

define('EVO_API_MODE', true);
define('MODX_API_MODE', true);
require '/var/www/html/index.php';

use EvolutionCMS\eOpenAuthServer\AppCatalog;

file_put_contents('/var/www/html/assets/eoas-demo-client.json', json_encode([
    'client_id' => 'http://127.0.0.1/assets/eoas-demo-client.json',
    'client_name' => 'Stand document client',
    'redirect_uris' => ['http://127.0.0.1:8390/callback'],
    'token_endpoint_auth_method' => 'none',
], JSON_UNESCAPED_SLASHES));

$apps = app(AppCatalog::class);
if (array_filter($apps->all(), static fn(array $app): bool => $app['name'] === 'Stand document app') === []) {
    $apps->add('Stand document app', ['http://127.0.0.1:8390/callback'], ['127.0.0.1']);
}
