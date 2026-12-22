<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\ClientDocumentFetcher;
use EvolutionCMS\eOpenAuthServer\ClientRegistry;
use EvolutionCMS\eOpenAuthServer\Controller;
use EvolutionCMS\eOpenAuthServer\Credentials;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as Cache;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000003_add_eoas_credentials_usage'])->getConnection();

// The host serves one document per URL; "requests" counts the downloads.
$host = new class {
    public array $documents = [];
    public array $headers = [];
    public array $addresses = ['104.18.32.47'];
    public int $status = 200;
    public int $requests = 0;
};
app()->instance(ClientDocumentFetcher::class, new ClientDocumentFetcher(
    static fn(): array => $host->addresses,
    static function (array $options, Closure $header, Closure $body) use ($host): int {
        $host->requests++;
        foreach ($host->headers as $line) {
            $header($line . "\r\n");
        }
        $body($host->documents[$options[CURLOPT_URL]] ?? '');

        return $host->status;
    },
));
app()->instance(ResponseFactory::class, new class {
    public function view(string $view, array $data, int $status, array $headers): JsonResponse
    {
        return new JsonResponse($data, $status, $headers);
    }
});
app()->instance('redirect', new class {
    public function away(string $url): RedirectResponse
    {
        return new RedirectResponse($url);
    }
});

$controller = app(Controller::class);
$origin = 'https://site.example.test';
$supported = static fn(): bool => $controller->metadata(Request::create("$origin/oauth/metadata"))
    ->getData(true)['client_id_metadata_document_supported'];
verify($supported() === false, 'Discovery works before the migration');
migrate('2026_12_15_000001_create_eoas_apps_and_clients');
migrate('2026_12_15_000002_add_eoas_clients_fresh_until');

$apps = new AppCatalog();
$clients = new ClientRegistry();
verify($supported() === true, 'Client documents are advertised');
verify(!in_array('private_key_jwt', $controller->metadata(Request::create("$origin/oauth/metadata"))
    ->getData(true)['token_endpoint_auth_methods_supported'], true), 'private_key_jwt is not advertised');
foreach (['chatgpt', 'claude', 'grok', 'github'] as $key) {
    $apps->setEnabled($key, false);
}
verify($supported() === false, 'No enabled application has a document host');
foreach (['chatgpt', 'claude', 'grok', 'github'] as $key) {
    $apps->setEnabled($key, true);
}

$chatgpt = 'https://chatgpt.com/oauth/client.json';
$claude = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
$uri = 'https://chatgpt.com/connector/oauth/abc';
$claudeUri = 'https://claude.ai/api/mcp/auth_callback';
$document = [
    'client_id' => $chatgpt,
    'client_name' => 'Claims to be something else',
    'redirect_uris' => [$uri, 'https://elsewhere.example.test/cb'],
    'token_endpoint_auth_method' => 'private_key_jwt',
    'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
    'jwks_uri' => 'https://chatgpt.com/oauth/jwks.json',
    'logo_uri' => 'https://chatgpt.com/logo.png',
];
$serve = static function (array|string $document, string $url = '') use ($host, $chatgpt): void {
    $host->documents[$url ?: $chatgpt] = is_string($document) ? $document : json_encode($document);
};
$authorize = static function (string $id, string $redirect, string $ip = '') use ($controller, $origin): Response {
    static $next = 0;
    $query = http_build_query(['client_id' => $id, 'redirect_uri' => $redirect]);

    return $controller->authorize(Request::create("$origin/oauth/authorize?$query", 'GET', [], [], [],
        ['REMOTE_ADDR' => $ip ?: '2001:db8::' . dechex(++$next)]));
};
// Without a resource an accepted client is sent back to its callback with invalid_target.
$accepted = static fn(Response $response, string $redirect): bool => $response instanceof RedirectResponse
    && str_starts_with($response->getTargetUrl(), "$redirect?error=invalid_target&");
$refused = static fn(Response $response, int $status = 400): bool => $response instanceof JsonResponse
    && $response->getStatusCode() === $status && isset($response->getData(true)['error']);
$forget = static function () use ($connection, $host): void {
    $connection->table('eoas_clients')->delete();
    app()->instance(RateLimiter::class, new RateLimiter(new Cache(new ArrayStore())));
    Facade::clearResolvedInstance(RateLimiter::class);
    [$host->requests, $host->status, $host->headers, $host->addresses] = [0, 200, [], ['104.18.32.47']];
};
$expire = static fn() => $connection->table('eoas_clients')->update(['fresh_until' => time() - 1]);

$serve($document);
verify($accepted($authorize($chatgpt, $uri), $uri) && $host->requests === 1, 'Client of a document');
$client = $clients->find($chatgpt);
verify($client['name'] === 'ChatGPT' && $client['auth_methods'] === ['none'] && $client['secret_hash'] === null, 'Public client with the allowlisted name');
verify($client['redirect_uris'] === [$uri], 'Only callbacks of the application are kept');
verify($accepted($authorize($chatgpt, $uri), $uri) && $host->requests === 1, 'A fresh copy is not downloaded again');
verify($refused($authorize($chatgpt, $uri . 'd')), 'Callback missing from the document');
verify($refused($authorize($chatgpt, 'https://elsewhere.example.test/cb')), 'Callback of nobody');

$serve(['client_id' => $claude, 'client_name' => 'Claude', 'redirect_uris' => [$claudeUri], 'token_endpoint_auth_method' => 'none'], $claude);
verify($accepted($authorize($claude, $claudeUri), $claudeUri), 'Document with the method "none" only');

// The document that grok.com publishes, with callbacks on loopback that nobody can use here.
$grok = 'https://grok.com/oauth/mcp-client.json';
$grokUris = ['https://grok.com/connectors-oauth-exchange-code/', 'https://console.x.ai/connectors-oauth-exchange-code/'];
$serve(['client_id' => $grok, 'client_name' => 'Grok', 'redirect_uris' => [...$grokUris, 'http://localhost:8787/callback', 'http://127.0.0.1:8787/callback'],
    'token_endpoint_auth_method' => 'none'], $grok);
verify($accepted($authorize($grok, $grokUris[0]), $grokUris[0]) && $clients->find($grok)['redirect_uris'] === $grokUris, 'Document of Grok');
verify($refused($authorize($grok, 'http://localhost:8787/callback')), 'Loopback callback of Grok');

// Failures keep a valid copy, and are not repeated for a minute.
foreach ([
    'network' => static fn() => $host->status = 0,
    'redirect' => static fn() => $host->status = 302,
    'private address' => static fn() => $host->addresses = ['104.18.32.47', '10.0.0.1'],
    'invalid document' => static fn() => $serve('{'),
] as $name => $break) {
    $forget();
    $serve($document);
    $authorize($chatgpt, $uri);
    $expire();
    $break();
    $before = $host->requests;
    verify($accepted($authorize($chatgpt, $uri), $uri) && $clients->find($chatgpt) !== null, "Copy survives a failure: $name");
    $tried = $host->requests;
    verify($accepted($authorize($chatgpt, $uri), $uri) && $host->requests === $tried && $tried - $before <= 1, "Failure is remembered: $name");

    $connection->table('eoas_clients')->delete();
    app(RateLimiter::class)->clear('eoas.cimd-failed.' . hash('sha256', $chatgpt));
    verify($refused($authorize($chatgpt, $uri)) && $clients->find($chatgpt) === null, "No copy: $name");
    $tried = $host->requests;
    verify($refused($authorize($chatgpt, $uri)) && $host->requests === $tried, "Failure without a copy is remembered: $name");
}

foreach ([
    'foreign client_id' => ['client_id' => $claude] + $document,
    'client_id with another spelling' => ['client_id' => 'https://chatgpt.com/oauth/Client.json'] + $document,
    'missing client_id' => array_diff_key($document, ['client_id' => 1]),
    'missing name' => array_diff_key($document, ['client_name' => 1]),
    'invisible name' => ['client_name' => "\u{202e}"] + $document,
    'name type' => ['client_name' => ['x']] + $document,
    'foreign callback' => ['redirect_uris' => ['https://evil.example.test/cb']] + $document,
    'callback of another application' => ['redirect_uris' => [$claudeUri]] + $document,
    'no callbacks' => ['redirect_uris' => []] + $document,
    'callback type' => ['redirect_uris' => [$uri, 1]] + $document,
    'callback object' => ['redirect_uris' => ['a' => $uri]] + $document,
    'private_key_jwt only' => ['token_endpoint_auth_methods_supported' => ['private_key_jwt']] + $document,
    'no methods' => array_diff_key($document, ['token_endpoint_auth_method' => 1, 'token_endpoint_auth_methods_supported' => 1]),
    'list' => '[]',
    'text' => '"x"',
    'empty' => '',
    'too large' => $document + ['x' => str_repeat('a', 65536)],
] as $name => $bad) {
    $forget();
    $serve($bad);
    verify($refused($authorize($chatgpt, $uri)) && $host->requests === 1 && $clients->find($chatgpt) === null, "Refused document: $name");
}

$serve($document);
foreach ([
    [[], 300],
    [['Cache-Control: public, max-age=3600'], 3600],
    [['Cache-Control: max-age=10'], 300],
    [['Cache-Control: max-age=99999999999999999999'], 86400],
    [['Cache-Control: max-age=3600, no-cache'], 300],
    [['Cache-Control: s-maxage=7200'], 300],
    [['Expires: ' . gmdate('D, d M Y H:i:s', time() + 7200) . ' GMT'], 7200],
    [['Cache-Control: max-age=3600', 'Expires: 0'], 3600],
    [['Expires: never'], 300],
] as [$headers, $seconds]) {
    $forget();
    $host->headers = $headers;
    $authorize($chatgpt, $uri);
    $fresh = $connection->table('eoas_clients')->value('fresh_until') - time();
    verify(abs($fresh - $seconds) <= 5, 'Freshness of ' . json_encode($headers) . ": $fresh");
}

$forget();
$authorize($chatgpt, $uri);
$expire();
$moved = 'https://chatgpt.com/connector/oauth/moved';
$serve(['redirect_uris' => [$moved]] + $document);
verify($accepted($authorize($chatgpt, $moved), $moved) && $refused($authorize($chatgpt, $uri))
    && $connection->table('eoas_clients')->count() === 1, 'A valid document replaces the copy');
$serve($document);

// Nothing but an allowed document URL causes a request.
$forget();
foreach (['unknown', 'https://evil.example.test/c', 'https://chatgpt.com.evil.test/c', 'https://chatgpt.com/c?x=1', 'http://127.0.0.1:8390/c'] as $id) {
    verify($refused($authorize($id, $uri)), "Unknown client: $id");
}
$long = 'https://chatgpt.com/' . str_repeat('a', 172);
verify(str_contains($authorize($long, $uri)->getData(true)['error'], '191'), 'Long client id has its own message');
config()->set('cms.settings.eOpenAuthServer.clients', [$chatgpt => ['name' => 'Configured', 'redirect_uris' => [$uri]]]);
verify($accepted($authorize($chatgpt, $uri), $uri), 'Configured client wins over a document');
config()->set('cms.settings.eOpenAuthServer.clients', []);
$apps->setEnabled('chatgpt', false);
verify($refused($authorize($chatgpt, $uri)) && $host->requests === 0, 'Nothing is downloaded');
$apps->setEnabled('chatgpt', true);

// Downloads are limited by address; a stored copy still works over the limit.
$authorize($chatgpt, $uri);
$expire();
foreach (range(1, 10) as $number) {
    verify($refused($authorize("https://chatgpt.com/missing/$number", $uri, '203.0.113.9')), 'Within the limit');
}
$before = $host->requests;
verify($refused($authorize('https://chatgpt.com/missing/11', $uri, '203.0.113.9'), 429), 'Downloads are limited by address');
verify($accepted($authorize($chatgpt, $uri, '203.0.113.9'), $uri) && $host->requests === $before, 'Stale copy is used over the limit');

// Tokens work without the network, even when the copy is stale.
$form = static fn(array $form): JsonResponse => $controller->token(Request::create("$origin/oauth/token", 'POST',
    $form + ['client_id' => $chatgpt], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '192.0.2.1'], http_build_query($form)));
$resource = "$origin/mcp/content";
$code = (new Credentials())->code(['client_id' => $chatgpt, 'user_id' => 7, 'resource' => $resource, 'scopes' => 'mcp:read'],
    $uri, 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
$tokens = $form(['grant_type' => 'authorization_code', 'code' => $code, 'resource' => $resource, 'redirect_uri' => $uri,
    'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'])->getData(true);
verify(isset($tokens['access_token']), 'Code exchange');
$refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];
$apps->setEnabled('chatgpt', false);
verify($form($refresh)->getStatusCode() === 401, 'Disabled application');
$apps->setEnabled('chatgpt', true);
verify($form($refresh)->getStatusCode() === 200, 'Enabled application');
verify($form(['client_id' => 'https://chatgpt.com/other'] + $refresh)->getStatusCode() === 401, 'Unknown document URL');
verify($host->requests === $before, 'The token endpoint never uses the network');

// Plain http needs the development flag and a loopback host listed by an application.
$local = 'http://127.0.0.1:8390/client.json';
$localUri = 'http://127.0.0.1:8390/callback';
$custom = $apps->add('Local chat', [$localUri], ['127.0.0.1']);
$serve(['client_id' => $local, 'client_name' => 'Local', 'redirect_uris' => [$localUri], 'token_endpoint_auth_method' => 'none'], $local);
$before = $host->requests;
verify($refused($authorize($local, $localUri)) && $host->requests === $before, 'Loopback is refused by default');
config()->set('cms.settings.eOpenAuthServer.dev.allow_http_loopback', true);
verify($accepted($authorize($local, $localUri), $localUri), 'Loopback in development');
verify($refused($authorize('http://localhost:8390/client.json', $localUri)) && $host->requests === $before + 1, 'Loopback host that no application lists');
config()->set('cms.settings.eOpenAuthServer.dev.allow_http_loopback', false);
verify($clients->find($local) === null, 'Stored loopback client stops with the flag');

$connection->table('eoas_apps')->where('app_key', $custom)->delete();
$connection->table('eoas_clients')->where('client_id', $chatgpt)->update(['app_key' => 'gemini']);
verify($clients->find($chatgpt) === null, 'The application has to list the host of the document');

echo "Client documents tests passed\n";
