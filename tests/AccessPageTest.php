<?php

declare(strict_types=1);

use BladeUI\Icons\Factory as Icons;
use BladeUI\Icons\Svg;
use EvolutionCMS\eOpenAuthServer\AccessController;
use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\ClientStore;
use EvolutionCMS\eOpenAuthServer\eOpenAuthServerServiceProvider;
use EvolutionCMS\eOpenAuthServer\ManagerTheme;
use EvolutionCMS\eOpenAuthServer\ManualClients;
use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_09_000001_create_eoas_credentials', '2026_12_15_000001_create_eoas_apps_and_clients',
    '2026_12_15_000002_add_eoas_clients_fresh_until', '2026_12_15_000003_add_eoas_credentials_usage'])->getConnection();
$schema = $connection->getSchemaBuilder();
register_shutdown_function(static fn() => $schema->dropIfExists('users'));
$schema->create('users', static function ($table): void {
    $table->integer('id');
    $table->string('username');
});
$connection->table('users')->insert(['id' => 7, 'username' => 'anna <b>']);
renderViews();
app()->instance('redirect', new class {
    public function away(string $url): RedirectResponse
    {
        return new RedirectResponse($url);
    }
});
app()->instance(Icons::class, new class {
    public function svg(string $name): Svg
    {
        return new Svg($name, '<svg></svg>');
    }
});

// The real routes and the menu listener, as the provider registers them.
$events = new Dispatcher(app());
$router = new Router($events, app());
app()->instance('events', $events);
app()->instance('router', $router);
config()->set('app.middleware.mgr', ['session-and-csrf']);
$provider = new eOpenAuthServerServiceProvider(app());
$provider->register();
$provider->boot();
verify($router->getMiddlewareGroups()['mgr'] === ['session-and-csrf'], 'The manager group is registered if missing');
$routes = [];
foreach ($router->getRoutes() as $route) {
    if (str_starts_with($route->uri(), AccessController::PATH)) {
        verify($route->middleware() === ['mgr'], 'Manager session and CSRF check: ' . $route->uri());
        $routes[$route->getActionMethod()] = $route->methods()[0] . substr($route->uri(), strlen(AccessController::PATH));
    }
}
verify($routes === ['index' => 'GET', 'save' => 'POST', 'add' => 'POST/apps', 'remove' => 'POST/apps/remove', 'removeClient' => 'POST/clients/remove'],
    'Changes only by POST');

$origin = 'https://site.example.test';
app(ResourceRegistry::class)->register('/mcp/content', 'Site <content>', ['mcp:read' => 'Read'], ['mcp:read'], static fn(): array => []);
$label = new class implements Stringable {
    public string $text = 'MCP tokens';

    public function __toString(): string
    {
        return $this->text;
    }
};
app(ResourceRegistry::class)->addPage($label, 'https://site.test/manager/emcp/tokens?a=1&b=2');
app(ResourceRegistry::class)->addPage('Hidden <page>', 'https://site.test/manager/hidden', static fn(): bool => false);
app(ResourceRegistry::class)->addPage('', 'https://site.test/manager/nameless');
foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,x', '//evil.test/x', 'manager/relative', ''] as $i => $url) {
    app(ResourceRegistry::class)->addPage('Unsafe ' . $i, $url);
}
app(ResourceRegistry::class)->addPage('Site path', '/manager/emcp/settings');
$controller = app(AccessController::class);
$apps = new AppCatalog();
$manuals = new ManualClients();
$send = static fn(string $action, array $form = [], string $host = 'https://site.example.test'): Response
    => $controller->$action(Request::create("$host/manager/eoas/access", $action === 'index' ? 'GET' : 'POST', $form));
/** Follows the redirect after a change and returns the page. */
$done = static function (Response $response) use ($send): string {
    verify($response instanceof RedirectResponse && $response->getTargetUrl() === '/manager/eoas/access', 'Returns to the page');

    return $send('index')->getContent();
};
$client = $manuals->createForUser(7, 'gemini', [], 'Office <i>');
$custom = $apps->add('Old', ['https://old.example.test/cb']);
$before = [$apps->all(), $manuals->all()];
$menu = static fn(): array => unserialize(Event::dispatch('evolution.OnManagerMenuPrerender', [['menu' => ['site' => ['site']]]])[0]);

// Without the permission nothing is shown, changed or listed in the menu.
foreach ([[], ['mgrValidated' => 1, 'mgrPermissions' => []], ['mgrPermissions' => ['settings' => 1]],
    ['webValidated' => 1, 'webPermissions' => ['settings' => 1]]] as $session) {
    $_SESSION = $session;
    foreach (['index' => [], 'save' => ['shown' => ['chatgpt' => '1']], 'add' => ['name' => 'New', 'callbacks' => 'https://new.example.test/cb'],
        'remove' => ['app' => $custom], 'removeClient' => ['client_id' => $client['client_id']]] as $action => $form) {
        $response = $send($action, $form);
        verify($response->getStatusCode() === 403 && !str_contains($response->getContent(), 'ChatGPT'), "No permission: $action " . json_encode($session));
    }
    verify($menu() === ['site' => ['site']], 'No menu entry without the permission');
}
verify([$apps->all(), $manuals->all()] === $before && evo()->log === [], 'Refused requests change nothing');
$_SESSION = ['mgrValidated' => 1, 'mgrInternalKey' => 1, 'mgrPermissions' => ['settings' => 1], '_token' => str_repeat('t', 40)];
verify(array_keys($menu()) === ['site', 'eoas_access'] && $menu()['eoas_access'][1] === 'tools' && $menu()['eoas_access'][3] === '/manager/eoas/access',
    'Menu entry in Tools');

// The page: escaped, with a token in every form and no text of its own.
$page = $send('index');
$html = $page->getContent();
verify($page->getStatusCode() === 200 && str_contains((string)$page->headers->get('Cache-Control'), 'no-store'), 'Page');
verify(fixedText('access') === '', 'Text outside the language file: ' . fixedText('access'));
verify(!str_contains($html, 'eOpenAuthServer::'), 'Every text exists');
verify(str_contains($html, 'Office &lt;i&gt;') && str_contains($html, 'anna &lt;b&gt;') && str_contains($html, 'Site &lt;content&gt;')
    && !preg_match('~<i>|anna <b>|<content>~', $html), 'Values are escaped');
verify(!str_contains($html, $client['client_secret']) && !str_contains($html, '$2y$'), 'No secrets on the page');
$chats = strpos($html, 'Addresses for chats');
$status = strpos($html, '<h2>Status</h2>');
verify($chats !== false && $status !== false && $chats < $status, 'The address to copy comes first');
verify(!str_contains($html, 'Unsafe') && str_contains($html, '<a href="/manager/emcp/settings">Site path</a>'), 'Only web addresses and site paths are linked');
verify(str_contains($html, 'navigator.clipboard.writeText(element.dataset.copy)') && str_contains($html, 'getSelection().selectAllChildren('),
    'Copy writes the address, or selects it where the clipboard is not available');
verify(str_contains($html, '<a href="https://site.test/manager/emcp/tokens?a=1&amp;b=2">MCP tokens</a>'), 'A package links back to its own page');
verify(!str_contains($html, 'Hidden') && !str_contains($html, 'nameless'), 'Pages the manager may not open, and pages without a label, are left out');
$label->text = 'Токени MCP';
verify(str_contains($send('index')->getContent(), '>Токени MCP</a>'), 'A label is read when the page is shown');
verify(str_contains($html, '<button type="button" class="copy" data-copy="' . $origin . '/mcp/content" data-copied="Copied">Copy</button>'), 'An address is copied with one click');
foreach (['https://chatgpt.com/connector/oauth/*', 'client metadata document', 'registers itself', 'client ID and secret', $origin . '/mcp/content',
    'data-check="' . $origin . '/.well-known/oauth-authorization-server"', 'data-check="' . $origin . '/.well-known/oauth-protected-resource/mcp/content"',
    'disconnects its connected managers at once', 'location ^~ /.well-known/oauth- {', 'RewriteRule ^\.well-known/oauth-authorization-server/?$', 'RewriteRule ^\.well-known/oauth-protected-resource'] as $text) {
    verify(str_contains($html, $text), "The page shows: $text");
}
$document = new DOMDocument();
$document->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NOERROR);
$xpath = new DOMXPath($document);
$count = static fn(string $query): int => $xpath->query($query)->length;
verify($count('//form') === 4 && $count('//form[@method="post"][input[@name="_token"][string-length(@value) >= 40]]') === 4, 'Every form has a CSRF token');
verify($count('//form[@data-confirm][@id="remove-' . $custom . '"][input[@name="app"]]') === 1 && $count('//button[@form]') === 1
    && $count('//form[@data-confirm][input[@name="client_id"]]') === 1, 'Deletions ask first, and built-in applications have no delete button');

// Switches: only what was changed on the form is saved.
$form = ['shown' => [], 'enabled' => []];
foreach ($apps->all() as $key => $app) {
    $form['shown'][$key] = $form['enabled'][$key] = '1';
}
$disabled = static fn(): array => array_keys(array_filter($apps->all(), static fn(array $app): bool => !$app['enabled']));
verify(str_contains($done($send('save', $form)), 'Nothing was changed') && evo()->log === [], 'Nothing to save');
$apps->setEnabled('grok', false);
unset($form['enabled']['chatgpt'], $form['enabled'][$custom]);
$html = $done($send('save', $form));
verify($disabled() === ['chatgpt', 'grok', $custom], 'A later change of another administrator stays');
verify(str_contains($html, 'applications are saved') && !str_contains($send('index')->getContent(), 'applications are saved'), 'The message is shown once');
verify(evo()->log === ["eOpenAuthServer: Applications: disabled ChatGPT (chatgpt), disabled Old ($custom)"], 'Logged change');
foreach ([[], ['enabled' => ['chatgpt' => '1']], ['shown' => 'x', 'enabled' => 'y'], ['shown' => ['missing' => '0'], 'enabled' => ['missing' => '1']]] as $odd) {
    $send('save', $odd);
    verify($disabled() === ['chatgpt', 'grok', $custom], 'An incomplete form changes nothing: ' . json_encode($odd));
}
$send('save', ['shown' => ['chatgpt' => '0', 'grok' => '0'], 'enabled' => ['chatgpt' => '1', 'grok' => '1']]);
verify($disabled() === [$custom], 'Switched on again');

// A custom application: every invalid field has its own message and the input stays.
evo()->log = [];
$total = count($apps->all());
$page = $send('add', ['name' => ' ', 'callbacks' => "https://app.example.test/cb\nhttp://evil.example.test/<script>", 'cimd_hosts' => 'https://app.example.test']);
$html = $page->getContent();
verify($page->getStatusCode() === 422 && substr_count($html, 'class="error"') === 3 && substr_count($html, 'aria-invalid="true"') === 3, 'Messages at the fields');
verify(str_contains($html, 'http://evil.example.test/&lt;script&gt;</textarea>'), 'The input is kept and escaped');
$many = static fn(string $format, int $number): string => implode("\n", array_map(static fn(int $n): string => sprintf($format, $n), range(1, $number)));
foreach ([['callbacks' => ''], ['callbacks' => ['x']], ['callbacks' => 'https://*.example.test/cb'], ['callbacks' => 'https://app.example.test/*/cb'],
    ['callbacks' => $many('https://app.example.test/%d', 21)], ['name' => str_repeat('x', 101)], ['name' => "a\u{202E}b"], ['name' => "\xff"],
    ['cimd_hosts' => 'App.example.test'], ['cimd_hosts' => $many('h%d.example.test', 11)]] as $number => $bad) {
    $page = $send('add', $bad + ['name' => 'App', 'callbacks' => 'https://app.example.test/cb', 'cimd_hosts' => '']);
    verify($page->getStatusCode() === 422 && substr_count($page->getContent(), 'class="error"') === 1 && !str_contains($page->getContent(), 'eOpenAuthServer::'),
        "Invalid application $number");
}
verify(count($apps->all()) === $total && evo()->log === [], 'Invalid input saves nothing');
$html = $done($send('add', ['name' => ' My <app> ', 'cimd_hosts' => " app.example.test \r\n",
    'callbacks' => "https://app.example.test/cb\r\n\r\n https://app.example.test/oauth/* \r\nhttps://app.example.test/cb"]));
$added = $apps->matchCallback('https://app.example.test/oauth/1');
verify($added['callbacks'] === ['https://app.example.test/cb', 'https://app.example.test/oauth/*'] && $added['cimd_hosts'] === ['app.example.test']
    && $added['name'] === 'My <app>', 'Added application');
verify(str_contains($html, 'My &lt;app&gt;') && !str_contains($html, '<app>'), 'A custom name is escaped');
verify(count(evo()->log) === 1 && str_contains(evo()->log[0], 'My &lt;app&gt;'), 'The log shows HTML, so names are escaped');
foreach (['chatgpt', 'missing', ''] as $key) {
    verify(str_contains($done($send('remove', ['app' => $key])), 'no such application'), "Cannot delete: $key");
}
$done($send('remove', ['app' => $added['key']]));
verify(!isset($apps->all()[$added['key']]) && count($apps->all()) === $total && count(evo()->log) === 2, 'Deleted application');

// Manual clients of every manager.
evo()->log = [];
$orphan = $manuals->createForUser(99, 'gemini');
verify(str_contains($send('index')->getContent(), 'manager #99'), 'Owner without an account');
$registered = (new ClientStore())->create('dcr', 'chatgpt', '', ['https://chatgpt.com/connector/oauth/a'], ['none'])['client_id'];
foreach ([$registered, 'missing', ''] as $id) {
    verify(str_contains($done($send('removeClient', ['client_id' => $id])), 'no such client') && evo()->log === [], "Not a manual client: $id");
}
$done($send('removeClient', ['client_id' => $client['client_id']]));
verify(array_column($manuals->all(), 'client_id') === [$orphan['client_id']], 'Deleted client');
verify(evo()->log === ["eOpenAuthServer: Deleted client {$client['client_id']} of manager #7"], 'Logged deletion');

// Status of the issuer.
$settings = config('cms.settings.eOpenAuthServer');
verify(str_contains($send('index')->getContent(), 'matches the address'), 'The issuer matches');
verify(str_contains($send('index', [], 'https://www.example.test')->getContent(), 'differs from the address of this site, <code>https://www.example.test</code>'),
    'Another address');
foreach (['issuer is not set' => ['issuer' => ''], 'is not valid' => ['issuer' => 'https://site.example.test/<x>'], 'switched off in its' => ['enable' => false]] as $text => $change) {
    config()->set('cms.settings.eOpenAuthServer', $change + $settings);
    $html = $send('index')->getContent();
    verify(str_contains($html, $text) && !str_contains($html, 'data-check="') && str_contains($html, 'after the issuer is set') && !str_contains($html, '<x>'),
        "Status: $text");
}
config()->set('cms.settings.eOpenAuthServer', $settings);

// Evo 3.5 and 3.6 disagree about what "dark" means for pages.
foreach ([[[], 0, true, false], [[], 1, false, false], [[], 3, true, false], [[], 4, true, true], [['EVO_themeMode' => '4'], 1, true, true],
    [['EVO_themeMode' => '2', 'MODX_themeMode' => '4'], 4, false, false], [['MODX_themeMode' => '4'], 0, true, true],
    [['EVO_themeMode' => 'x'], 4, true, true], [['EVO_themeMode' => '9'], 1, false, false], [['EVO_themeMode' => ['4']], 1, false, false]] as $case) {
    [$cookies, $site, $old, $new] = $case;
    verify(ManagerTheme::isDark($cookies, $site, '3.5.12') === $old && ManagerTheme::isDark($cookies, $site, '3.6.0') === $new, 'Theme: ' . json_encode($case));
}
verify(!ManagerTheme::isDark([], 3, '3.6.0-beta1'), 'Pre-release of 3.6');
evo()->settings['manager_theme_mode'] = 4;
verify(str_contains($send('index')->getContent(), 'class="dark"'), 'Dark page');

// Pass a directory to save the pages for screenshots.
if (($argv[1] ?? '') !== '') {
    $manuals->createForUser(7, 'gemini', [], 'Office');
    file_put_contents($argv[1] . '/access-dark.html', $send('index')->getContent());
    evo()->settings['manager_theme_mode'] = 1;
    file_put_contents($argv[1] . '/access-light.html', $send('add', ['callbacks' => 'x'])->getContent());
}

echo "Access page tests passed\n";
