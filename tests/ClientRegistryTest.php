<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\ClientRegistry;
use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\Credentials;
use EvolutionCMS\eOpenAuthServer\ManualClients;

require __DIR__ . '/bootstrap.php';

$connection = boot([])->getConnection();
$apps = new AppCatalog();
$store = new ClientStore();
$clients = new ClientRegistry();
$manuals = new ManualClients();
$callback = 'https://config.example.test/cb';

config()->set('cms.settings.eOpenAuthServer.clients', [
    'configured' => ['name' => 'Configured', 'redirect_uris' => [$callback, 'http://127.0.0.1:8390/callback'], 'app' => ['callbacks' => []]],
    'broken' => ['name' => 'Broken'],
]);
// The tables do not exist yet: configured clients must not need them.
$client = $clients->find('configured');
verify($client['auth_methods'] === ['none'] && $clients->allowsRedirect($client, $callback), 'Configured client does not depend on applications');
verify(!$clients->allowsRedirect($client, $callback . '/'), 'Configured callback is exact');
verify(!$clients->allowsRedirect($client, 'http://127.0.0.1:8390/callback'), 'Configured loopback still needs the development flag');
verify($clients->find('broken') === null, 'Invalid configured client is not looked up in the database');
$clients->markUsed('configured');

migrate('2026_12_15_000001_create_eoas_apps_and_clients');
verify($clients->find('missing') === null, 'Unknown client');

$uri = 'https://chatgpt.com/connector/oauth/abc';
$public = $store->create('dcr', 'chatgpt', 'Trust me', [$uri], ['none']);
$client = $clients->find($public['client_id']);
verify($public['client_secret'] === null && $client['auth_methods'] === ['none'], 'Public client');
verify($client['name'] === 'ChatGPT' && $client['client_name'] === 'Trust me', 'The allowlisted name wins over the claimed one');
verify($clients->allowsRedirect($client, $uri), 'Registered callback');
verify(!$clients->allowsRedirect($client, 'https://chatgpt.com/connector/oauth/abd'), 'Same application, other callback');
verify($clients->find(strtoupper($public['client_id'])) === null, 'Client id is case-sensitive');

$foreign = $store->create('dcr', 'chatgpt', '', ['https://evil.example.test/cb'], ['none']);
verify(!$clients->allowsRedirect($clients->find($foreign['client_id']), 'https://evil.example.test/cb'),
    'A stored callback still has to belong to the application');

verify($client['owner'] === null && ClientRegistry::allowsUser($client, 8), 'Managers share a registered client');
$ownerless = $store->create('manual', 'gemini', '', ['https://vertexaisearch.cloud.google.com/oauth-redirect'], ['client_secret_post']);
verify($clients->find($ownerless['client_id']) === null, 'Manual client without an owner');

migrate('2026_12_09_000001_create_eoas_credentials');
migrate('2026_12_15_000003_add_eoas_credentials_usage');
$credentials = new Credentials();
$resource = 'https://site.example.test/mcp/content';
$code = $credentials->code(['client_id' => $public['client_id'], 'user_id' => 7, 'resource' => $resource, 'scopes' => 'mcp:read'],
    $uri, 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
$token = $credentials->exchange('code', $code, $public['client_id'], $resource, $uri, 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk')['access_token'];
verify($credentials->access($token, $resource) !== null, 'Token of an enabled application');
$apps->setEnabled('chatgpt', false);
verify($clients->find($public['client_id']) === null, 'Client of a disabled application');
verify($credentials->access($token, $resource) === null, 'Disabling an application stops issued access tokens');
$apps->setEnabled('chatgpt', true);
verify($credentials->access($token, $resource) !== null, 'Enabling it again restores them');
verify($clients->find($public['client_id']) !== null, 'Client returns with its application');

$loopback = $store->create('dcr', 'github', '', ['http://127.0.0.1:33418/'], ['none']);
verify($clients->allowsRedirect($clients->find($loopback['client_id']), 'http://127.0.0.1:33418/'), 'Loopback listed by the application');

$manual = $manuals->createForUser(7, 'gemini', [], 'Office');
$client = $clients->find($manual['client_id']);
verify($client['redirect_uris'] === ['https://vertexaisearch.cloud.google.com/oauth-redirect'], 'Manual client gets exact callbacks only');
verify($client['owner'] === 7 && ClientRegistry::allowsUser($client, 7) && !ClientRegistry::allowsUser($client, 8), 'Manual client has an owner');
verify(password_verify($manual['client_secret'], $client['secret_hash']), 'Manual client secret');
verify(!str_contains($connection->table('eoas_clients')->get()->toJson(), $manual['client_secret']), 'No plaintext secret persisted');
$site = 'https://global.consent.azure-apim.net/redirect/';
$explicit = $manuals->createForUser(7, 'copilot', [$site . 'site']);
verify($clients->find($explicit['client_id'])['redirect_uris'] === [$site . 'site'], 'Manual client with a callback');
rejects(fn() => $manuals->createForUser(7, 'copilot'), 'redirect_uris: required', 'Application without exact callbacks');
rejects(fn() => $manuals->createForUser(7, 'copilot', [$site . '*']), 'redirect_uris: invalid', 'Pattern as a callback');
rejects(fn() => $manuals->createForUser(7, 'gemini', [$uri]), 'redirect_uris: invalid', 'Callback of another application');
rejects(fn() => $manuals->createForUser(7, 'missing'), 'app: unknown', 'Unknown application');

$custom = $apps->add('Custom', ['https://app.example.test/cb']);
$orphan = $manuals->createForUser(7, $custom);
$connection->table('eoas_apps')->where('app_key', $custom)->delete();
verify($clients->find($orphan['client_id']) === null, 'Client of a removed application');

$clients->markUsed($public['client_id']);
$clients->markUsed($manual['client_id']);
$connection->table('eoas_clients')->whereNotNull('expires_at')->update(['expires_at' => time() - 1]);
verify($clients->find($loopback['client_id']) === null, 'Unused registration expires');
$store->purgeUnused();
$left = $connection->table('eoas_clients')->pluck('client_id')->all();
verify(!array_intersect([$loopback['client_id'], $foreign['client_id']], $left), 'Unused registrations are purged');
verify(!array_diff([$public['client_id'], $manual['client_id'], $explicit['client_id']], $left), 'Used and manual clients are kept');
verify($connection->table('eoas_clients')->where('client_id', $manual['client_id'])->value('last_used_at') !== null, 'Use is recorded');

echo "Client registry tests passed\n";
