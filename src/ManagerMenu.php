<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

final class ManagerMenu
{
    /** Handles OnManagerMenuPrerender: adds the page to Tools for those who may open it. */
    public static function add(array $params): string
    {
        $menu = $params['menu'];
        if (AccessController::allowed()) {
            $title = e(__('eOpenAuthServer::global.access.title'));
            $icon = function_exists('svg') ? svg('tabler-plug-connected')->toHtml() : '<i class="fa fa-plug"></i>';
            $menu['eoas_access'] = ['eoas_access', 'tools', $icon . $title, ManagerUrl::to(AccessController::PATH), $title, '', '', 'main', 0, 10];
        }

        return serialize($menu);
    }
}
