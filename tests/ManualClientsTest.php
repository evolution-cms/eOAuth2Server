<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\Connections;
use EvolutionCMS\eOpenAuthServer\Controller;
use EvolutionCMS\eOpenAuthServer\Credentials;
use EvolutionCMS\eOpenAuthServer\ManualClients;
use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000001_create_eoas_apps_and_clients',
    '2026_12_15_000002_add_eoas_clients_fresh_until', '2026_12_15_000003_add_eoas_credentials_usage'])->getConnection();
app()->instance(ResponseFactory::class, new class {
    public function view(string $view, array $data, int $status, array $headers): Response
    {
        return new Response((string)json_encode($data), $status, $headers);
    }
});
app()->instance('redirect', new class {
    public function away(string $url): RedirectResponse
    {
        return new RedirectResponse($url);
    }
});
$registry = new ResourceRegistry();
$registry->register('/mcp/content', 'Site content', ['mcp:read' => 'Read'], ['mcp:read'], static fn(int $user): array => ['mcp:read']);
app()->instance(ResourceRegistry::class, $registry);

$origin = 'https://site.example.test';
$resource = "$origin/mcp/content";
$uri = 'https://vertexaisearch.cloud.google.com/oauth-redirect';
$verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
$challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
$manuals = new ManualClients();
$credentials = new Credentials();
$connections = new Connections();
$controller = app(Controller::class);
$session = new Store('test', new ArraySessionHandler(10));

$mine = $manuals->createForUser(7, 'gemini', [], 'Office');
$spare = $manuals->createForUser(7, 'gemini');
$other = $manuals->createForUser(8, 'gemini', [], 'Other');
rejects(fn() => $manuals->createForUser(0, 'gemini'), 'user: invalid', 'Client without an owner');
rejects(fn() => $manuals->createForUser(7, 'chatgpt'), 'app: registration', 'An application that registers itself gets no manual client');
rejects(fn() => $manuals->createForUser(7, 'gemini', array_fill(0, 21, $uri)), 'redirect_uris: count', 'Too many callbacks');
$ids = static fn(array $list): array => array_column($list, 'client_id');
verify(count($manuals->forUser(7)) === 2 && $ids($manuals->forUser(8)) === [$other['client_id']] && $manuals->forUser(9) === [], 'Own clients only');
verify(count($manuals->all()) === 3, 'Administrators see every client');
verify(array_diff_key($manuals->forUser(8)[0], ['created_at' => 0]) === ['client_id' => $other['client_id'], 'user_id' => 8, 'app' => 'gemini',
    'name' => 'Other', 'redirect_uris' => [$uri], 'last_used_at' => null, 'app_name' => 'Google Gemini', 'enabled' => true], 'Listed fields');
(new AppCatalog())->setEnabled('gemini', false);
verify($manuals->forUser(8)[0]['enabled'] === false, 'Clients of a disabled application are listed');
rejects(fn() => $manuals->createForUser(7, 'gemini'), 'app: unknown', 'Disabled application');
(new AppCatalog())->setEnabled('gemini', true);

// Another manager cannot even see the approval, and a code issued in any other way is useless.
$authorize = static function (int $user, string $method = 'GET', array $form = []) use ($controller, $session, $origin, $resource, $uri, $challenge, $mine): Response {
    $_SESSION = ['mgrValidated' => 1, 'mgrInternalKey' => $user];
    $request = Request::create("$origin/oauth/authorize?" . http_build_query([
        'client_id' => $mine['client_id'], 'redirect_uri' => $uri, 'response_type' => 'code', 'resource' => $resource, 'state' => 'xyz',
        'code_challenge_method' => 'S256', 'code_challenge' => $challenge,
    ]), $method, $form);
    $request->setLaravelSession($session);

    return $controller->authorize($request);
};
$returned = static function (Response $response) use ($uri): array {
    verify($response instanceof RedirectResponse && str_starts_with($response->getTargetUrl(), "$uri?"), 'Returns to the callback');
    parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $fields);

    return $fields;
};
$token = static function (array $client, array $form) use ($controller, $origin): array {
    $form += ['client_id' => $client['client_id'], 'client_secret' => $client['client_secret']];

    return $controller->token(Request::create("$origin/oauth/token", 'POST', $form, [], [],
        ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($form)))->getData(true);
};
$exchange = static fn(array $client, string $code): array => $token($client, ['grant_type' => 'authorization_code', 'code' => $code,
    'resource' => $resource, 'redirect_uri' => $uri, 'code_verifier' => $verifier]);
$refresh = static fn(array $client, array $tokens): array => $token($client, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
$issue = static fn(array $client, int $user): string => $credentials->code(
    ['client_id' => $client['client_id'], 'user_id' => $user, 'resource' => $resource, 'scopes' => 'mcp:read'], $uri, $challenge);

verify($returned($authorize(8)) === ['error' => 'access_denied', 'iss' => $origin, 'state' => 'xyz'], 'Client of another manager');
$page = json_decode($authorize(7)->getContent(), true);
$approval = ['nonce' => $page['nonce'], 'decision' => 'allow', 'scopes' => ['mcp:read']];
verify($returned($authorize(8, 'POST', $approval))['error'] === 'access_denied', 'Approval by another manager');
$tokens = $exchange($mine, $returned($authorize(7, 'POST', $approval))['code']);
verify(isset($tokens['access_token']), 'The owner connects');
$tokens = $refresh($mine, $tokens);
verify(isset($tokens['access_token']), 'The owner refreshes');
verify($exchange($mine, $issue($mine, 8)) === ['error' => 'invalid_grant'], 'Code of another manager');
$foreign = $exchange($mine, $issue($mine, 7));
$connection->table('eoas_credentials')->where('digest', hash('sha256', $foreign['refresh_token']))->update(['user_id' => 8]);
verify($refresh($mine, $foreign) === ['error' => 'invalid_grant'], 'Refresh token of another manager');

// Deleting a client ends its connections, and nobody else's.
$kept = $exchange($spare, $issue($spare, 7));
$apart = $exchange($other, $issue($other, 8));
$pending = $issue($mine, 7);
foreach ([[8, $mine['client_id']], [7, $other['client_id']], [7, strtoupper($mine['client_id'])], [7, 'missing'], [0, $mine['client_id']]] as [$user, $id]) {
    verify(!$manuals->deleteForUser($user, $id), "Not a client of manager $user: $id");
}
$registered = (new ClientStore())->create('dcr', 'gemini', '', [$uri], ['none'])['client_id'];
verify(!$manuals->deleteForUser(7, $registered) && !$manuals->delete($registered), 'Registered clients are not manual');
verify(count($manuals->all()) === 3 && $credentials->access($tokens['access_token'], $resource) !== null, 'Refused deletions change nothing');
verify($manuals->deleteForUser(7, $mine['client_id']) && !$manuals->deleteForUser(7, $mine['client_id']), 'The owner deletes the client once');
verify($credentials->access($tokens['access_token'], $resource) === null, 'Access tokens are revoked');
verify($connection->table('eoas_credentials')->where('client_id', $mine['client_id'])->whereNull('revoked_at')->count() === 0, 'Refresh tokens and codes are revoked');
verify($exchange($mine, $pending) === ['error' => 'invalid_client'], 'The secret stops working');
verify($credentials->access($kept['access_token'], $resource) !== null && isset($refresh($other, $apart)['access_token']), 'Other clients keep working');
verify(count($connections->forUser(7)) === 1, 'The connection is gone from the list');
verify($manuals->delete($other['client_id']) && $connections->forUser(8) === [] && $ids($manuals->all()) === [$spare['client_id']],
    'Administrators delete a client of any manager');

echo "Manual clients tests passed\n";
