<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\Credentials;
use EvolutionCMS\eOpenAuthServer\OAuthError;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;

require getenv('EVO_CORE_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
foreach (['Credentials', 'OAuthError', 'AppCatalog', 'ClientStore', 'ClientRegistry'] as $class) {
    require_once dirname(__DIR__) . "/src/$class.php";
}

/** Declared before Evo's own helper, so config() uses the test container. */
function evo(): Container
{
    return Container::getInstance();
}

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
Container::setInstance($container);
$settings = new Config(['database' => $container['config']['database'] ?? []]);
foreach (['database.fetch', 'database.default', 'database.connections'] as $key) {
    $settings->set($key, $container['config'][$key]);
}
$configured = ['test' => ['name' => 'Test', 'redirect_uris' => ['https://example.test/callback']]];
$settings->set('cms.settings.eOpenAuthServer.clients', $configured);
$container->instance('config', $settings);
$migration = require dirname(__DIR__) . '/database/migrations/2026_12_09_000001_create_eoas_credentials.php';
$engineMigration = require dirname(__DIR__) . '/database/migrations/2026_12_09_000002_verify_eoas_credentials_engine.php';
register_shutdown_function(static fn() => $migration->down());
$migration->up();
$migration->up();
$engineMigration->up();
$usageMigration = require dirname(__DIR__) . '/database/migrations/2026_12_15_000003_add_eoas_credentials_usage.php';
$usageMigration->up();
$usageMigration->down();
$usageMigration->up();
$usageMigration->up();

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
$settings->set('cms.settings.eOpenAuthServer.clients', ['test' => []]);
verify($creds->access($tokens['access_token'], $resource) === null, 'A token stops with its client');
$settings->set('cms.settings.eOpenAuthServer.clients', $configured);
verify($creds->access($tokens['access_token'], $resource) !== null, 'and works again with it');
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

// The last use is stored at most once a minute, and a failed write does not refuse the token.
$rows = static fn() => $connection->table('eoas_credentials');
$issue = static fn(array $change = []): array => $creds->exchange('code', $creds->code($change + $grant, $redirect, $challenge),
    'test', $resource, $redirect, $verifier);
$tokens = $issue();
$access = $rows()->where('digest', hash('sha256', $tokens['access_token']));
verify(abs((clone $access)->value('created_at') - time()) <= 5 && (clone $access)->value('last_used_at') === null, 'A new token is unused');
verify($creds->access($tokens['access_token'], $resource . '/other') === null && (clone $access)->value('last_used_at') === null, 'A refused call is no use');
foreach ([[null, true], [time() - 30, false], [time() - 61, true]] as [$previous, $updated]) {
    (clone $access)->update(['last_used_at' => $previous]);
    verify($creds->access($tokens['access_token'], $resource) !== null, 'Token works');
    $used = (clone $access)->value('last_used_at');
    verify($updated ? abs($used - time()) <= 5 : (int)$used === $previous, 'Last use after ' . json_encode($previous));
}
(clone $access)->update(['last_used_at' => null]);
$failing = '';
$failed = 0;
$connection->beforeExecuting(static function (string $query) use (&$failing, &$failed): void {
    if ($failing !== '' && str_starts_with(strtolower($query), $failing)) {
        $failed++;
        throw new RuntimeException('Read-only database');
    }
});
$failing = 'update';
verify($creds->access($tokens['access_token'], $resource) !== null && $failed === 1, 'A failed write does not refuse the token');
$failing = '';

// Rows that expired over 30 days ago are removed, but never the root of a connection that is still alive.
$rows()->delete();
$old = time() - 31 * 86400;
$alive = $issue();
$family = $rows()->value('family');
$rows()->where('kind', '<>', 'refresh')->update(['expires_at' => $old]);
$issue();
$rows()->where('family', '<>', $family)->update(['expires_at' => $old]);
$recent = $issue();
$rows()->where('digest', hash('sha256', $recent['access_token']))->update(['expires_at' => time() - 29 * 86400]);
$issue();
$issue();
verify($rows()->where('family', $family)->orderBy('kind')->pluck('kind')->all() === ['code', 'refresh'], 'The live connection keeps its root');
verify($rows()->where('expires_at', '<=', $old)->where('family', '<>', $family)->count() === 0, 'Dead connections are removed completely');
verify($rows()->where('digest', hash('sha256', $recent['access_token']))->exists(), 'Recently expired rows stay');
verify(isset($creds->exchange('refresh', $alive['refresh_token'], 'test', $resource, null, null)['access_token']), 'An old connection still refreshes');
$code = $creds->code($grant, $redirect, $challenge);
$rows()->where('digest', '<>', hash('sha256', $code))->update(['expires_at' => $old]);
$before = $failed;
$failing = 'delete';
verify(isset($creds->exchange('code', $code, 'test', $resource, $redirect, $verifier)['access_token']) && $failed > $before,
    'A failed clean-up does not refuse the exchange');
$failing = '';
$insert = [];
foreach (range(1, 600) as $number) {
    $insert[] = ['digest' => hash('sha256', "old-$number"), 'family' => hash('sha256', "old-$number"), 'kind' => 'access', 'client_id' => 'test',
        'user_id' => 7, 'resource' => $resource, 'scopes' => 'mcp:read', 'expires_at' => $old];
}
$rows()->delete();
foreach (array_chunk($insert, 50) as $chunk) {
    $rows()->insert($chunk);
}
$issue();
verify($rows()->where('expires_at', $old)->count() === 100, 'One exchange removes a limited number of rows');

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
