<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

final class ClientRegistry
{
    public function find(string $id): ?array
    {
        $clients = config('cms.settings.eOpenAuthServer.clients', []);
        $client = is_array($clients) ? ($clients[$id] ?? null) : null;
        if (!is_array($client) || !is_string($client['name'] ?? null) || !is_array($client['redirect_uris'] ?? null)) {
            return null;
        }

        $methods = $client['auth_methods'] ?? [$client['auth_method'] ?? 'none'];
        if (!is_array($methods) || $methods === [] || array_filter($methods, static fn($method): bool => !is_string($method))
            || array_diff($methods, ['none', 'client_secret_basic', 'client_secret_post'])) {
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
