<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Support\Facades\DB;

/** Clients kept in the database. Secrets are stored only as password hashes. */
final class ClientStore
{
    public const TABLE = 'eoas_clients';

    public const MAX_ID_LENGTH = 191;

    private const UNUSED_TTL = 86400;

    public function find(string $id): ?array
    {
        $row = DB::table(self::TABLE)->useWritePdo()->where('id_hash', hash('sha256', $id))->first();
        if ($row === null || $row->client_id !== $id || ($row->kind === 'dcr' && $row->expires_at !== null && $row->expires_at <= time())) {
            return null;
        }

        return [
            'app_key' => $row->app_key,
            'kind' => $row->kind,
            'user_id' => (int)($row->user_id ?? 0),
            'client_name' => $row->name,
            'redirect_uris' => json_decode($row->redirect_uris, true),
            'auth_methods' => json_decode($row->auth_methods, true),
            'secret_hash' => $row->secret_hash,
            'fresh_until' => (int)($row->fresh_until ?? 0),
        ];
    }

    /** Keeps the last valid copy of a client ID metadata document. */
    public function saveDocument(string $id, string $appKey, string $name, array $redirectUris, int $freshUntil): void
    {
        Credentials::requireTransactionalStorage(self::TABLE);
        DB::table(self::TABLE)->upsert([
            'id_hash' => hash('sha256', $id),
            'client_id' => $id,
            'app_key' => $appKey,
            'kind' => 'cimd',
            'name' => $name,
            'redirect_uris' => json_encode($redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'auth_methods' => '["none"]',
            'created_at' => time(),
            'fresh_until' => $freshUntil,
        ], ['id_hash'], ['app_key', 'name', 'redirect_uris', 'fresh_until']);
    }

    /** Returns the only copy of the secret, or null for a public client. */
    public function create(string $kind, string $appKey, string $name, array $redirectUris, array $methods, ?int $userId = null): array
    {
        Credentials::requireTransactionalStorage(self::TABLE);
        $now = time();
        $id = $kind . '-' . bin2hex(random_bytes(16));
        // 64 characters stay below bcrypt's 72-byte limit.
        $secret = $methods === ['none'] ? null : bin2hex(random_bytes(32));
        DB::table(self::TABLE)->insert([
            'id_hash' => hash('sha256', $id),
            'client_id' => $id,
            'app_key' => $appKey,
            'kind' => $kind,
            'user_id' => $userId,
            'name' => $name,
            'redirect_uris' => json_encode($redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'auth_methods' => json_encode($methods, JSON_THROW_ON_ERROR),
            'secret_hash' => $secret === null ? null : password_hash($secret, PASSWORD_DEFAULT),
            'created_at' => $now,
            'expires_at' => $kind === 'dcr' ? $now + self::UNUSED_TTL : null,
        ]);

        return ['client_id' => $id, 'client_secret' => $secret, 'created_at' => $now];
    }

    /** Manual clients of one manager, or of all with null. Newest first, without the secret hashes. */
    public function manual(?int $userId): array
    {
        $query = DB::table(self::TABLE)->useWritePdo()->where('kind', 'manual');
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query->orderByDesc('created_at')->orderBy('id_hash')->get()->map(static fn(object $row): array => [
            'client_id' => $row->client_id,
            'user_id' => (int)$row->user_id,
            'app' => $row->app_key,
            'name' => $row->name,
            'redirect_uris' => json_decode($row->redirect_uris, true),
            'created_at' => (int)$row->created_at,
            'last_used_at' => $row->last_used_at === null ? null : (int)$row->last_used_at,
        ])->all();
    }

    /** With a user ID, deletes only a client of that manager. */
    public function deleteManual(string $id, ?int $userId): bool
    {
        $query = DB::table(self::TABLE)->where('id_hash', hash('sha256', $id))->where('kind', 'manual');
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query->delete() === 1;
    }

    /** Keeps an unused client from expiring before its code does. False if it is already gone. */
    public function keep(string $id): bool
    {
        $query = DB::table(self::TABLE)->useWritePdo()->where('id_hash', hash('sha256', $id));
        $until = time() + 900;
        (clone $query)->where('kind', 'dcr')->where('expires_at', '<', $until)->update(['expires_at' => $until]);

        return $query->exists();
    }

    public function markUsed(string $id): void
    {
        $query = DB::table(self::TABLE)->where('id_hash', hash('sha256', $id));
        (clone $query)->where('kind', 'dcr')->update(['last_used_at' => time(), 'expires_at' => null]);
        $query->where('kind', '<>', 'dcr')->update(['last_used_at' => time()]);
    }

    public function purgeUnused(): void
    {
        DB::table(self::TABLE)->where('kind', 'dcr')->whereNull('last_used_at')->where('expires_at', '<=', time())->delete();
    }
}
