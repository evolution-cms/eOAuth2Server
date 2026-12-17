<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Credentials
{
    private const TABLE = 'eoas_credentials';

    private const KEEP_EXPIRED = 30 * 86400;
    private const PURGE_BATCH = 500;

    public function __construct(private readonly ClientRegistry $clients = new ClientRegistry())
    {
    }

    public function code(array $grant, string $redirect, string $challenge): string
    {
        self::requireTransactionalStorage();

        return $this->persist('code', $grant + [
            'family' => bin2hex(random_bytes(32)),
            'redirect_uri' => $redirect,
            'challenge' => $challenge,
        ], 300);
    }

    /** $owner is the only manager whose grants the client may use, or null if managers share the client. */
    public function exchange(string $kind, string $secret, string $client, ?string $resource, ?string $redirect, ?string $verifier, ?int $owner = null): array
    {
        self::requireTransactionalStorage();

        $result = DB::transaction(function () use ($kind, $secret, $client, $resource, $redirect, $verifier, $owner): ?array {
            $digest = hash('sha256', $secret);
            $row = $this->lockFamilyFor($digest);
            if (!$row || $row->kind !== $kind || !hash_equals($row->client_id, $client)
                || ($owner !== null && (int)$row->user_id !== $owner)) {
                return null;
            }
            if (($kind === 'code' && $resource === null) || ($resource !== null && $resource !== $row->resource)) {
                throw new OAuthError('invalid_target');
            }
            if ($kind === 'code' && ($row->redirect_uri !== $redirect || !self::verifies($row->challenge, $verifier))) {
                return null;
            }
            if ($row->revoked_at !== null || $row->expires_at <= time()) {
                return null;
            }
            if ($row->used_at !== null) {
                $this->revokeFamily($row->family);

                return null;
            }

            $claimed = DB::table(self::TABLE)->where('digest', $digest)->whereNull('used_at')->whereNull('revoked_at')
                ->update(['used_at' => time()]);
            if ($claimed !== 1) {
                $this->revokeFamily($row->family);

                return null;
            }

            $grant = (array)$row;
            $grant = array_intersect_key($grant, array_flip(['family', 'client_id', 'user_id', 'resource', 'scopes']));

            return [
                'token_type' => 'Bearer',
                'access_token' => $this->persist('access', $grant, 3600),
                'expires_in' => 3600,
                'refresh_token' => $this->persist('refresh', $grant, 2592000),
                'scope' => $grant['scopes'],
            ];
        }, 3);

        if ($result === null) {
            throw new OAuthError('invalid_grant');
        }
        $this->purgeExpired();

        return $result;
    }

    /** Null also while the client is unknown or its application is disabled. */
    public function access(string $secret, string $resource): ?object
    {
        self::requireTransactionalStorage();

        $row = DB::table(self::TABLE)->useWritePdo()->where('digest', hash('sha256', $secret))->where('kind', 'access')
            ->whereNull('revoked_at')->where('expires_at', '>', time())->first();

        if ($row === null || $row->resource !== $resource || $this->clients->find($row->client_id) === null) {
            return null;
        }
        $this->touch($row);

        return $row;
    }

    /** Connections of a manager that can still be used, keyed by family. */
    public function connections(int $userId): array
    {
        self::requireTransactionalStorage();

        $connections = [];
        foreach ($this->live()->where('user_id', $userId)->get() as $row) {
            $connections[$row->family]['expires_at'] = max($connections[$row->family]['expires_at'] ?? 0, (int)$row->expires_at);
        }
        // Grouped here, since MySQL and SQLite disagree about grouping by text columns.
        $rows = $connections === [] ? [] : DB::table(self::TABLE)->useWritePdo()->whereIn('family', array_keys($connections))
            ->where(static fn(Builder $query) => $query->where('kind', 'code')->orWhereNotNull('last_used_at'))->get();
        foreach ($rows as $row) {
            $connection = &$connections[$row->family];
            $connection['last_used_at'] = max($connection['last_used_at'] ?? null, $row->last_used_at === null ? null : (int)$row->last_used_at);
            if ($row->kind === 'code') {
                $connection += [
                    'client_id' => $row->client_id,
                    'resource' => $row->resource,
                    'scopes' => explode(' ', $row->scopes),
                    'redirect_uri' => $row->redirect_uri,
                    // Rows from before the creation time was stored still have the time of the code exchange.
                    'connected_at' => (int)($row->created_at ?? $row->used_at),
                ];
            }
            unset($connection);
        }

        return array_filter($connections, static fn(array $connection): bool => isset($connection['client_id']));
    }

    /** Ends a connection of this manager. False means that there was nothing to end. */
    public function revokeConnection(int $userId, string $family): bool
    {
        self::requireTransactionalStorage();
        if (!preg_match('~^[a-f0-9]{64}$~D', $family)) {
            return false;
        }

        return DB::transaction(function () use ($userId, $family): bool {
            $root = $this->lockRoot($family);
            if ($root === null || (int)$root->user_id !== $userId || !$this->live()->where('family', $family)->exists()) {
                return false;
            }
            $this->revokeFamily($family);

            return true;
        }, 3);
    }

    /** Ends every connection of a client. */
    public function revokeClient(string $client): void
    {
        self::requireTransactionalStorage();

        DB::transaction(function () use ($client): void {
            // A sorted order, so that two revocations cannot wait for each other.
            $families = DB::table(self::TABLE)->useWritePdo()->where('client_id', $client)->whereNull('revoked_at')
                ->distinct()->orderBy('family')->pluck('family');
            foreach ($families as $family) {
                $root = $this->lockRoot($family);
                if ($root !== null && $root->client_id === $client) {
                    $this->revokeFamily($family);
                }
            }
        }, 3);
    }

    public function revoke(string $secret, string $client): void
    {
        self::requireTransactionalStorage();

        DB::transaction(function () use ($secret, $client): void {
            $row = $this->lockFamilyFor(hash('sha256', $secret));
            if ($row && hash_equals($row->client_id, $client)) {
                if ($row->kind === 'refresh') {
                    $this->revokeFamily($row->family);
                } elseif ($row->kind === 'access') {
                    DB::table(self::TABLE)->where('digest', $row->digest)->whereNull('revoked_at')->update(['revoked_at' => time()]);
                }
            }
        }, 3);
    }

    public static function verifies(string $challenge, ?string $verifier): bool
    {
        return $verifier !== null && preg_match('~^[A-Za-z0-9._\~-]{43,128}$~D', $verifier)
            && hash_equals($challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
    }

    public static function requireTransactionalStorage(string ...$tables): void
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($tables ?: [self::TABLE] as $required) {
            $name = $connection->getTablePrefix() . $required;
            $table = $connection->selectOne(
                'SELECT ENGINE AS engine FROM information_schema.TABLES
                 WHERE BINARY TABLE_SCHEMA = BINARY DATABASE()
                   AND BINARY TABLE_NAME = BINARY IF(@@lower_case_table_names = 0, ?, LOWER(?))',
                [$name, $name],
                false,
            );
            if (strcasecmp($table->engine ?? '', 'InnoDB') !== 0) {
                throw new \RuntimeException("OAuth requires the $required table to exist and use InnoDB.");
            }
        }
    }

    /** Tokens that still work: a used refresh token does not. */
    private function live(): Builder
    {
        return DB::table(self::TABLE)->useWritePdo()->whereIn('kind', ['access', 'refresh'])
            ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', time());
    }

    /** Remembers the last use, at most once a minute. A failed write must not refuse a valid token. */
    private function touch(object $row): void
    {
        $now = time();
        $before = $now - 60;
        if (($row->last_used_at ?? 0) > $before) {
            return;
        }
        try {
            DB::table(self::TABLE)->where('digest', $row->digest)
                ->where(static fn(Builder $query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', $before))
                ->update(['last_used_at' => $now]);
        } catch (\Throwable) {
        }
    }

    /** Runs after the exchange is committed, so that a failure cannot undo it. */
    private function purgeExpired(): void
    {
        try {
            $old = DB::table(self::TABLE . ' as old')->useWritePdo()->where('old.expires_at', '<=', time() - self::KEEP_EXPIRED)
                // The code row is the root of a connection and stays as long as the connection has other rows.
                ->where(static fn(Builder $query) => $query->where('old.kind', '<>', 'code')
                    ->orWhereNotExists(static fn(Builder $other) => $other->from(self::TABLE . ' as other')
                        ->whereColumn('other.family', 'old.family')->where('other.kind', '<>', 'code')))
                ->limit(self::PURGE_BATCH)->get(['old.digest', 'old.family', 'old.last_used_at']);
            // A connection that goes on must still show when it was last used.
            foreach ($old->whereNotNull('last_used_at')->groupBy('family') as $family => $rows) {
                $used = (int)$rows->max('last_used_at');
                DB::table(self::TABLE)->where('family', (string)$family)->where('kind', 'code')
                    ->where(static fn(Builder $query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', $used))
                    ->update(['last_used_at' => $used]);
            }
            if ($old->isNotEmpty()) {
                DB::table(self::TABLE)->whereIn('digest', $old->pluck('digest')->all())->delete();
            }
        } catch (\Throwable) {
        }
    }

    private function revokeFamily(string $family): void
    {
        DB::table(self::TABLE)->where('family', $family)->whereNull('revoked_at')->update(['revoked_at' => time()]);
    }

    private function lockFamilyFor(string $digest): ?object
    {
        $family = DB::table(self::TABLE)->where('digest', $digest)->value('family');
        if ($family === null) {
            return null;
        }

        return $this->lockRoot($family) === null ? null
            : DB::table(self::TABLE)->where('digest', $digest)->lockForUpdate()->first();
    }

    /** Refresh and revocation serialize on the original code row. */
    private function lockRoot(string $family): ?object
    {
        return DB::table(self::TABLE)->where('family', $family)->where('kind', 'code')->lockForUpdate()->first();
    }

    private function persist(string $kind, array $values, int $ttl): string
    {
        $secret = 'eoas_' . bin2hex(random_bytes(32));
        DB::table(self::TABLE)->insert($values + [
            'digest' => hash('sha256', $secret),
            'kind' => $kind,
            'created_at' => time(),
            'expires_at' => time() + $ttl,
        ]);

        return $secret;
    }
}
