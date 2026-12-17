<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;

/** Clients identified by the URL of their metadata document, limited to hosts of enabled applications. */
final class ClientDocuments
{
    private const MIN_FRESH = 300;
    private const MAX_FRESH = 86400;
    private const RETRY_AFTER = 60;

    public function __construct(
        private readonly AppCatalog $apps,
        private readonly ClientStore $store,
        private readonly ClientDocumentFetcher $fetcher,
    ) {
    }

    public function supported(): bool
    {
        try {
            $apps = $this->apps->enabled();
        } catch (QueryException) {
            // Configured clients still work before the migration, so discovery has to as well.
            return false;
        }
        foreach ($apps as $app) {
            foreach ($app['cimd_hosts'] as $host) {
                if (ClientDocumentFetcher::parse("https://$host/client") ?? ClientDocumentFetcher::parse("http://$host/client")) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Refreshes the stored copy when it is stale. Ids that are not document URLs of an enabled application are left alone.
     * A failure keeps the last valid copy and throws only if there is none. $limit is called before each download.
     */
    public function refresh(string $id, \Closure $limit): void
    {
        $target = ClientRegistry::isConfigured($id) ? null : ClientDocumentFetcher::parse($id);
        $app = $target === null ? null : $this->apps->matchCimdHost($target['host']);
        if ($app === null) {
            return;
        }
        $stored = $this->store->find($id);
        $usable = $stored !== null && $stored['app_key'] === $app['key'];
        if ($usable && $stored['fresh_until'] > time()) {
            return;
        }

        try {
            $this->load($id, $app, $limit);
        } catch (OAuthError $error) {
            if (!$usable) {
                throw $error;
            }
        }
    }

    private function load(string $id, array $app, \Closure $limit): void
    {
        $failed = 'eoas.cimd-failed.' . hash('sha256', $id);
        if (RateLimiter::tooManyAttempts($failed, 1)) {
            throw new OAuthError('invalid_client');
        }
        $limit();
        $response = $this->fetcher->fetch($id);
        $document = $response === null ? null : self::validate($response['body'], $id, $app);
        if ($document === null) {
            RateLimiter::hit($failed, self::RETRY_AFTER);
            throw new OAuthError('invalid_client');
        }

        $this->store->saveDocument($id, $app['key'], $document['name'], $document['redirect_uris'],
            time() + self::lifetime($response['headers']));
    }

    private static function validate(string $body, string $id, array $app): ?array
    {
        $document = json_decode($body, false, 16);
        if (!$document instanceof \stdClass || ($document->client_id ?? null) !== $id) {
            return null;
        }
        $name = $document->client_name ?? null;
        $name = is_string($name) ? ClientRegistration::cleanName($name) : '';
        $uris = $document->redirect_uris ?? null;
        if ($name === '' || !is_array($uris) || array_filter($uris, static fn(mixed $uri): bool => !is_string($uri))) {
            return null;
        }
        $uris = array_values(array_unique(array_filter($uris, static fn(string $uri): bool => AppCatalog::owns($app, $uri))));

        // The client is always treated as public, whatever method it prefers.
        $methods = $document->token_endpoint_auth_methods_supported ?? [];
        $public = ($document->token_endpoint_auth_method ?? null) === 'none'
            || (is_array($methods) && in_array('none', $methods, true));

        return $uris === [] || !$public ? null : ['name' => $name, 'redirect_uris' => $uris];
    }

    private static function lifetime(array $headers): int
    {
        $control = $headers['cache-control'] ?? '';
        $seconds = match (true) {
            preg_match('~(?:^|[\s,])no-(?:store|cache)\b~i', $control) === 1 => 0,
            preg_match('~(?:^|[\s,])max-age="?([0-9]+)~i', $control, $age) === 1 => (int)$age[1],
            default => (int)strtotime($headers['expires'] ?? '') - time(),
        };

        return max(self::MIN_FRESH, min(self::MAX_FRESH, $seconds));
    }
}
