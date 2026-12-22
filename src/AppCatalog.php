<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Support\Facades\DB;

/** The applications that may connect. Built-in ones live in code; eoas_apps holds their switches and custom apps. */
final class AppCatalog
{
    public const TABLE = 'eoas_apps';

    private const CUSTOM_PREFIX = 'custom-';

    /** Name, callbacks, document hosts, and how the application gets its client ID. */
    private const BUILT_IN = [
        'chatgpt' => ['ChatGPT', [
            'https://chatgpt.com/connector_platform_oauth_redirect',
            'https://chatgpt.com/connector/oauth/*',
        ], ['chatgpt.com'], ['cimd', 'dcr']],
        'claude' => ['Claude', [
            'https://claude.ai/api/mcp/auth_callback',
            'https://claude.com/api/mcp/auth_callback',
        ], ['claude.ai'], ['cimd', 'dcr']],
        'gemini' => ['Google Gemini', [
            'https://vertexaisearch.cloud.google.com/oauth-redirect',
            'https://oauth-redirect.googleusercontent.com/r/*',
            'https://oauth-redirect.googleusercontent.com/a/*',
        ], [], ['dcr', 'manual']],
        'perplexity' => ['Perplexity', [
            'https://www.perplexity.ai/rest/connections/oauth_callback',
            'https://enterprise.perplexity.ai/rest/connections/oauth_callback',
        ], [], ['dcr', 'manual']],
        'grok' => ['Grok', [
            'https://grok.com/connectors-oauth-exchange-code/',
            'https://console.x.ai/connectors-oauth-exchange-code/',
        ], ['grok.com'], ['cimd', 'dcr']],
        'copilot' => ['Microsoft Copilot', ['https://global.consent.azure-apim.net/redirect/*'], [], ['dcr', 'manual']],
        'm365' => ['Microsoft 365 Copilot', ['https://teams.microsoft.com/api/platform/v1.0/oAuthRedirect'], [], ['manual']],
        'github' => ['GitHub Copilot (VS Code)', [
            'https://vscode.dev/redirect',
            'http://127.0.0.1:33418/',
        ], ['vscode.dev'], ['cimd', 'dcr']],
        'mistral' => ['Mistral Le Chat', ['https://callback.mistral.ai/v1/integrations_auth/oauth2_callback'], [], ['dcr', 'manual']],
    ];

    /** Every application by key, disabled ones included. */
    public function all(): array
    {
        $apps = [];
        foreach (self::BUILT_IN as $key => [$name, $callbacks, $hosts, $registration]) {
            $apps[$key] = self::app($key, $name, $callbacks, $hosts, $registration, true, true);
        }
        // A failed read must propagate: assuming the defaults would turn disabled apps back on.
        foreach (DB::table(self::TABLE)->useWritePdo()->orderBy('created_at')->orderBy('app_key')->get() as $row) {
            if (isset(self::BUILT_IN[$row->app_key])) {
                $apps[$row->app_key]['enabled'] = (bool)$row->enabled;
                continue;
            }
            $callbacks = json_decode((string)$row->callbacks, true);
            $hosts = json_decode((string)$row->cimd_hosts, true);
            if (str_starts_with($row->app_key, self::CUSTOM_PREFIX) && is_array($callbacks) && is_array($hosts)) {
                $apps[$row->app_key] = self::app($row->app_key, (string)$row->name, $callbacks, $hosts,
                    $hosts === [] ? ['dcr', 'manual'] : ['cimd', 'dcr', 'manual'], (bool)$row->enabled, false);
            }
        }

        return $apps;
    }

    public function enabled(): array
    {
        return array_filter($this->all(), static fn(array $app): bool => $app['enabled']);
    }

    /** Finds an enabled application only; use all() to see disabled ones. */
    public function find(string $key): ?array
    {
        return $this->enabled()[$key] ?? null;
    }

    public function matchCallback(string $uri): ?array
    {
        return $this->matchCallbacks([$uri]);
    }

    /** The first enabled application that owns every given callback. */
    public function matchCallbacks(array $uris): ?array
    {
        if ($uris === []) {
            return null;
        }
        foreach ($this->enabled() as $app) {
            if (array_filter($uris, static fn(string $uri): bool => !self::owns($app, $uri)) === []) {
                return $app;
            }
        }

        return null;
    }

    public function matchCimdHost(string $host): ?array
    {
        foreach ($this->enabled() as $app) {
            if (in_array($host, $app['cimd_hosts'], true)) {
                return $app;
            }
        }

        return null;
    }

    public static function owns(array $app, string $uri): bool
    {
        foreach ($app['callbacks'] as $callback) {
            if (is_string($callback) && CallbackPattern::parse($callback)?->matches($uri)) {
                return true;
            }
        }

        return false;
    }

    public function setEnabled(string $key, bool $enabled): void
    {
        Credentials::requireTransactionalStorage(self::TABLE);
        if (!isset($this->all()[$key])) {
            throw new InvalidInput('app', 'unknown');
        }
        if (isset(self::BUILT_IN[$key])) {
            DB::table(self::TABLE)->upsert(
                ['app_key' => $key, 'enabled' => $enabled, 'created_at' => time()], ['app_key'], ['enabled'],
            );
        } else {
            DB::table(self::TABLE)->where('app_key', $key)->update(['enabled' => $enabled]);
        }
    }

    /** What is wrong with a new application: a reason for each invalid field. */
    public static function errors(string $name, array $callbacks, array $cimdHosts): array
    {
        $errors = [];
        if (!preg_match('~^\P{C}{1,100}$~Du', trim($name))) {
            $errors['name'] = 'invalid';
        }
        if ($callbacks === [] || count($callbacks) > 20) {
            $errors['callbacks'] = 'count';
        } elseif (array_filter($callbacks, static fn(mixed $callback): bool => !is_string($callback) || CallbackPattern::parse($callback) === null)) {
            $errors['callbacks'] = 'invalid';
        }
        if (count($cimdHosts) > 10) {
            $errors['cimd_hosts'] = 'count';
        } elseif (array_filter($cimdHosts, static fn(mixed $host): bool => !is_string($host) || !CallbackPattern::isHost($host))) {
            $errors['cimd_hosts'] = 'invalid';
        }

        return $errors;
    }

    /** Returns the key of the new application. */
    public function add(string $name, array $callbacks, array $cimdHosts = []): string
    {
        Credentials::requireTransactionalStorage(self::TABLE);
        foreach (self::errors($name, $callbacks, $cimdHosts) as $field => $reason) {
            throw new InvalidInput($field, $reason);
        }

        // Random, so that a new application never inherits clients of a removed one.
        $key = self::CUSTOM_PREFIX . bin2hex(random_bytes(12));
        DB::table(self::TABLE)->insert([
            'app_key' => $key,
            'name' => trim($name),
            'callbacks' => json_encode(array_values(array_unique($callbacks)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'cimd_hosts' => json_encode(array_values(array_unique($cimdHosts)), JSON_THROW_ON_ERROR),
            'enabled' => true,
            'created_at' => time(),
        ]);

        return $key;
    }

    /** Removes a custom application together with its clients. */
    public function remove(string $key): void
    {
        Credentials::requireTransactionalStorage(self::TABLE, ClientStore::TABLE);
        $app = $this->all()[$key] ?? null;
        if ($app === null || $app['built_in']) {
            throw new InvalidInput('app', $app === null ? 'unknown' : 'built_in');
        }
        DB::transaction(static function () use ($key): void {
            DB::table(self::TABLE)->where('app_key', $key)->delete();
            DB::table(ClientStore::TABLE)->where('app_key', $key)->delete();
        }, 3);
    }

    private static function app(string $key, string $name, array $callbacks, array $hosts, array $registration, bool $enabled, bool $builtIn): array
    {
        return ['key' => $key, 'name' => $name, 'callbacks' => $callbacks, 'cimd_hosts' => $hosts, 'registration' => $registration,
            'enabled' => $enabled, 'built_in' => $builtIn];
    }
}
