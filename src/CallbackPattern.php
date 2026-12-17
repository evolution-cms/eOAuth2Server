<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/** An exact callback URL, or an https URL whose last path segments are "*". */
final class CallbackPattern
{
    private const HOST = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*';
    private const LOOPBACK = ['127.0.0.1', 'localhost', '[::1]'];

    private function __construct(private readonly string $base, private readonly int $wildcards)
    {
    }

    public static function parse(string $pattern): ?self
    {
        // Hosts and schemes stay case-sensitive: accepted URLs are compared byte for byte and never normalized.
        if (strlen($pattern) > 2000 || !preg_match(
            '~^(https?)://(' . self::HOST . '|\[::1\])(?::([1-9][0-9]{0,4}))?(/[\x21-\x7e]*)$~D', $pattern, $parts,
        ) || strpbrk($parts[4], '#\\"<>') !== false || (int)$parts[3] > 65535) {
            return null;
        }
        [, $scheme, $host, $port, $path] = $parts;
        if ($scheme === 'http' && ($port === '' || !in_array($host, self::LOOPBACK, true))) {
            return null;
        }
        if (!self::cleanPath(explode('?', $path, 2)[0])) {
            return null;
        }
        if (!str_contains($path, '*')) {
            return new self($pattern, 0);
        }
        if ($scheme !== 'https' || strpbrk($path, '?%') !== false || !preg_match('~^([^*]*/)(\*(?:/\*)*)$~D', $path, $split)) {
            return null;
        }

        return new self(substr($pattern, 0, -strlen($split[2])), substr_count($split[2], '*'));
    }

    public static function isHost(string $host): bool
    {
        return strlen($host) <= 253 && preg_match('~^' . self::HOST . '$~D', $host) === 1;
    }

    public static function isLoopback(string $host): bool
    {
        return in_array(strtolower($host), self::LOOPBACK, true);
    }

    public function isExact(): bool
    {
        return $this->wildcards === 0;
    }

    public function matches(string $uri): bool
    {
        if ($this->wildcards === 0) {
            return $uri === $this->base;
        }
        if (strlen($uri) > 2000 || !str_starts_with($uri, $this->base)) {
            return false;
        }
        $rest = substr($uri, strlen($this->base));

        return !str_contains($rest, '..')
            && preg_match('~^(?!\.(?:/|$))[A-Za-z0-9._\~-]+(?:/(?!\.(?:/|$))[A-Za-z0-9._\~-]+){' . ($this->wildcards - 1) . '}$~D', $rest) === 1;
    }

    public static function cleanPath(string $path): bool
    {
        return !preg_match('~(?:^|/)(?:\.|%2e){1,2}(?:/|$)|%2f|%5c~iD', $path);
    }
}
