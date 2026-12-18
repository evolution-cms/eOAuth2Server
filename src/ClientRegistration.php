<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/** Dynamic client registration (RFC 7591), limited to callbacks of enabled applications. */
final class ClientRegistration
{
    private const MAX_BYTES = 16384;

    public function __construct(private readonly AppCatalog $apps, private readonly ClientStore $store)
    {
    }

    public function register(string $body): array
    {
        $metadata = strlen($body) > self::MAX_BYTES ? null : json_decode($body, false, 16);
        if (!$metadata instanceof \stdClass) {
            throw new OAuthError('invalid_client_metadata');
        }

        $uris = $metadata->redirect_uris ?? null;
        if (!is_array($uris) || $uris === [] || count($uris) > 5
            || array_filter($uris, static fn(mixed $uri): bool => !is_string($uri) || strlen($uri) > 2000)) {
            throw new OAuthError('invalid_redirect_uri');
        }
        $uris = array_values(array_unique($uris));

        $method = $metadata->token_endpoint_auth_method ?? 'client_secret_basic';
        if (!in_array($method, ClientRegistry::AUTH_METHODS, true)
            || !self::offers($metadata->grant_types ?? ['authorization_code'], 'authorization_code')
            || !self::offers($metadata->response_types ?? ['code'], 'code')) {
            throw new OAuthError('invalid_client_metadata');
        }

        $name = $metadata->client_name ?? '';
        if (!is_string($name)) {
            throw new OAuthError('invalid_client_metadata');
        }
        $name = self::cleanName($name);

        $app = $this->apps->matchCallbacks($uris);
        if ($app === null) {
            throw new OAuthError('invalid_redirect_uri');
        }

        $this->store->purgeUnused();
        $client = $this->store->create('dcr', $app['key'], $name, $uris, [$method]);

        return array_filter([
            'client_id' => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'client_id_issued_at' => $client['created_at'],
            'client_secret_expires_at' => 0,
            'client_name' => $name === '' ? null : $name,
            'redirect_uris' => $uris,
            'token_endpoint_auth_method' => $method,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ], static fn(mixed $value): bool => $value !== null);
    }

    public static function cleanName(string $name): string
    {
        return mb_substr(trim((string)preg_replace('~\p{C}+~u', ' ', $name)), 0, 100);
    }

    private static function offers(mixed $values, string $required): bool
    {
        return is_array($values) && in_array($required, $values, true)
            && array_filter($values, static fn(mixed $value): bool => !is_string($value)) === [];
    }
}
