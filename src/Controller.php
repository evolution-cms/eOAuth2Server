<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class Controller
{
    public function __construct(
        private readonly Issuer $issuer,
        private readonly ResourceRegistry $resources,
        private readonly ClientRegistry $clients,
        private readonly Credentials $credentials,
        private readonly ClientRegistration $registration,
        private readonly ClientDocuments $documents,
    ) {
    }

    public function metadata(Request $request): JsonResponse
    {
        $issuer = $this->checkIssuer($request);
        $methods = ClientRegistry::AUTH_METHODS;
        $scopes = array_merge([], ...array_map('array_keys', array_column($this->resources->all(), 'scopes')));

        return $this->discovery([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth/authorize',
            'token_endpoint' => $issuer . '/oauth/token',
            'revocation_endpoint' => $issuer . '/oauth/revoke',
            'registration_endpoint' => $issuer . '/oauth/register',
            // Some chats ask for refresh tokens only when offline_access is listed; every grant has one here.
            'scopes_supported' => array_values(array_unique([...$scopes, 'offline_access'])),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => $methods,
            'revocation_endpoint_auth_methods_supported' => $methods,
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => $this->documents->supported(),
        ]);
    }

    public function resource(Request $request, string $path): JsonResponse
    {
        $issuer = $this->checkIssuer($request);
        $path = '/' . $path;
        $resource = $this->resources->find($path);
        abort_if($resource === null, 404);

        return $this->discovery([
            'resource' => $issuer . $path,
            'authorization_servers' => [$issuer],
            'resource_name' => $resource['name'],
            'scopes_supported' => array_keys($resource['scopes']),
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function authorize(Request $request): Response
    {
        $issuer = $this->checkIssuer($request);
        ManagerLocale::apply();
        $params = $request->query();
        if (is_string($params['client_id'] ?? null) && strlen($params['client_id']) > ClientStore::MAX_ID_LENGTH) {
            return $this->page(['error' => __('eOpenAuthServer::global.consent.error_client_id_length', ['max' => ClientStore::MAX_ID_LENGTH])], 400);
        }
        $clientId = $this->field($params, 'client_id', ClientStore::MAX_ID_LENGTH);
        $redirect = $this->field($params, 'redirect_uri', 2000);
        try {
            if ($clientId !== null) {
                $this->documents->refresh($clientId, fn() => $this->limit($request, 'cimd', 10, 60));
            }
        } catch (OAuthError $error) {
            return $this->page(['error' => $error->status === 429
                ? __('eOpenAuthServer::global.consent.error_too_many')
                : __('eOpenAuthServer::global.consent.error_document')], $error->status);
        }
        $client = $clientId === null ? null : $this->clients->find($clientId);
        if ($client === null || $redirect === null || !$this->clients->allowsRedirect($client, $redirect)) {
            return $this->page(['error' => __('eOpenAuthServer::global.consent.error_client')], 400);
        }

        $state = $this->field($params, 'state', 2048);
        $resourceUri = $this->canonicalResource($this->field($params, 'resource', 2048));
        $path = $resourceUri !== null && str_starts_with($resourceUri, $issuer . '/')
            ? substr($resourceUri, strlen($issuer)) : '';
        $resource = $this->resources->find($path);
        $challenge = $this->field($params, 'code_challenge', 43);
        $rawQuery = self::rawQuery($request);
        if ($resource === null || $this->repeatedResource($rawQuery)) {
            return $this->callback($redirect, $issuer, $state, ['error' => 'invalid_target']);
        }
        if (($params['response_type'] ?? null) !== 'code' || ($params['code_challenge_method'] ?? null) !== 'S256'
            || $challenge === null || !preg_match('~^[A-Za-z0-9_-]{43}$~D', $challenge)) {
            return $this->callback($redirect, $issuer, $state, ['error' => 'invalid_request']);
        }

        $requested = $this->field($params, 'scope', 1024);
        $requested = $requested === null ? null : array_diff(explode(' ', trim($requested)), ['offline_access']);
        if ($requested === [] || array_diff($requested ?? [], array_keys($resource['scopes']))) {
            return $this->callback($redirect, $issuer, $state, ['error' => 'invalid_scope']);
        }

        $signIn = ($request->request->all()['decision'] ?? null) === 'sign_in';
        $userId = !empty($_SESSION['mgrValidated']) ? (int)($_SESSION['mgrInternalKey'] ?? 0) : 0;
        if ($userId < 1) {
            $manager = ManagerUrl::to();
            if ($signIn) {
                SignInReturn::remember($rawQuery);

                return $this->redirect($manager);
            }

            return $this->page(['client' => $client['name'], 'signIn' => true], 200, $manager);
        }
        SignInReturn::forget();
        if (!ClientRegistry::allowsUser($client, $userId)) {
            return $this->callback($redirect, $issuer, $state, ['error' => 'access_denied']);
        }
        // The manager chooses among everything the account may grant; what the client asked for is only marked.
        $available = array_intersect_key($resource['scopes'], array_flip(($resource['allowedScopes'])($userId)));
        if ($available === []) {
            return $this->callback($redirect, $issuer, $state, ['error' => 'access_denied']);
        }

        $consentKey = hash('sha256', $rawQuery);
        $session = $request->session();
        $checked = $resource['defaultScopes'];
        $empty = false;
        // A sign-in button pressed after signing in elsewhere simply opens the approval.
        if ($request->isMethod('POST') && !$signIn) {
            $form = $request->request->all();
            $pending = $session->pull('eoas.consent.' . $consentKey);
            $nonce = $form['nonce'] ?? null;
            if (!is_array($pending) || !is_string($nonce) || $pending['user'] !== $userId
                || $pending['expires'] <= time() || !hash_equals($pending['nonce'], $nonce)) {
                return $this->page(['error' => __('eOpenAuthServer::global.consent.error_expired')], 400);
            }
            if (($form['decision'] ?? null) !== 'allow') {
                return $this->callback($redirect, $issuer, $state, ['error' => 'access_denied']);
            }
            $chosen = $form['scopes'] ?? [];
            if (!is_array($chosen) || array_filter($chosen, static fn(mixed $scope): bool => !is_string($scope) || !isset($available[$scope]))) {
                return $this->page(['error' => __('eOpenAuthServer::global.consent.error_scope')], 400);
            }
            if ($chosen !== []) {
                if (!$this->clients->keep($clientId)) {
                    return $this->page(['error' => __('eOpenAuthServer::global.consent.error_client')], 400);
                }
                $code = $this->credentials->code([
                    'client_id' => $clientId,
                    'user_id' => $userId,
                    'resource' => $resourceUri,
                    'scopes' => implode(' ', array_intersect(array_keys($available), $chosen)),
                ], $redirect, $challenge);

                return $this->callback($redirect, $issuer, $state, ['code' => $code]);
            }
            $checked = [];
            $empty = true;
        }

        $nonce = bin2hex(random_bytes(32));
        $session->put('eoas.consent', [$consentKey => ['nonce' => $nonce, 'user' => $userId, 'expires' => time() + 600]]);

        $host = (string)parse_url($redirect, PHP_URL_HOST);
        $selfName = in_array($client['kind'] ?? null, ['dcr', 'cimd'], true) ? $client['client_name'] : '';

        return $this->page([
            'client' => $client['name'],
            'selfName' => $selfName !== $client['name'] ? $selfName : '',
            'host' => $host,
            'loopback' => CallbackPattern::isLoopback($host),
            'resourceName' => $resource['name'],
            'scopes' => $available,
            'checked' => $checked,
            'requested' => $requested ?? [],
            'empty' => $empty,
            'nonce' => $nonce,
        ], $empty ? 422 : 200, $redirect);
    }

    public function token(Request $request): JsonResponse
    {
        $this->checkIssuer($request);

        try {
            $client = $this->authenticate($request, $owner);
            $params = $request->request->all();
            $kind = match ($params['grant_type'] ?? null) {
                'authorization_code' => 'code',
                'refresh_token' => 'refresh',
                default => throw new OAuthError('unsupported_grant_type'),
            };
            $secret = $this->field($params, $kind === 'code' ? 'code' : 'refresh_token', 256);
            if ($secret === null || $this->repeatedResource($request->getContent())
                || (array_key_exists('resource', $params) && $this->field($params, 'resource', 2048) === null)) {
                throw new OAuthError('invalid_request');
            }

            $tokens = $this->credentials->exchange(
                $kind, $secret, $client, $this->canonicalResource($this->field($params, 'resource', 2048)),
                $this->field($params, 'redirect_uri', 2000), $this->field($params, 'code_verifier', 128), $owner,
            );
            if ($kind === 'code') {
                $this->clients->markUsed($client);
            }

            return $this->json($tokens);
        } catch (OAuthError $error) {
            return $this->oauthError($error);
        }
    }

    public function register(Request $request): JsonResponse
    {
        $this->checkIssuer($request);
        try {
            $this->limit($request, 'register', 20, 3600);
            if ($request->getContentTypeFormat() !== 'json') {
                throw new OAuthError('invalid_client_metadata');
            }

            return $this->json($this->registration->register($request->getContent()), 201);
        } catch (OAuthError $error) {
            return $this->oauthError($error);
        }
    }

    public function revoke(Request $request): JsonResponse
    {
        $this->checkIssuer($request);
        try {
            $client = $this->authenticate($request);
            $secret = $this->field($request->request->all(), 'token', 256);
            if ($secret === null) {
                throw new OAuthError('invalid_request');
            }
            $this->credentials->revoke($secret, $client);

            return $this->json((object)[]);
        } catch (OAuthError $error) {
            return $this->oauthError($error);
        }
    }

    /** Returns the client ID; $owner becomes the only manager who may use the client, or null. */
    private function authenticate(Request $request, ?int &$owner = null): string
    {
        if ($request->getContentTypeFormat() !== 'form') {
            throw new OAuthError('invalid_request');
        }
        $this->limit($request, 'token', 120, 60);

        $params = $request->request->all();
        $id = $this->field($params, 'client_id', ClientStore::MAX_ID_LENGTH);
        $secret = $this->field($params, 'client_secret', 2048);
        $method = $secret === null ? 'none' : 'client_secret_post';
        $authorization = (string)$request->headers->get('Authorization', '');
        if ($authorization !== '') {
            $decoded = preg_match('~^Basic ([A-Za-z0-9+/=]+)$~iD', $authorization, $matches)
                ? base64_decode($matches[1], true) : false;
            if ($decoded === false || !str_contains($decoded, ':') || $secret !== null) {
                throw new OAuthError('invalid_client', 401);
            }
            [$basicId, $secret] = array_map('urldecode', explode(':', $decoded, 2));
            if ($id !== null && $id !== $basicId) {
                throw new OAuthError('invalid_client', 401);
            }
            $id = $basicId;
            $method = 'client_secret_basic';
        }

        $client = $id === null ? null : $this->clients->find($id);
        if ($client === null || !in_array($method, $client['auth_methods'], true)
            || ($method !== 'none' && !password_verify((string)$secret, $client['secret_hash']))) {
            throw new OAuthError('invalid_client', 401);
        }
        $owner = $client['owner'];

        return $id;
    }

    private function limit(Request $request, string $action, int $attempts, int $seconds): void
    {
        $key = "eoas.$action." . hash('sha256', (string)$request->server->get('REMOTE_ADDR'));
        if (RateLimiter::tooManyAttempts($key, $attempts)) {
            throw new OAuthError('temporarily_unavailable', 429);
        }
        RateLimiter::hit($key, $seconds);
    }

    private function field(array $params, string $key, int $maxLength): ?string
    {
        $value = $params[$key] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= $maxLength ? $value : null;
    }

    /** A site that ends its addresses with a slash makes clients send one; the metadata names the address without it. */
    private function canonicalResource(?string $uri): ?string
    {
        return $uri !== null && preg_match('~^https?://[^/]+/.*[^/]/$~D', $uri) ? substr($uri, 0, -1) : $uri;
    }

    /** Not QUERY_STRING: Evo escapes it for HTML, and its nginx rule repeats every parameter in it. */
    private static function rawQuery(Request $request): string
    {
        $query = explode('?', (string)$request->server->get('REQUEST_URI', ''), 2)[1] ?? '';

        return preg_replace('~^q=oauth/authorize/?(?:&|$)~D', '', $query);
    }

    private function repeatedResource(string $encoded): bool
    {
        $count = 0;
        foreach (explode('&', $encoded) as $parameter) {
            if (urldecode(explode('=', $parameter, 2)[0]) === 'resource' && ++$count > 1) {
                return true;
            }
        }

        return false;
    }

    private function checkIssuer(Request $request): string
    {
        $issuer = $this->issuer->origin();
        abort_if($issuer === null, 503);
        abort_unless($this->issuer->matches($request), 404);

        return $issuer;
    }

    private function callback(string $redirect, string $issuer, ?string $state, array $result): Response
    {
        $fields = $result + ['iss' => $issuer];
        if ($state !== null) {
            $fields['state'] = $state;
        }

        return $this->redirect($redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
    }

    private function redirect(string $url): Response
    {
        return redirect()->away($url)->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    /** $target is where the form leads after its redirect. */
    private function page(array $data, int $status = 200, string $target = ''): Response
    {
        // Chrome applies form-action to every redirect after a form, and an app may redirect further from its callback.
        $scheme = parse_url($target, PHP_URL_SCHEME);
        $targets = "'self'" . (in_array($scheme, ['http', 'https'], true) ? " $scheme:" : '');

        return response()->view('eOpenAuthServer::consent', $data, $status, [
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; form-action $targets; base-uri 'none'",
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    private function discovery(array $body): JsonResponse
    {
        return new JsonResponse($body, 200, ['Cache-Control' => 'public, max-age=300', 'Access-Control-Allow-Origin' => '*']);
    }

    private function oauthError(OAuthError $error): JsonResponse
    {
        $response = $this->json(['error' => $error->error], $error->status);
        if ($error->status === 401) {
            $response->headers->set('WWW-Authenticate', 'Basic realm="OAuth"');
        }

        return $response;
    }

    private function json(array|object $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
