<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Closure;
use LogicException;
use Stringable;

final class ResourceRegistry
{
    /**
     * The approval page lets the manager tick each scope, defaults preselected. A resource may then
     * offer scopes it would not grant by default; older versions grant every requested scope.
     */
    public const CHOOSES_SCOPES = true;

    private array $resources = [];

    private array $pages = [];

    public function register(string $path, string $name, array $scopes, array $defaultScopes, Closure $allowedScopes): void
    {
        if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $path) || isset($this->resources[$path])) {
            throw new LogicException('Invalid or duplicate OAuth resource path');
        }

        if ($defaultScopes === [] || array_diff($defaultScopes, array_keys($scopes))) {
            throw new LogicException('Default scopes must belong to the OAuth resource');
        }

        $this->resources[$path] = compact('name', 'scopes', 'defaultScopes', 'allowedScopes');
    }

    /**
     * A manager page of the package that offers resources, linked from the "OAuth access" page so that
     * the manager can go back to it. Label and URL are read when the page is shown (a Stringable may
     * translate itself then); $visible, if given, decides for the manager who opens it.
     */
    public function addPage(string|Stringable $label, string|Stringable $url, ?Closure $visible = null): void
    {
        $this->pages[] = compact('label', 'url', 'visible');
    }

    /**
     * The pages the current manager may open.
     *
     * @return list<array{label: string, url: string}>
     */
    public function pages(): array
    {
        $pages = [];
        foreach ($this->pages as $page) {
            if ($page['visible'] === null || ($page['visible'])()) {
                $pages[] = ['label' => (string)$page['label'], 'url' => (string)$page['url']];
            }
        }

        // Only web addresses and paths of this site: a javascript: or data: URL would run in the manager on a click.
        return array_values(array_filter($pages, static fn(array $page): bool => $page['label'] !== ''
            && preg_match('~^(?:https?://[^/\s]|/(?!/))~i', $page['url']) === 1));
    }

    /** Every resource by path. */
    public function all(): array
    {
        return $this->resources;
    }

    public function find(string $path): ?array
    {
        return $this->resources[$path] ?? null;
    }
}
