<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/** Brings the browser back to an authorization request after the manager login, which has no return address of its own. */
final class SignInReturn
{
    // No dots: they mean nesting in a Laravel session, which may stand behind $_SESSION.
    private const KEY = 'eoas_sign_in';

    private const TTL = 600;

    /** Keeps only the query of a request that passed all checks; the address is always our own authorization page. */
    public static function remember(string $query): void
    {
        $_SESSION[self::KEY] = ['query' => $query, 'expires' => time() + self::TTL];
    }

    public static function forget(): void
    {
        unset($_SESSION[self::KEY]);
    }

    /** Works once, and only for a signed-in manager. */
    public static function take(?string $issuer): ?string
    {
        $pending = $_SESSION[self::KEY] ?? null;
        if ($pending === null || empty($_SESSION['mgrValidated'])) {
            return null;
        }
        self::forget();
        if ($issuer === null || !is_array($pending) || !is_string($pending['query'] ?? null)
            || ($pending['expires'] ?? 0) <= time() || !preg_match('~^[\x21-\x7e]+$~D', $pending['query'])) {
            return null;
        }

        return $issuer . '/oauth/authorize?' . $pending['query'];
    }
}
