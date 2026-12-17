<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\Controller;
use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

require __DIR__ . '/bootstrap.php';

// A site whose addresses end with a slash makes clients send the resource with it.
boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000001_create_eoas_apps_and_clients',
    '2026_12_15_000002_add_eoas_clients_fresh_until', '2026_12_15_000003_add_eoas_credentials_usage']);
renderViews();
app()->instance('redirect', new class {
    public function away(string $url): RedirectResponse
    {
        return new RedirectResponse($url);
    }
});
$origin = 'https://site.example.test';
$registry = new ResourceRegistry();
$registry->register('/mcp/content', 'Site content', ['mcp:read' => 'Read', 'mcp:call' => 'Call'], ['mcp:read'], static fn(): array => ['mcp:read', 'mcp:call']);
app()->instance(ResourceRegistry::class, $registry);
$controller = app(Controller::class);
$client = 'https://chatgpt.com/oauth/client.json';
$callback = 'https://chatgpt.com/connector/oauth/abc';
(new ClientStore())->saveDocument($client, 'chatgpt', 'ChatGPT', [$callback], time() + 3600);
$_SESSION = ['mgrValidated' => 1, 'mgrInternalKey' => 7];
$session = new Store('test', new ArraySessionHandler(10));
$challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
$authorize = static function (string $resource, array $form = []) use ($controller, $origin, $client, $callback, $session, $challenge) {
    $query = http_build_query(['client_id' => $client, 'redirect_uri' => $callback, 'response_type' => 'code', 'resource' => $resource,
        'state' => 'xyz', 'code_challenge_method' => 'S256', 'code_challenge' => $challenge]);
    $request = Request::create("$origin/oauth/authorize/?$query", $form === [] ? 'GET' : 'POST', $form);
    $request->setLaravelSession($session);

    return $controller->authorize($request);
};
$token = static fn(array $form): array => $controller->token(Request::create("$origin/oauth/token/", 'POST', $form + ['client_id' => $client], [], [],
    ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($form + ['client_id' => $client])))->getData(true);

foreach (["$origin/mcp/content/", "$origin/mcp/content"] as $resource) {
    $page = $authorize($resource);
    verify(preg_match('~name="nonce" value="([a-f0-9]{64})"~', $page->getContent(), $nonce) === 1, "Approval page for $resource");
    $response = $authorize($resource, ['nonce' => $nonce[1], 'decision' => 'allow', 'scopes' => ['mcp:read']]);
    verify($response instanceof RedirectResponse, "Approved for $resource");
    parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $fields);
    verify(isset($fields['code']), "Code for $resource");
    $form = ['grant_type' => 'authorization_code', 'code' => $fields['code'], 'redirect_uri' => $callback,
        'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'];
    // The token is bound to the address of the metadata, never to the spelling that the client used.
    $tokens = $token($form + ['resource' => $resource]);
    verify(($tokens['scope'] ?? null) === 'mcp:read', "Token for $resource");
    verify($token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'resource' => "$origin/mcp/content/"])['scope'] === 'mcp:read', "Refresh for $resource");
}

// Other addresses are still refused: the slash is the only difference that is forgiven.
foreach (["$origin/mcp/content//", "$origin/mcp/other/", "$origin/", "$origin//mcp/content", "$origin/mcp/content/x/"] as $resource) {
    $response = $authorize($resource);
    verify($response instanceof RedirectResponse && str_contains($response->getTargetUrl(), 'error=invalid_target'), "Refused $resource");
}

// Metadata is the same with and without the slash that the router drops.
$metadata = $controller->resource(Request::create("$origin/oauth/resource/mcp/content/"), 'mcp/content')->getData(true);
verify($metadata['resource'] === "$origin/mcp/content", 'Resource metadata names the address without a slash');
echo "TrailingSlashTest passed\n";
