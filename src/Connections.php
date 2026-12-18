<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/**
 * Connected applications of one manager. Other packages may call this class.
 * A connection is one approval: two managers, or two chats of one manager, never share it.
 */
final class Connections
{
    public function __construct(
        private readonly Credentials $credentials = new Credentials(),
        private readonly ClientRegistry $clients = new ClientRegistry(),
    ) {
    }

    /**
     * Newest first. Connections of a disabled application are listed too, since they work again once it is enabled.
     *
     * @return list<array{family: string, client_id: string, app: ?string, app_name: string, host: string, resource: string, scopes: list<string>, connected_at: int, last_used_at: ?int, expires_at: int}>
     */
    public function forUser(int $userId): array
    {
        $result = [];
        $names = [];
        foreach ($this->credentials->connections($userId) as $family => $connection) {
            $id = $connection['client_id'];
            $names[$id] ??= $this->clients->describe($id) ?? ['app' => null, 'name' => ''];
            $host = (string)parse_url((string)$connection['redirect_uri'], PHP_URL_HOST);
            $result[] = [
                'family' => (string)$family,
                'client_id' => $id,
                // The key of the application, or null for a client from the site configuration.
                'app' => $names[$id]['app'],
                'app_name' => $names[$id]['name'] !== '' ? $names[$id]['name'] : $host,
                'host' => $host,
                'resource' => $connection['resource'],
                'scopes' => $connection['scopes'],
                'connected_at' => $connection['connected_at'],
                'last_used_at' => $connection['last_used_at'],
                'expires_at' => $connection['expires_at'],
            ];
        }
        usort($result, static fn(array $a, array $b): int => $b['connected_at'] <=> $a['connected_at']);

        return $result;
    }

    /** Ends the whole connection. False if this manager has no such connection or it has already ended. */
    public function revokeForUser(int $userId, string $family): bool
    {
        return $this->credentials->revokeConnection($userId, $family);
    }
}
