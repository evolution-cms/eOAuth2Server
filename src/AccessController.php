<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** The "OAuth access" page of the manager. The "mgr" middleware group checks the session and the CSRF token. */
final class AccessController
{
    public const PATH = 'eoas/access';

    public function __construct(
        private readonly Issuer $issuer,
        private readonly ResourceRegistry $resources,
        private readonly AppCatalog $apps,
        private readonly ManualClients $clients,
    ) {
    }

    public static function allowed(): bool
    {
        return evo()->isLoggedIn('mgr') && evo()->hasPermission('settings', 'mgr');
    }

    public function index(Request $request): Response
    {
        return $this->guard(fn(): Response => $this->page($request));
    }

    /** Applies only what was changed on the form, so that an old page does not undo the work of another administrator. */
    public function save(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $form = $request->request->all();
            $shown = is_array($form['shown'] ?? null) ? $form['shown'] : [];
            $checked = is_array($form['enabled'] ?? null) ? $form['enabled'] : [];
            $changes = [];
            foreach ($this->apps->all() as $key => $app) {
                $enabled = isset($checked[$key]);
                if (!isset($shown[$key]) || $enabled === ($shown[$key] === '1') || $enabled === $app['enabled']) {
                    continue;
                }
                $this->apps->setEnabled($key, $enabled);
                $changes[] = ($enabled ? 'enabled ' : 'disabled ') . self::label($app);
            }
            if ($changes === []) {
                return $this->back(__('eOpenAuthServer::global.access.unchanged'));
            }
            $this->log('Applications: ' . implode(', ', $changes));

            return $this->back(__('eOpenAuthServer::global.access.saved'));
        });
    }

    public function add(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $input = [];
            foreach (['name', 'callbacks', 'cimd_hosts'] as $field) {
                $input[$field] = self::text($request, $field);
            }
            $callbacks = self::lines($input['callbacks']);
            $hosts = self::lines($input['cimd_hosts']);
            $errors = AppCatalog::errors($input['name'], $callbacks, $hosts);
            if ($errors !== []) {
                return $this->page($request, $input, $errors);
            }
            $key = $this->apps->add($input['name'], $callbacks, $hosts);
            $this->log('Added application ' . self::label($this->apps->all()[$key]) . ', callbacks: ' . implode(' ', $callbacks)
                . ($hosts === [] ? '' : ', document hosts: ' . implode(' ', $hosts)));

            return $this->back(__('eOpenAuthServer::global.access.custom.added', ['name' => trim($input['name'])]));
        });
    }

    public function remove(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $app = $this->apps->all()[self::text($request, 'app')] ?? null;
            if ($app === null || $app['built_in']) {
                return $this->back(__('eOpenAuthServer::global.access.custom.missing'), true);
            }
            $this->apps->remove($app['key']);
            $this->log('Deleted application ' . self::label($app));

            return $this->back(__('eOpenAuthServer::global.access.custom.removed', ['name' => $app['name']]));
        });
    }

    public function removeClient(Request $request): Response
    {
        return $this->guard(function () use ($request): Response {
            $id = self::text($request, 'client_id');
            $client = array_column($this->clients->all(), null, 'client_id')[$id] ?? null;
            if ($client === null || !$this->clients->delete($id)) {
                return $this->back(__('eOpenAuthServer::global.access.clients.missing'), true);
            }
            $this->log("Deleted client $id of manager #{$client['user_id']}");

            return $this->back(__('eOpenAuthServer::global.access.clients.removed'));
        });
    }

    /** Evo has no 403 page for routes, hence a plain response. */
    private function guard(\Closure $action): Response
    {
        ManagerLocale::apply();

        return self::allowed() ? $action()
            : new Response(e(__('eOpenAuthServer::global.access.forbidden')), 403, ['Cache-Control' => 'no-store']);
    }

    private function page(Request $request, array $input = [], array $errors = []): Response
    {
        $origin = $this->issuer->origin();
        $checks = [];
        $addresses = [];
        if ($origin !== null) {
            $checks[] = ['url' => $origin . '/.well-known/oauth-authorization-server', 'field' => 'issuer', 'value' => $origin];
            foreach ($this->resources->all() as $path => $resource) {
                $addresses[$origin . $path] = $resource['name'];
                $checks[] = ['url' => $origin . '/.well-known/oauth-protected-resource' . $path, 'field' => 'resource', 'value' => $origin . $path];
            }
        }
        return response()->view('eOpenAuthServer::access', [
            'status' => $this->status($request),
            'issuer' => (string)config('cms.settings.eOpenAuthServer.issuer', ''),
            'address' => $request->getSchemeAndHttpHost(),
            'checks' => $checks,
            'addresses' => $addresses,
            'pages' => $this->resources->pages(),
            'apps' => $this->apps->all(),
            'clients' => $this->clientsWithOwners(),
            'input' => $input + ['name' => '', 'callbacks' => '', 'cimd_hosts' => ''],
            'invalid' => $errors,
            'flash' => ManagerFlash::pull(),
            'url' => ManagerUrl::to(self::PATH),
            'dark' => ManagerTheme::isDark($_COOKIE, (int)evo()->getConfig('manager_theme_mode'), (string)evo()->getVersionData('version')),
        ], $errors === [] ? 200 : 422, ['Cache-Control' => 'no-store']);
    }

    private function clientsWithOwners(): array
    {
        $clients = $this->clients->all();
        $names = $clients === [] ? [] : DB::table('users')
            ->whereIn('id', array_unique(array_column($clients, 'user_id')))->pluck('username', 'id')->all();

        return array_map(static fn(array $client): array => $client + ['owner' => $names[$client['user_id']]
            ?? __('eOpenAuthServer::global.access.clients.unknown_owner', ['id' => $client['user_id']])], $clients);
    }

    private function status(Request $request): string
    {
        if (!config('cms.settings.eOpenAuthServer.enable', true)) {
            return 'disabled';
        }
        if ((string)config('cms.settings.eOpenAuthServer.issuer', '') === '') {
            return 'missing';
        }

        return $this->issuer->origin() === null ? 'invalid' : ($this->issuer->matches($request) ? 'ok' : 'mismatch');
    }

    private function back(string $message, bool $error = false): Response
    {
        ManagerFlash::set($message, $error);

        return redirect()->away(ManagerUrl::to(self::PATH));
    }

    /** The manager shows log messages as HTML. */
    private function log(string $message): void
    {
        try {
            evo()->logEvent(0, 1, e($message), 'eOpenAuthServer');
        } catch (\Throwable) {
            // The change is already made; a broken log must not hide that.
        }
    }

    private static function label(array $app): string
    {
        return $app['name'] . ' (' . $app['key'] . ')';
    }

    private static function text(Request $request, string $field): string
    {
        $value = $request->request->all()[$field] ?? null;

        return is_string($value) ? $value : '';
    }

    private static function lines(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode("\n", $text)), static fn(string $line): bool => $line !== '')));
    }
}
