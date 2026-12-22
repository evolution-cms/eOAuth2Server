<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\InvalidInput;
use EvolutionCMS\eOpenAuthServer\OAuthError;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as Cache;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Symfony\Component\HttpFoundation\Response;

require getenv('EVO_CORE_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'EvolutionCMS\\eOpenAuthServer\\';
    if (str_starts_with($class, $prefix)) {
        require_once dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php';
    }
}, true, true);

/** Declared before Evo's own helper, so app() and config() use the test container. */
function evo(): Container
{
    return Container::getInstance();
}

/** The parts of Evo's core that the package uses. */
final class TestCore extends Container
{
    public array $settings = [];
    public array $log = [];
    public string $version = '3.5.12';

    public function getLocale(): string
    {
        return $this['translator']->getLocale();
    }

    public function setLocale(string $locale): void
    {
        $this['translator']->setLocale($locale);
    }

    public function getConfig(string $name): mixed
    {
        return $this->settings[$name] ?? null;
    }

    public function getVersionData(string $name): string
    {
        return $this->version;
    }

    public function isLoggedIn(string $context): bool
    {
        return !empty($_SESSION[$context . 'Validated']);
    }

    public function hasPermission(string $name, string $context): int
    {
        return (int)!empty($_SESSION[$context . 'Permissions'][$name]);
    }

    public function logEvent(int $id, int $type, string $message, string $source): void
    {
        $this->log[] = "$source: $message";
    }
}

/** Makes response()->view() render the real pages, compiled to a temporary directory. */
function renderViews(): void
{
    $files = new Filesystem();
    $compiled = sys_get_temp_dir() . '/eoas-views-' . bin2hex(random_bytes(6));
    $files->makeDirectory($compiled);
    register_shutdown_function(static fn() => $files->deleteDirectory($compiled));
    $engines = new EngineResolver();
    $engines->register('blade', static fn() => new CompilerEngine(new BladeCompiler($files, $compiled), $files));
    $views = new Factory($engines, new FileViewFinder($files, []), new Dispatcher());
    $views->addNamespace('eOpenAuthServer', dirname(__DIR__) . '/views');
    app()->instance(ResponseFactory::class, new class($views) {
        public function __construct(private readonly Factory $views)
        {
        }

        public function view(string $view, array $data, int $status, array $headers): Response
        {
            return new Response($this->views->make($view, $data)->render(), $status, $headers);
        }
    });
}

/** What a page shows besides its Blade expressions. */
function fixedText(string $view): string
{
    $source = (string)file_get_contents(dirname(__DIR__) . "/views/$view.blade.php");
    foreach (['~\{\{.*?\}\}|\{!!.*?!!\}~s', '~<(style|script|pre)\b.*?</\1>~s', '~@[a-z]+(?: ?(\((?:[^()]|(?1))*\)))?~', '~<[^>]*>~'] as $pattern) {
        $source = preg_replace($pattern, '', $source);
    }

    return trim(preg_replace('~\s+~', ' ', $source));
}

/** Boots an isolated database; MySQL defaults to MyISAM so that missing engine clauses are caught. */
function boot(array $migrations): Manager
{
    $mysql = getenv('EOAS_TEST_DB_HOST') !== false;
    $database = new Manager(new TestCore());
    $database->addConnection($mysql ? [
        'driver' => getenv('EOAS_TEST_DB_DRIVER') ?: 'mysql',
        'host' => getenv('EOAS_TEST_DB_HOST'),
        'database' => 'evolution',
        'username' => 'evolution',
        'password' => 'eoas-demo-db',
        'prefix' => 'eoas_test_' . bin2hex(random_bytes(6)) . '_',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_520_ci',
        'engine' => 'MyISAM',
    ] : ['driver' => 'sqlite', 'database' => ':memory:']);
    $container = $database->getContainer();
    Container::setInstance($container);
    $config = new Config();
    foreach (['database.fetch', 'database.default', 'database.connections'] as $key) {
        $config->set($key, $container['config'][$key]);
    }
    $config->set('cms.settings.eOpenAuthServer', ['enable' => true, 'issuer' => 'https://site.example.test', 'clients' => []]);
    $container->instance('config', $config);
    $container->instance('db', $database->getDatabaseManager());
    $container->bind('db.schema', static fn() => $database->getConnection()->getSchemaBuilder());
    $container->instance(RateLimiter::class, new RateLimiter(new Cache(new ArrayStore())));
    $translations = new FileLoader(new Filesystem(), []);
    $translations->addNamespace('eOpenAuthServer', dirname(__DIR__) . '/lang');
    $container->instance('translator', new Translator($translations, 'en'));
    Facade::setFacadeApplication($container);
    foreach ($migrations as $file) {
        migrate($file);
    }

    return $database;
}

/** Runs a migration twice, since an interrupted installation may repeat it, and drops its tables at exit. */
function migrate(string $file): void
{
    $migration = require dirname(__DIR__) . '/database/migrations/' . $file . '.php';
    register_shutdown_function(static fn() => $migration->down());
    $migration->up();
    $migration->up();
}

function verify(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rejects(Closure $operation, string $expected, string $test): void
{
    try {
        $operation();
    } catch (OAuthError|InvalidInput $error) {
        verify($error->getMessage() === $expected, "$test: unexpected error " . $error->getMessage());

        return;
    }
    throw new RuntimeException("$test: expected $expected");
}
