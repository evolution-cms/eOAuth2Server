<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\ClientRegistry;
use EvolutionCMS\eOpenAuthServer\Controller;
use EvolutionCMS\eOpenAuthServer\Credentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000003_add_eoas_credentials_usage',
    '2026_12_15_000001_create_eoas_apps_and_clients'])->getConnection();
$controller = app(Controller::class);
$apps = new AppCatalog();
$origin = 'https://site.example.test';
$uri = 'https://chatgpt.com/connector/oauth/abc';

$register = static function (array|string $metadata, string $type = 'application/json', string $ip = '') use ($controller, $origin): JsonResponse {
    static $next = 0;
    $server = ['CONTENT_TYPE' => $type, 'REMOTE_ADDR' => $ip ?: '198.51.100.' . ++$next];

    return $controller->register(Request::create("$origin/oauth/register", 'POST', [], [], [], $server,
        is_string($metadata) ? $metadata : json_encode($metadata)));
};
$refuses = static function (string $error, array|string $metadata, string $test, string $type = 'application/json') use ($register): void {
    $response = $register($metadata, $type);
    verify($response->getStatusCode() === 400 && $response->getData(true) === ['error' => $error], $test . ': ' . $response->getContent());
};

$metadata = $controller->metadata(Request::create("$origin/oauth/metadata"))->getData(true);
verify($metadata['registration_endpoint'] === "$origin/oauth/register", 'Registration endpoint is advertised');
$scopes = array_keys(array_merge(...array_column(app(\EvolutionCMS\eOpenAuthServer\ResourceRegistry::class)->all(), 'scopes')));
verify($metadata['scopes_supported'] === [...$scopes, 'offline_access'], 'The scopes of the resources and offline_access are advertised');

$response = $register(['redirect_uris' => [$uri], 'token_endpoint_auth_method' => 'none',
    'client_name' => "Chat\u{202e}GPT\n", 'logo_uri' => 'https://evil.example.test/x']);
$public = $response->getData(true);
verify($response->getStatusCode() === 201 && str_contains($response->headers->get('Cache-Control'), 'no-store'), 'Created and not cached');
verify(!isset($public['client_secret']) && $public['client_secret_expires_at'] === 0
    && abs(time() - $public['client_id_issued_at']) < 60, 'Public client response');
verify($public['redirect_uris'] === [$uri] && $public['token_endpoint_auth_method'] === 'none'
    && $public['client_name'] === 'Chat GPT', 'Registered metadata');
verify(!isset($public['logo_uri']), 'Unsupported metadata is ignored');

$confidential = $register(['redirect_uris' => [$uri]])->getData(true);
verify($confidential['token_endpoint_auth_method'] === 'client_secret_basic' && strlen($confidential['client_secret']) === 64,
    'RFC 7591 default method');
verify(!str_contains($connection->table('eoas_clients')->get()->toJson(), $confidential['client_secret']), 'No plaintext secret persisted');

$refuses('invalid_redirect_uri', ['redirect_uris' => []], 'No callbacks');
$refuses('invalid_redirect_uri', ['client_name' => 'x'], 'Missing callbacks');
$refuses('invalid_redirect_uri', ['redirect_uris' => $uri], 'Callbacks must be a list');
$refuses('invalid_redirect_uri', ['redirect_uris' => ['a' => $uri]], 'Callbacks must not be an object');
$refuses('invalid_redirect_uri', ['redirect_uris' => [$uri, 1]], 'Callback type');
$refuses('invalid_redirect_uri', ['redirect_uris' => array_map(static fn(int $n): string => $uri . $n, range(1, 6))], 'Too many callbacks');
$refuses('invalid_redirect_uri', ['redirect_uris' => [$uri, 'https://claude.ai/api/mcp/auth_callback']], 'Mixed applications');
$refuses('invalid_redirect_uri', ['redirect_uris' => [$uri, 'https://evil.example.test/cb']], 'Unknown callback beside a known one');
$refuses('invalid_redirect_uri', ['redirect_uris' => ['https://chatgpt.com.evil.test/connector/oauth/abc']], 'Look-alike host');
$refuses('invalid_redirect_uri', ['redirect_uris' => ['https://chatgpt.com@evil.test/connector/oauth/abc']], 'Userinfo host');
$refuses('invalid_client_metadata', ['redirect_uris' => [$uri], 'token_endpoint_auth_method' => 'private_key_jwt'], 'Unsupported method');
$refuses('invalid_client_metadata', ['redirect_uris' => [$uri], 'grant_types' => ['client_credentials']], 'Unsupported grant');
$refuses('invalid_client_metadata', ['redirect_uris' => [$uri], 'response_types' => ['token']], 'Unsupported response type');
$refuses('invalid_client_metadata', ['redirect_uris' => [$uri], 'client_name' => ['x']], 'Client name type');
$refuses('invalid_client_metadata', '[]', 'JSON list');
$refuses('invalid_client_metadata', '{', 'Malformed JSON');
$refuses('invalid_client_metadata', ['redirect_uris' => [$uri], 'x' => str_repeat('a', 16384)], 'Oversized body');
$refuses('invalid_client_metadata', ['redirect_uris' => [$uri]], 'Content type', 'text/plain');

$apps->setEnabled('chatgpt', false);
$refuses('invalid_redirect_uri', ['redirect_uris' => [$uri]], 'Disabled application');
$apps->setEnabled('chatgpt', true);

foreach (range(1, 20) as $attempt) {
    verify($register('{', ip: '203.0.113.9')->getStatusCode() === 400, 'Within the limit');
}
verify($register(['redirect_uris' => [$uri]], ip: '203.0.113.9')->getStatusCode() === 429, 'Registration is limited by address');
verify($register(['redirect_uris' => [$uri]], ip: '203.0.113.10')->getStatusCode() === 201, 'Other addresses are not limited');

$verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
$resource = "$origin/mcp/content";
$id = $confidential['client_id'];
$token = static function (array $form, ?string $secret = null) use ($controller, $origin, $id, $confidential): JsonResponse {
    return $controller->token(Request::create("$origin/oauth/token", 'POST', $form, [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'REMOTE_ADDR' => '192.0.2.1',
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($id . ':' . ($secret ?? $confidential['client_secret'])),
    ], http_build_query($form)));
};
$lastUsed = static fn(): mixed => $connection->table('eoas_clients')->where('client_id', $id)->value('last_used_at');
$code = (new Credentials())->code(['client_id' => $id, 'user_id' => 7, 'resource' => $resource, 'scopes' => 'mcp:read'],
    $uri, 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
$exchange = ['grant_type' => 'authorization_code', 'code' => $code, 'resource' => $resource, 'redirect_uri' => $uri, 'code_verifier' => $verifier];

verify($token($exchange, 'wrong')->getStatusCode() === 401, 'Wrong secret');
verify($token(['code_verifier' => strrev($verifier)] + $exchange)->getStatusCode() === 400 && $lastUsed() === null, 'Failed exchange is not a use');
$tokens = $token($exchange)->getData(true);
verify(isset($tokens['access_token']) && $lastUsed() !== null, 'Code exchange marks the client as used');

$refresh = static fn(array $tokens): JsonResponse => $token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
$tokens = $refresh($tokens)->getData(true);
verify(isset($tokens['refresh_token']), 'Refresh exchange');
$apps->setEnabled('chatgpt', false);
verify($refresh($tokens)->getStatusCode() === 401 && (new ClientRegistry())->find($id) === null, 'Disabled application cannot refresh');
$apps->setEnabled('chatgpt', true);
verify($refresh($tokens)->getStatusCode() === 200, 'Tokens work again once the application is enabled');

$approved = $register(['redirect_uris' => [$uri]])->getData(true)['client_id'];
$connection->table('eoas_clients')->whereNotNull('expires_at')->update(['expires_at' => time() - 1]);
verify((new ClientRegistry())->keep($approved), 'An approved client is kept');
$expiry = $connection->table('eoas_clients')->where('client_id', $approved);
verify(abs((clone $expiry)->value('expires_at') - time() - 900) <= 5, 'but only for the code exchange');
(clone $expiry)->update(['expires_at' => time() + 7200]);
(new ClientRegistry())->keep($approved);
verify((clone $expiry)->value('expires_at') > time() + 7000, 'An approval never shortens the time');
verify((new ClientRegistry())->keep($id) && $connection->table('eoas_clients')->where('client_id', $id)->value('expires_at') === null, 'A used client stays permanent');
$register(['redirect_uris' => [$uri]]);
$left = $connection->table('eoas_clients')->pluck('client_id')->all();
verify(count($left) === 3 && in_array($id, $left, true), 'Registration purges expired unused clients');
verify(in_array($approved, $left, true), 'A registration does not expire between the approval and the code exchange');
verify(!(new ClientRegistry())->keep('purged'), 'A purged client gets no code');

echo "Client registration tests passed\n";
