<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Http\Request;

final class Issuer
{
    public function origin(): ?string
    {
        if (!config('cms.settings.eOpenAuthServer.enable', true)) {
            return null;
        }

        $issuer = (string)config('cms.settings.eOpenAuthServer.issuer', '');
        if (!preg_match('~^(https?)://(\[[0-9a-f:]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?$~iD', $issuer, $parts)) {
            return null;
        }

        $scheme = strtolower($parts[1]);
        $host = strtolower($parts[2]);
        $port = isset($parts[3]) ? (int)$parts[3] : null;
        if ($port === 0 || $port > 65535) {
            return null;
        }

        if ($scheme === 'http' && (!config('cms.settings.eOpenAuthServer.dev.allow_http_loopback', false)
            || !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))) {
            return null;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;

        return $scheme . '://' . $host . ($port !== null && $port !== $defaultPort ? ':' . $port : '');
    }

    public function matches(Request $request): bool
    {
        $origin = $this->origin();

        return $origin !== null && $origin === strtolower($request->getSchemeAndHttpHost());
    }
}
