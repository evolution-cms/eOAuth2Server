<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

final class ClientRegistry
{
    public const AUTH_METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    public function __construct(
        private readonly AppCatalog $apps = new AppCatalog(),
        private readonly ClientStore $store = new ClientStore(),
    ) {
    }

    /** Never uses the network: resource servers call this on every request. */
    public function find(string $id): ?array
    {
        $clients = self::configured();
        // A configured id never falls through to the database, even if its entry is invalid.
        if (array_key_exists($id, $clients)) {
            $client = self::validated($clients[$id]);

            return $client === null ? null : ['app' => null] + $client;
        }

        $client = $this->store->find($id);
        $app = $client === null ? null : $this->apps->find($client['app_key']);
        // Checked again on use, so that a removed host or a disabled development flag takes effect at once.
        if ($app !== null && $client['kind'] === 'cimd'
            && !in_array(ClientDocumentFetcher::parse($id)['host'] ?? null, $app['cimd_hosts'], true)) {
            return null;
        }

        // "name" is the allowlisted one; "client_name" is what the client calls itself.
        return $app === null ? null : self::validated(['name' => $app['name'], 'app' => $app] + $client);
    }

    /** Names a stored client for its owner, even while its application is disabled. Grants nothing: use find() for that. */
    public function describe(string $id): ?array
    {
        $clients = self::configured();
        if (array_key_exists($id, $clients)) {
            $name = is_array($clients[$id]) ? $clients[$id]['name'] ?? null : null;

            return is_string($name) ? ['app' => null, 'name' => $name] : null;
        }
        $client = $this->store->find($id);
        $app = $client === null ? null : $this->apps->all()[$client['app_key']] ?? null;

        return $app === null ? null : ['app' => $app['key'], 'name' => $app['name']];
    }

    /**
     * Creates a confidential client for an application. Without explicit callbacks it gets the exact ones of the application.
     * The returned secret is not stored and cannot be shown again.
     */
    public function createManual(string $appKey, array $redirectUris = [], string $name = ''): array
    {
        $app = $this->apps->find($appKey) ?? throw new InvalidInput('app', 'unknown');
        $name = trim($name);
        if (!preg_match('~^\P{C}{0,100}$~Du', $name)) {
            throw new InvalidInput('name', 'invalid');
        }
        if ($redirectUris === []) {
            $redirectUris = array_values(array_filter($app['callbacks'],
                static fn(string $callback): bool => CallbackPattern::parse($callback)?->isExact() ?? false));
            if ($redirectUris === []) {
                throw new InvalidInput('redirect_uris', 'required');
            }
        }
        foreach ($redirectUris as $uri) {
            if (!is_string($uri) || !AppCatalog::owns($app, $uri)) {
                throw new InvalidInput('redirect_uris', 'invalid');
            }
        }

        return $this->store->create('manual', $app['key'], $name, array_values(array_unique($redirectUris)),
            ['client_secret_basic', 'client_secret_post']);
    }

    public static function isConfigured(string $id): bool
    {
        return array_key_exists($id, self::configured());
    }

    /** Call before issuing a code, so that an unused registration cannot expire during the exchange. */
    public function keep(string $id): bool
    {
        return array_key_exists($id, self::configured()) || $this->store->keep($id);
    }

    public function markUsed(string $id): void
    {
        if (!self::isConfigured($id)) {
            $this->store->markUsed($id);
        }
    }

    private static function configured(): array
    {
        $clients = config('cms.settings.eOpenAuthServer.clients', []);

        return is_array($clients) ? $clients : [];
    }

    private static function validated(mixed $client): ?array
    {
        if (!is_array($client) || !is_string($client['name'] ?? null) || !is_array($client['redirect_uris'] ?? null)) {
            return null;
        }

        $methods = $client['auth_methods'] ?? [$client['auth_method'] ?? 'none'];
        if (!is_array($methods) || $methods === [] || array_filter($methods, static fn($method): bool => !is_string($method))
            || array_diff($methods, self::AUTH_METHODS)) {
            return null;
        }
        if (in_array('none', $methods, true) ? $methods !== ['none']
            : (!is_string($client['secret_hash'] ?? null) || $client['secret_hash'] === '')) {
            return null;
        }

        return $client + ['auth_methods' => $methods];
    }

    public function allowsRedirect(array $client, string $uri): bool
    {
        if (isset($client['app'])) {
            return in_array($uri, $client['redirect_uris'], true) && AppCatalog::owns($client['app'], $uri);
        }

        $parts = parse_url($uri);

        return is_array($parts)
            && in_array($uri, $client['redirect_uris'], true)
            && isset($parts['host'])
            && !isset($parts['fragment']) && !isset($parts['user']) && !isset($parts['pass'])
            && ($parts['scheme'] === 'https' || ($parts['scheme'] === 'http'
                && config('cms.settings.eOpenAuthServer.dev.allow_http_loopback', false)
                && in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true)));
    }
}
