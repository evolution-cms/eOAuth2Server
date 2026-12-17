<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

use EvolutionCMS\Middleware\SessionProxy;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class eOpenAuthServerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/eOpenAuthServer.php', 'cms.settings.eOpenAuthServer');
        $this->app->singleton(ResourceRegistry::class);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__);
        $this->loadMigrationsFrom($root . '/database/migrations');
        $this->loadTranslationsFrom($root . '/lang', 'eOpenAuthServer');
        $this->loadViewsFrom($root . '/views', 'eOpenAuthServer');
        Route::get('/.well-known/oauth-authorization-server', [Controller::class, 'metadata']);
        Route::get('/.well-known/oauth-protected-resource/{path}', [Controller::class, 'resource'])->where('path', '.+');
        Route::get('/oauth/metadata', [Controller::class, 'metadata']);
        Route::get('/oauth/resource/{path}', [Controller::class, 'resource'])->where('path', '.+');
        Route::match(['GET', 'POST'], '/oauth/authorize', [Controller::class, 'authorize'])
            ->middleware([StartSession::class, SessionProxy::class]);
        Route::post('/oauth/token', [Controller::class, 'token']);
        Route::post('/oauth/revoke', [Controller::class, 'revoke']);
        Route::post('/oauth/register', [Controller::class, 'register']);
        if (!Route::hasMiddlewareGroup('mgr')) {
            Route::middlewareGroup('mgr', config('app.middleware.mgr', []));
        }
        Route::middleware('mgr')->prefix(AccessController::PATH)->group(static function (): void {
            Route::get('/', [AccessController::class, 'index']);
            Route::post('/', [AccessController::class, 'save']);
            Route::post('/apps', [AccessController::class, 'add']);
            Route::post('/apps/remove', [AccessController::class, 'remove']);
            Route::post('/clients/remove', [AccessController::class, 'removeClient']);
        });
        Event::listen('evolution.OnManagerMenuPrerender', ManagerMenu::add(...));
        // The manager's start page, which the login opens. Its tree uses the same event, but always names an action.
        Event::listen('evolution.OnManagerPreFrameLoader', function (array $params): void {
            $url = ($params['action'] ?? null) === null ? SignInReturn::take($this->app->make(Issuer::class)->origin()) : null;
            if ($url !== null) {
                header('Location: ' . $url, true, 302);
                exit;
            }
        });
    }
}
