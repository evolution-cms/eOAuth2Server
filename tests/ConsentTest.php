<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\Connections;
use EvolutionCMS\eOpenAuthServer\Controller;
use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
use EvolutionCMS\eOpenAuthServer\SignInReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000001_create_eoas_apps_and_clients',
    '2026_12_15_000002_add_eoas_clients_fresh_until', '2026_12_15_000003_add_eoas_credentials_usage'])->getConnection();

renderViews();
app()->instance('redirect', new class {
    public function away(string $url): RedirectResponse
    {
        return new RedirectResponse($url);
    }
});

$origin = 'https://site.example.test';
$resource = "$origin/mcp/content";
$allowed = [7 => ['mcp:read', 'mcp:call', 'mcp:write'], 8 => ['mcp:read', 'mcp:call'], 9 => [], 10 => ['mcp:write', 'mcp:unknown']];
$registry = new ResourceRegistry();
$registry->register('/mcp/content', 'Site content', [
    'mcp:read' => 'Read <content>', 'mcp:call' => 'Call tools', 'mcp:write' => 'Change content', 'mcp:admin' => 'Administer',
], ['mcp:read', 'mcp:call'], static function (int $user) use (&$allowed): array {
    return $allowed[$user] ?? [];
});
app()->instance(ResourceRegistry::class, $registry);
$controller = app(Controller::class);

$chatgpt = 'https://chatgpt.com/oauth/client.json';
$uri = 'https://chatgpt.com/connector/oauth/abc';
(new ClientStore())->saveDocument($chatgpt, 'chatgpt', 'Evil <b>Bank</b>', [$uri], time() + 3600);
$session = new Store('test', new ArraySessionHandler(10));
$send = static function (string $method, array $query = [], array $form = []) use ($controller, $origin, $resource, $chatgpt, $uri, $session): Response {
    $query = array_filter($query + [
        'client_id' => $chatgpt, 'redirect_uri' => $uri, 'response_type' => 'code', 'resource' => $resource, 'state' => 'xyz',
        'code_challenge_method' => 'S256', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
    ], static fn(?string $value): bool => $value !== null);
    $request = Request::create("$origin/oauth/authorize?" . http_build_query($query), $method, $form);
    $request->setLaravelSession($session);

    return $controller->authorize($request);
};
$signIn = static function (int $user): void {
    $_SESSION = $user === 0 ? [] : ['mgrValidated' => 1, 'mgrInternalKey' => $user];
};
/** Offered permissions with their state, as the browser sees them. */
$boxes = static function (Response $page): array {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8">' . $page->getContent(), LIBXML_NOERROR);
    $result = [];
    foreach ((new DOMXPath($document))->query('//label/input[@type="checkbox"][@name="scopes[]"]') as $box) {
        $result[$box->getAttribute('value')] = ($box->hasAttribute('checked') ? 'checked' : 'clear')
            . (str_contains($box->parentNode->textContent, 'requested') ? ' requested' : '');
    }

    return $result;
};
$nonce = static function (Response $page): string {
    verify(preg_match('~name="nonce" value="([a-f0-9]{64})"~', $page->getContent(), $match) === 1, 'The page has a nonce');

    return $match[1];
};
$returned = static function (Response $response) use ($uri): array {
    verify($response instanceof RedirectResponse && str_starts_with($response->getTargetUrl(), "$uri?"), 'Returns to the callback');
    parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $fields);

    return $fields;
};
$codes = static fn(): int => $connection->table('eoas_credentials')->where('kind', 'code')->count();

// Every permission of the account is offered; the defaults are ticked, whatever the client asked for.
$signIn(7);
$page = $send('GET', ['scope' => 'mcp:write mcp:read offline_access']);
verify($page->getStatusCode() === 200 && $boxes($page) === ['mcp:read' => 'checked requested', 'mcp:call' => 'checked', 'mcp:write' => 'clear requested'],
    'Defaults are ticked and requests are marked');
$html = $page->getContent();
verify(str_contains($html, 'Allow ChatGPT to connect?') && str_contains($html, '<strong>chatgpt.com</strong>'), 'Trusted name and callback host');
verify(str_contains($html, 'calls itself “<bdi>Evil &lt;b&gt;Bank&lt;/b&gt;</bdi>”') && str_contains($html, 'Read &lt;content&gt;'), 'Untrusted text is escaped');
verify(substr_count($html, 'Evil') === 1 && !str_contains($html, 'your own computer'), 'The own name of the client is secondary');
verify(str_contains($page->headers->get('Content-Security-Policy'), "form-action 'self' https:;"), 'Chrome may follow the redirect to the callback');
verify($boxes($send('GET')) === ['mcp:read' => 'checked', 'mcp:call' => 'checked', 'mcp:write' => 'clear'], 'Nothing was requested');
$signIn(8);
verify($boxes($send('GET', ['scope' => 'mcp:read mcp:write'])) === ['mcp:read' => 'checked requested', 'mcp:call' => 'checked'], 'Unavailable permissions are not offered');
$signIn(10);
verify($boxes($send('GET')) === ['mcp:write' => 'clear'], 'Only permissions of the resource are offered');
$signIn(9);
verify($returned($send('GET'))['error'] === 'access_denied', 'An account without permissions');
$signIn(7);
foreach (['mcp:unknown', 'mcp:read mcp:unknown', 'offline_access', 'MCP:READ', ' '] as $scope) {
    verify($returned($send('GET', ['scope' => $scope]))['error'] === 'invalid_scope', "Invalid scope: $scope");
}

// Anything that was not offered is refused, and the attempt uses up the approval.
foreach ([['mcp:admin'], ['mcp:read', 'mcp:admin'], ['mcp:unknown'], [''], 'mcp:read', [['mcp:read']], ['mcp:read mcp:write']] as $forged) {
    $value = $nonce($send('GET'));
    $name = json_encode($forged);
    verify($send('POST', [], ['nonce' => $value, 'decision' => 'allow', 'scopes' => $forged])->getStatusCode() === 400 && $codes() === 0, "Forged: $name");
    verify($send('POST', [], ['nonce' => $value, 'decision' => 'allow', 'scopes' => ['mcp:read']])->getStatusCode() === 400, "Used approval: $name");
}
$value = $nonce($send('GET'));
$allowed[7] = ['mcp:read', 'mcp:call'];
verify($send('POST', [], ['nonce' => $value, 'decision' => 'allow', 'scopes' => ['mcp:read', 'mcp:write']])->getStatusCode() === 400 && $codes() === 0, 'Permission lost since the page was shown');
$allowed[7][] = 'mcp:write';
foreach ([['nonce' => 'bad'], ['nonce' => ['x']], []] as $form) {
    $send('GET');
    verify($send('POST', [], $form + ['decision' => 'allow', 'scopes' => ['mcp:read']])->getStatusCode() === 400, 'Invalid nonce');
}
$value = $nonce($send('GET'));
verify($send('POST', ['state' => 'other'], ['nonce' => $value, 'decision' => 'allow', 'scopes' => ['mcp:read']])->getStatusCode() === 400, 'Approval of another request');
$value = $nonce($send('GET'));
$signIn(8);
verify($send('POST', [], ['nonce' => $value, 'decision' => 'allow', 'scopes' => ['mcp:read']])->getStatusCode() === 400, 'Approval of another manager');
$signIn(7);

// An empty choice shows the page again with a new nonce.
$value = $nonce($send('GET', ['scope' => 'mcp:write']));
$page = $send('POST', ['scope' => 'mcp:write'], ['nonce' => $value, 'decision' => 'allow']);
verify($page->getStatusCode() === 422 && str_contains($page->getContent(), 'Choose at least one permission') && $codes() === 0, 'Empty choice');
verify($boxes($page) === ['mcp:read' => 'clear', 'mcp:call' => 'clear', 'mcp:write' => 'clear requested'], 'The empty choice is kept');
verify($nonce($page) !== $value && str_contains($page->headers->get('Content-Security-Policy'), "'self' https:"), 'New nonce');
$fields = $returned($send('POST', ['scope' => 'mcp:write'], ['nonce' => $nonce($page), 'decision' => 'allow', 'scopes' => ['mcp:read']]));
verify(isset($fields['code']) && $fields['state'] === 'xyz' && $fields['iss'] === $origin, 'Approved at the second attempt');
$before = $codes();
$fields = $returned($send('POST', [], ['nonce' => $nonce($send('GET')), 'decision' => 'deny']));
verify($fields['error'] === 'access_denied' && $codes() === $before, 'Denied without a choice');

// The token has exactly the chosen permissions, and approvals are independent of each other.
$token = static function (array $form) use ($controller, $origin, $chatgpt): array {
    $form += ['client_id' => $chatgpt];

    return $controller->token(Request::create("$origin/oauth/token", 'POST', $form, [], [],
        ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($form)))->getData(true);
};
$connect = static function (int $user, array $scopes) use ($signIn, $send, $nonce, $returned, $token, $resource, $uri): array {
    $signIn($user);
    $code = $returned($send('POST', [], ['nonce' => $nonce($send('GET')), 'decision' => 'allow', 'scopes' => $scopes]))['code'];

    return $token(['grant_type' => 'authorization_code', 'code' => $code, 'resource' => $resource, 'redirect_uri' => $uri,
        'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk']);
};
$refresh = static fn(array $tokens): array => $token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
$first = $connect(7, ['mcp:write', 'mcp:read', 'mcp:read']);
$second = $connect(7, ['mcp:call']);
$other = $connect(8, ['mcp:read', 'mcp:call']);
verify([$first['scope'], $second['scope'], $other['scope']] === ['mcp:read mcp:write', 'mcp:call', 'mcp:read mcp:call'], 'Granted permissions');
$first = $refresh($first);
verify($first['scope'] === 'mcp:read mcp:write', 'A refresh keeps the permissions');
$connections = new Connections();
$list = $connections->forUser(7);
verify(count($list) === 2 && count($connections->forUser(8)) === 1, 'Every approval is a connection');
foreach ($list as $entry) {
    if ($entry['scopes'] === ['mcp:call']) {
        verify(!$connections->revokeForUser(8, $entry['family']) && $connections->revokeForUser(7, $entry['family']), 'Only the owner ends it');
    }
}
verify($refresh($second) === ['error' => 'invalid_grant'], 'Ended connection');
verify($refresh($first)['scope'] === 'mcp:read mcp:write' && $refresh($other)['scope'] === 'mcp:read mcp:call', 'Other connections stay');

// A program on this computer, and a client from the site configuration.
config()->set('cms.settings.eOpenAuthServer.dev.allow_http_loopback', true);
$loopback = ['http://127.0.0.1:8390/cb', 'http://localhost:8390/cb', 'http://[::1]:8390/cb'];
config()->set('cms.settings.eOpenAuthServer.clients', ['local' => ['name' => 'Local tool', 'redirect_uris' => $loopback, 'client_name' => 'Ignored']]);
$signIn(7);
foreach ($loopback as $address) {
    $page = $send('GET', ['client_id' => 'local', 'redirect_uri' => $address]);
    verify(str_contains($page->getContent(), 'your own computer') && !str_contains($page->getContent(), 'calls itself')
        && str_contains($page->headers->get('Content-Security-Policy'), "'self' http:;"), "Loopback warning: $address");
}

// Signing in returns to the same request, once, and never to another address.
$signIn(0);
$page = $send('GET', ['scope' => 'mcp:read']);
verify(str_contains($page->getContent(), 'value="sign_in"') && str_contains($page->getContent(), 'ChatGPT') && $_SESSION === [], 'Sign-in page');
verify($send('POST', [], ['decision' => 'allow', 'scopes' => ['mcp:read']])->getStatusCode() === 200 && $_SESSION === [], 'Approval without a session');
$response = $send('POST', ['scope' => 'mcp:read'], ['decision' => 'sign_in', 'return' => 'https://evil.example.test/']);
verify($response instanceof RedirectResponse && $response->getTargetUrl() === '/manager/', 'Opens the manager');
verify(SignInReturn::take($origin) === null && $_SESSION !== [], 'Waits for the login');
$_SESSION += ['mgrValidated' => 1, 'mgrInternalKey' => 7];
$location = SignInReturn::take($origin);
verify(str_starts_with((string)$location, "$origin/oauth/authorize?scope=mcp%3Aread&client_id="), 'Returns to the request');
verify(SignInReturn::take($origin) === null, 'Returns once');
foreach (["a=b\r\nX: y", 'a=b c', ''] as $query) {
    SignInReturn::remember($query);
    verify(SignInReturn::take($origin) === null, 'Invalid query: ' . json_encode($query));
}
SignInReturn::remember('a=b');
verify(SignInReturn::take(null) === null, 'Server without an issuer');
SignInReturn::remember('a=b');
$_SESSION['eoas_sign_in']['expires'] = time();
verify(SignInReturn::take($origin) === null, 'Expired request');
SignInReturn::remember('a=b');
$send('GET');
verify(SignInReturn::take($origin) === null, 'Reaching the page ends the wait');
$before = $codes();
$page = $send('POST', [], ['decision' => 'sign_in', 'scopes' => ['mcp:read']]);
verify($page->getStatusCode() === 200 && count($boxes($page)) === 3 && $codes() === $before, 'Signed in elsewhere before pressing the button');
$signIn(0);
verify($send('POST', ['redirect_uri' => 'https://evil.example.test/cb'], ['decision' => 'sign_in'])->getStatusCode() === 400 && $_SESSION === [],
    'An invalid request is not remembered');

// The approval protects a registered client from the clean-up of unused ones.
$store = new ClientStore();
$registered = $store->create('dcr', 'chatgpt', '', [$uri], ['none'])['client_id'];
$row = $connection->table('eoas_clients')->where('client_id', $registered);
$signIn(7);
$value = $nonce($send('GET', ['client_id' => $registered]));
(clone $row)->update(['expires_at' => time() + 5]);
verify(isset($returned($send('POST', ['client_id' => $registered], ['nonce' => $value, 'decision' => 'allow', 'scopes' => ['mcp:read']]))['code'])
    && (clone $row)->value('expires_at') >= time() + 300, 'An approved registration outlives the code');
$signIn(0);

// Every text of the page comes from the language file.
verify(fixedText('consent') === '· Evolution CMS', 'Text outside the language file: ' . fixedText('consent'));
verify(!str_contains($html, 'eOpenAuthServer::') && str_contains($html, '<html lang="en">'), 'Translated page');
evo()->settings['manager_language'] = '../en';
$send('GET');
evo()->settings['manager_language'] = 'xx';
$send('GET');
verify(app()->getLocale() === 'en', 'A language without a translation is not used');

if (($argv[1] ?? '') !== '') {
    $signIn(7);
    file_put_contents($argv[1] . '/consent.html', $send('GET', ['scope' => 'mcp:write'])->getContent());
    file_put_contents($argv[1] . '/empty.html', $send('POST', ['client_id' => 'local', 'redirect_uri' => $loopback[0]],
        ['nonce' => $nonce($send('GET', ['client_id' => 'local', 'redirect_uri' => $loopback[0]])), 'decision' => 'allow'])->getContent());
    $signIn(0);
    file_put_contents($argv[1] . '/signin.html', $send('GET')->getContent());
}

// Resources read this to decide whether they may offer more than their defaults.
verify(ResourceRegistry::CHOOSES_SCOPES === true, 'The registry announces the permission choice');

echo "Consent tests passed\n";
