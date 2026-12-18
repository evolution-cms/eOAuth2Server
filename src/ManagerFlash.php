<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/** A message for the next page. Uses the PHP session, which manager pages share reliably across a redirect. */
final class ManagerFlash
{
    private const KEY = 'eoas_flash';

    public static function set(string $message, bool $error = false): void
    {
        $_SESSION[self::KEY] = ['message' => $message, 'error' => $error];
    }

    public static function pull(): ?array
    {
        $flash = $_SESSION[self::KEY] ?? null;
        unset($_SESSION[self::KEY]);

        return is_array($flash) && is_string($flash['message'] ?? null) ? $flash + ['error' => false] : null;
    }
}
