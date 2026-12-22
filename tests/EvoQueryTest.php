<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\Controller;
use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
use EvolutionCMS\eOpenAuthServer\SignInReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

require __DIR__ . '/bootstrap.php';

// Evo runs htmlspecialchars() over QUERY_STRING. Its Apache rule adds the route as the first parameter, and its nginx rule
// (index.php?q=$1&$args) also repeats all the others.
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
$registry->register('/mcp/content', 'Site content', ['mcp:read' => 'Read'], ['mcp:read'], static fn(): array => ['mcp:read']);
app()->instance(ResourceRegistry::class, $registry);
$controller = app(Controller::class);
$client = 'https://chatgpt.com/oauth/client.json';
$callback = 'https://chatgpt.com/connector/oauth/abc';
(new ClientStore())->saveDocument($client, 'chatgpt', 'ChatGPT', [$callback], time() + 3600);
$session = new Store('test', new ArraySessionHandler(10));
$rewrites = ['Apache' => static fn(string $query): string => "q=oauth/authorize&$query",
    'nginx' => static fn(string $query): string => "q=/oauth/authorize&$query&$query"];
$rewrite = $rewrites['Apache'];
$send = static function (string $extra = '', string $method = 'GET', array $form = []) use ($controller, $origin, $client, $callback, $session, &$rewrite) {
    $query = http_build_query(['client_id' => $client, 'redirect_uri' => $callback, 'response_type' => 'code', 'resource' => "$origin/mcp/content",
        'state' => 'a b', 'code_challenge_method' => 'S256', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM']) . $extra;
    $request = Request::create("$origin/oauth/authorize?$query", $method, $form);
    $request->server->set('QUERY_STRING', htmlspecialchars($rewrite($query), ENT_QUOTES));
    $request->setLaravelSession($session);

    return [$controller->authorize($request), $query];
};

foreach ($rewrites as $server => $rewrite) {
    $_SESSION = [];
    [$response, $query] = $send('', 'POST', ['decision' => 'sign_in']);
    $_SESSION['mgrValidated'] = 1;
    verify(SignInReturn::take($origin) === "$origin/oauth/authorize?$query", "$server: The return address is the request as the client sent it");

    $_SESSION = ['mgrValidated' => 1, 'mgrInternalKey' => 7];
    [$response] = $send('&resource=' . rawurlencode("$origin/mcp/content"));
    verify($response instanceof RedirectResponse && str_contains($response->getTargetUrl(), 'error=invalid_target'), "$server: A repeated resource is refused");
    [$response] = $send();
    verify(str_contains($response->getContent(), 'name="nonce"'), "$server: A single resource is approved");
}
echo "EvoQueryTest passed\n";
