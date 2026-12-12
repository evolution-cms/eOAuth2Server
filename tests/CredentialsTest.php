<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\Credentials;
use EvolutionCMS\eOpenAuthServer\OAuthError;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;

require getenv('EVO_CORE_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/Credentials.php';
require_once dirname(__DIR__) . '/src/OAuthError.php';

$mysql = getenv('EOAS_TEST_DB_HOST') !== false;
$database = new Manager();
$database->addConnection($mysql ? [
    'driver' => getenv('EOAS_TEST_DB_DRIVER') ?: 'mysql',
    'host' => getenv('EOAS_TEST_DB_HOST'),
    'database' => 'evolution',
    'username' => 'evolution',
    'password' => 'eoas-demo-db',
    'prefix' => 'eoas_test_' . bin2hex(random_bytes(6)) . '_',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_520_ci',
    'engine' => 'MyISAM',
] : ['driver' => 'sqlite', 'database' => ':memory:']);
$connection = $database->getConnection();
$container = $database->getContainer();
$container->instance('db', $database->getDatabaseManager());
$container->bind('db.schema', static fn() => $database->getConnection()->getSchemaBuilder());
Facade::setFacadeApplication($container);
$migration = require dirname(__DIR__) . '/database/migrations/2026_12_09_000001_create_eoas_credentials.php';
$engineMigration = require dirname(__DIR__) . '/database/migrations/2026_12_09_000002_verify_eoas_credentials_engine.php';
register_shutdown_function(static fn() => $migration->down());
$migration->up();
$migration->up();
$engineMigration->up();

function verify(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rejects(Closure $operation, string $expected): void
{
    try {
        $operation();
    } catch (OAuthError $error) {
        verify($error->error === $expected, 'Unexpected OAuth error: ' . $error->error);

        return;
    }
    throw new RuntimeException('Expected ' . $expected);
}

$creds = new Credentials();
$resource = 'https://example.test/mcp/content';
$redirect = 'https://example.test/callback';
$verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
$challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
verify(Credentials::verifies($challenge, $verifier), 'RFC 7636 S256 example');
$grant = ['user_id' => 7, 'client_id' => 'test', 'resource' => $resource, 'scopes' => 'mcp:read mcp:call'];
$code = $creds->code($grant, $redirect, $challenge);
rejects(fn() => $creds->exchange('code', $code, 'different', $resource, $redirect, $verifier), 'invalid_grant');
rejects(fn() => $creds->exchange('code', $code, 'test', null, $redirect, $verifier), 'invalid_target');
rejects(fn() => $creds->exchange('code', $code, 'test', strtoupper($resource), $redirect, $verifier), 'invalid_target');
rejects(fn() => $creds->exchange('code', $code, 'test', $resource, $redirect, 'short'), 'invalid_grant');
rejects(fn() => $creds->exchange('code', $code, 'test', $resource, $redirect . '/other', $verifier), 'invalid_grant');
$tokens = $creds->exchange('code', $code, 'test', $resource, $redirect, $verifier);
verify((int)$creds->access($tokens['access_token'], $resource)->user_id === 7, 'Access token identifies manager');
verify($creds->access($tokens['access_token'], $resource . '/other') === null, 'Audience isolation');
foreach ([strtoupper($resource), $resource . ' ', str_replace('content', 'cóntent', $resource)] as $variant) {
    if ($mysql) {
        verify($connection->table('eoas_credentials')->where('resource', $variant)->exists(), 'Fixture uses a collation that equates the variant');
    }
    verify($creds->access($tokens['access_token'], $variant) === null, 'Access tokens require an exact audience');
}
verify($creds->access($tokens['refresh_token'], $resource) === null, 'Refresh token cannot act as bearer');
$rotated = $creds->exchange('refresh', $tokens['refresh_token'], 'test', $resource, null, null);
verify($rotated['refresh_token'] !== $tokens['refresh_token'], 'Refresh rotation');
rejects(fn() => $creds->exchange('refresh', $tokens['refresh_token'], 'test', $resource, null, null), 'invalid_grant');
verify($creds->access($rotated['access_token'], $resource) === null, 'Refresh replay revokes the family');

$code = $creds->code($grant, $redirect, $challenge);
$tokens = $creds->exchange('code', $code, 'test', $resource, $redirect, $verifier);
$creds->revoke($tokens['refresh_token'], 'other-client');
verify($creds->access($tokens['access_token'], $resource) !== null, 'Foreign client cannot revoke');
$creds->revoke($tokens['refresh_token'], 'test');
verify($creds->access($tokens['access_token'], $resource) === null, 'Owning client can revoke');
verify(!str_contains($database->getConnection()->table('eoas_credentials')->get()->toJson(), 'eoas_'), 'No plaintext credentials persisted');

$code = $creds->code($grant, $redirect, $challenge);
$connection->beginTransaction();
try {
    $rolledBack = $creds->exchange('code', $code, 'test', $resource, $redirect, $verifier);
} finally {
    $connection->rollBack();
}
verify($creds->access($rolledBack['access_token'], $resource) === null, 'Rollback removes issued credentials');
$creds->exchange('code', $code, 'test', $resource, $redirect, $verifier);

if ($mysql) {
    $name = $connection->getTablePrefix() . 'eoas_credentials';
    $connection->statement("ALTER TABLE `$name` ENGINE = MyISAM");
    foreach ([
        fn() => $migration->up(),
        fn() => $engineMigration->up(),
        fn() => $creds->code($grant, $redirect, $challenge),
        fn() => $creds->access($tokens['access_token'], $resource),
        fn() => $creds->exchange('refresh', $tokens['refresh_token'], 'test', $resource, null, null),
        fn() => $creds->revoke($tokens['refresh_token'], 'test'),
    ] as $operation) {
        try {
            $operation();
        } catch (RuntimeException $error) {
            verify(str_contains($error->getMessage(), 'use InnoDB'), 'Unexpected storage error: ' . $error->getMessage());
            continue;
        }
        throw new RuntimeException('MyISAM must fail closed');
    }
}

echo "OAuth credentials tests passed\n";
