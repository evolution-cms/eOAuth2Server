<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

final class ManagerLocale
{
    /** The core sets the manager's language only on its own pages. Without a translation the current locale stays. */
    public static function apply(): void
    {
        $language = basename((string)evo()->getConfig('manager_language'));
        if (preg_match('~^[A-Za-z0-9_-]+$~D', $language) && is_dir(dirname(__DIR__) . '/lang/' . $language)) {
            app()->setLocale($language);
        }
    }
}
