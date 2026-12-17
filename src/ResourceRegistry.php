<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Closure;
use LogicException;

final class ResourceRegistry
{
    private array $resources = [];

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
