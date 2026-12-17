<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Support\Facades\DB;

/**
 * Client IDs with secrets that managers create for their own chats. Other packages may call this class.
 * Only the owner can approve access through such a client.
 */
final class ManualClients
{
    public function __construct(
        private readonly AppCatalog $apps = new AppCatalog(),
        private readonly ClientStore $store = new ClientStore(),
        private readonly Credentials $credentials = new Credentials(),
    ) {
    }

    /**
     * Creates a client for an enabled application. Without explicit callbacks it gets the exact ones of the application.
     * The returned secret is not stored and cannot be shown again.
     *
     * @return array{client_id: string, client_secret: string, created_at: int}
     */
    public function createForUser(int $userId, string $appKey, array $redirectUris = [], string $name = ''): array
    {
        if ($userId < 1) {
            throw new InvalidInput('user', 'invalid');
        }
        $app = $this->apps->find($appKey) ?? throw new InvalidInput('app', 'unknown');
        if (!in_array('manual', $app['registration'], true)) {
            throw new InvalidInput('app', 'registration');
        }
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
        if (count($redirectUris) > 20) {
            throw new InvalidInput('redirect_uris', 'count');
        }
        foreach ($redirectUris as $uri) {
            if (!is_string($uri) || !AppCatalog::owns($app, $uri)) {
                throw new InvalidInput('redirect_uris', 'invalid');
            }
        }

        return $this->store->create('manual', $app['key'], $name, array_values(array_unique($redirectUris)),
            ['client_secret_basic', 'client_secret_post'], $userId);
    }

    /**
     * Newest first. Clients of a disabled application are listed too, since they work again once it is enabled.
     *
     * @return list<array{client_id: string, user_id: int, app: string, app_name: string, enabled: bool, name: string, redirect_uris: list<string>, created_at: int, last_used_at: ?int}>
     */
    public function forUser(int $userId): array
    {
        return $this->named($this->store->manual($userId));
    }

    /** Deletes the client and ends all its connections. False if this manager has no such client. */
    public function deleteForUser(int $userId, string $clientId): bool
    {
        return $this->remove($clientId, $userId);
    }

    /** Clients of every manager, for administrators only. */
    public function all(): array
    {
        return $this->named($this->store->manual(null));
    }

    /** Deletes a client of any manager, for administrators only. */
    public function delete(string $clientId): bool
    {
        return $this->remove($clientId, null);
    }

    private function remove(string $clientId, ?int $userId): bool
    {
        Credentials::requireTransactionalStorage(ClientStore::TABLE);

        return DB::transaction(function () use ($clientId, $userId): bool {
            if (!$this->store->deleteManual($clientId, $userId)) {
                return false;
            }
            $this->credentials->revokeClient($clientId);

            return true;
        }, 3);
    }

    private function named(array $clients): array
    {
        $apps = $this->apps->all();

        return array_map(static function (array $client) use ($apps): array {
            $app = $apps[$client['app']] ?? null;

            return $client + ['app_name' => $app['name'] ?? '', 'enabled' => $app['enabled'] ?? false];
        }, $clients);
    }
}
