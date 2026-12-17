<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\Connections;
use EvolutionCMS\eOpenAuthServer\Credentials;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000001_create_eoas_apps_and_clients',
    '2026_12_15_000002_add_eoas_clients_fresh_until', '2026_12_15_000003_add_eoas_credentials_usage'])->getConnection();
$rows = static fn() => $connection->table('eoas_credentials');

$apps = new AppCatalog();
$creds = new Credentials();
$connections = new Connections();
$chatgpt = 'https://chatgpt.com/oauth/client.json';
$uri = 'https://chatgpt.com/connector/oauth/abc';
$resource = 'https://site.example.test/mcp/content';
(new ClientStore())->saveDocument($chatgpt, 'chatgpt', 'Claims to be something else', [$uri], time() + 300);

$connect = static function (int $user, string $scopes, string $client = '', string $redirect = '') use ($creds, $chatgpt, $uri, $resource): array {
    $code = $creds->code(['client_id' => $client ?: $chatgpt, 'user_id' => $user, 'resource' => $resource, 'scopes' => $scopes],
        $redirect ?: $uri, 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');

    return $creds->exchange('code', $code, $client ?: $chatgpt, $resource, $redirect ?: $uri, 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk');
};
$family = static fn(array $tokens): string => $rows()->where('digest', hash('sha256', $tokens['refresh_token']))->value('family');
$works = static fn(array $tokens): bool => $creds->access($tokens['access_token'], $resource) !== null;
$refresh = static fn(array $tokens): array => $creds->exchange('refresh', $tokens['refresh_token'], $chatgpt, $resource, null, null);

verify($connections->forUser(7) === [], 'No connections');
$creds->code(['client_id' => $chatgpt, 'user_id' => 7, 'resource' => $resource, 'scopes' => 'mcp:read'], $uri, str_repeat('a', 43));
verify($connections->forUser(7) === [], 'An approval that was never completed is not a connection');

// Two managers share the client_id of one document; the first one has connected two chats.
$first = $connect(7, 'mcp:read mcp:call');
$second = $connect(7, 'mcp:read');
$other = $connect(8, 'mcp:read mcp:call mcp:write');
$rows()->where('family', $family($first))->where('kind', 'code')->update(['created_at' => time() - 600]);

$list = $connections->forUser(7);
verify(array_column($list, 'family') === [$family($second), $family($first)], 'Own connections, newest first');
$entry = $list[1];
$expires = $entry['expires_at'];
unset($entry['expires_at']);
verify($entry === [
    'family' => $family($first), 'client_id' => $chatgpt, 'app' => 'chatgpt', 'app_name' => 'ChatGPT', 'host' => 'chatgpt.com',
    'resource' => $resource, 'scopes' => ['mcp:read', 'mcp:call'], 'connected_at' => $entry['connected_at'], 'last_used_at' => null,
], 'Description of a connection');
verify(abs($expires - time() - 2592000) <= 5 && abs($entry['connected_at'] - time() + 600) <= 5, 'Times of a connection');
verify(array_column($connections->forUser(8), 'scopes') === [['mcp:read', 'mcp:call', 'mcp:write']], 'Another manager has other permissions');

verify($works($first), 'Token works');
$list = $connections->forUser(7);
verify(abs($list[1]['last_used_at'] - time()) <= 5 && $list[0]['last_used_at'] === null, 'Use is counted separately');
$rotated = $refresh($first);
$list = $connections->forUser(7);
verify(count($list) === 2 && $list[1]['family'] === $family($first) && $list[1]['last_used_at'] !== null
    && abs($list[1]['connected_at'] - time() + 600) <= 5, 'A refresh keeps the connection');

// Only the owner can end a connection, and only that one.
verify(!$connections->revokeForUser(8, $family($first)) && $works($rotated), 'Foreign manager');
foreach (['', 'x', '%', strtoupper($family($first)), $family($first) . "\n", $family($first) . ' '] as $bad) {
    verify(!$connections->revokeForUser(7, $bad) && $works($rotated), 'Invalid identifier: ' . json_encode($bad));
}
verify($connections->revokeForUser(7, $family($first)), 'Owner');
verify(!$works($first) && !$works($rotated), 'Every access token of the connection stops');
rejects(fn() => $refresh($rotated), 'invalid_grant', 'Refresh after revocation');
verify(!$connections->revokeForUser(7, $family($first)), 'Repeated revocation');
verify($works($second) && $works($other), 'Other connections stay');
verify(array_column($connections->forUser(7), 'family') === [$family($second)] && count($connections->forUser(8)) === 1, 'Ended connections are not listed');

// A replayed refresh token ends its own connection only.
$refresh($second);
rejects(fn() => $refresh($second), 'invalid_grant', 'Replay');
verify($connections->forUser(7) === [] && $works($other) && isset($refresh($other)['access_token']), 'Replay stays within the connection');

// A refresh cleans up too, and removing the used access token keeps the time of the last use.
$quiet = $connect(10, 'mcp:read');
$stale = $rows()->where('digest', hash('sha256', $quiet['access_token']));
$usedAt = time() - 32 * 86400;
(clone $stale)->update(['last_used_at' => $usedAt, 'expires_at' => time() - 31 * 86400]);
$refresh($quiet);
verify(!(clone $stale)->exists(), 'A refresh removes long expired rows');
verify((int)$connections->forUser(10)[0]['last_used_at'] === $usedAt, 'The last use survives the clean-up');

$apps->setEnabled('chatgpt', false);
$list = $connections->forUser(8);
verify(count($list) === 1 && $list[0]['app_name'] === 'ChatGPT', 'A connection of a disabled application can still be seen');
verify($connections->revokeForUser(8, $list[0]['family']), 'and ended');
$apps->setEnabled('chatgpt', true);

config()->set('cms.settings.eOpenAuthServer.clients', ['site' => ['name' => 'Accounting', 'redirect_uris' => ['https://books.example.test/cb']]]);
$connect(9, 'mcp:read', 'site', 'https://books.example.test/cb');
$connect(9, 'mcp:read', 'gone', 'https://gone.example.test/cb');
$rows()->where('client_id', 'gone')->where('kind', 'code')->update(['created_at' => null, 'used_at' => time() - 900]);
$list = $connections->forUser(9);
verify([$list[0]['app'], $list[0]['app_name'], $list[0]['host']] === [null, 'Accounting', 'books.example.test'], 'Configured client');
verify([$list[1]['app'], $list[1]['app_name']] === [null, 'gone.example.test'], 'A removed client is named by its host');
verify(abs($list[1]['connected_at'] - time() + 900) <= 5, 'Rows without a creation time use the time of the exchange');

$rows()->where('client_id', 'site')->update(['expires_at' => time() - 1]);
$expired = $rows()->where('client_id', 'site')->value('family');
verify(array_column($connections->forUser(9), 'client_id') === ['gone'] && !$connections->revokeForUser(9, $expired), 'Expired connection');

echo "Connections tests passed\n";
