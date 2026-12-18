<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/** Reads the manager theme the way the core does: the manager's own switch, then the site setting, then "dark". */
final class ManagerTheme
{
    private const DARK = 3;
    private const DARKNESS = 4;

    public static function isDark(array $cookies, int $siteMode, string $coreVersion): bool
    {
        $mode = self::DARK;
        // Evo 3.5.5 renamed the cookie.
        foreach ([$cookies['EVO_themeMode'] ?? null, $cookies['MODX_themeMode'] ?? null, $siteMode] as $value) {
            if (is_numeric($value) && (int)$value >= 1 && (int)$value <= self::DARKNESS) {
                $mode = (int)$value;
                break;
            }
        }

        // Since Evo 3.6 "dark" darkens only the header and the tree, and pages stay light.
        return $mode === self::DARKNESS || ($mode === self::DARK && version_compare($coreVersion, '3.6.0-dev', '<'));
    }
}
