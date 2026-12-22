<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

final class ManagerUrl
{
    public static function to(string $path = ''): string
    {
        $base = defined('EVO_MANAGER_URL') ? (string)EVO_MANAGER_URL : (string)evo()->getConfig('site_manager_url');

        return rtrim($base !== '' ? $base : '/manager', '/') . '/' . ltrim($path, '/');
    }
}
