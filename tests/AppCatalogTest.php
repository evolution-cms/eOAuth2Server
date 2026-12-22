<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\CallbackPattern;
use EvolutionCMS\eOpenAuthServer\ClientStore;
use Illuminate\Database\QueryException;

require __DIR__ . '/bootstrap.php';

$connection = boot(['2026_12_15_000001_create_eoas_apps_and_clients'])->getConnection();
$apps = new AppCatalog();

verify(array_keys($apps->enabled()) === ['chatgpt', 'claude', 'gemini', 'perplexity', 'grok', 'copilot', 'm365', 'github', 'mistral'],
    'Built-in applications are enabled by default');
foreach ($apps->all() as $app) {
    foreach ($app['callbacks'] as $callback) {
        $uri = str_replace('*', 'Abc-1._~', $callback);
        verify($apps->matchCallback($uri)['key'] === $app['key'], 'Built-in callback matches: ' . $callback);
    }
    foreach ($app['cimd_hosts'] as $host) {
        verify($apps->matchCimdHost($host)['key'] === $app['key'], 'Built-in CIMD host matches: ' . $host);
    }
}

foreach ([
    'look-alike host' => 'https://chatgpt.com.evil.test/connector/oauth/abc',
    'userinfo host' => 'https://chatgpt.com@evil.test/connector/oauth/abc',
    'userinfo' => 'https://user@chatgpt.com/connector/oauth/abc',
    'subdomain' => 'https://www.chatgpt.com/connector/oauth/abc',
    'host case' => 'https://ChatGPT.com/connector/oauth/abc',
    'scheme case' => 'HTTPS://chatgpt.com/connector/oauth/abc',
    'path case' => 'https://chatgpt.com/Connector/oauth/abc',
    'plain http' => 'http://chatgpt.com/connector/oauth/abc',
    'port' => 'https://chatgpt.com:8443/connector/oauth/abc',
    'default port' => 'https://chatgpt.com:443/connector/oauth/abc',
    'encoded slash' => 'https://chatgpt.com/connector/oauth/a%2fb',
    'encoded dots' => 'https://chatgpt.com/connector/oauth/%2e%2e',
    'backslash' => 'https://chatgpt.com/connector/oauth/a\\b',
    'extra segment' => 'https://chatgpt.com/connector/oauth/a/b',
    'trailing slash' => 'https://chatgpt.com/connector/oauth/a/',
    'empty segment' => 'https://chatgpt.com/connector/oauth/',
    'dot segment' => 'https://chatgpt.com/connector/oauth/.',
    'parent segment' => 'https://chatgpt.com/connector/oauth/..',
    'double dot' => 'https://chatgpt.com/connector/oauth/a..b',
    'query' => 'https://chatgpt.com/connector/oauth/abc?x=1',
    'fragment' => 'https://chatgpt.com/connector/oauth/abc#x',
    'line break' => "https://chatgpt.com/connector/oauth/abc\n",
    'literal star' => 'https://chatgpt.com/connector/oauth/*',
    'exact callback with query' => 'https://claude.ai/api/mcp/auth_callback?x=1',
    'Google test host' => 'https://oauth-redirect-test.googleusercontent.com/r/abc',
    'Grok on loopback' => 'http://localhost:8787/callback',
    'exact callback without its slash' => 'https://grok.com/connectors-oauth-exchange-code',
    'loopback port' => 'http://127.0.0.1:33419/',
    'loopback without port' => 'http://127.0.0.1/',
    'loopback name' => 'http://localhost:33418/',
    'empty' => '',
] as $case => $uri) {
    verify($apps->matchCallback($uri) === null, 'Rejected callback: ' . $case);
}
foreach (['chatgpt.com.evil.test', 'ChatGPT.com', 'www.chatgpt.com', 'chatgpt.com:443', ''] as $host) {
    verify($apps->matchCimdHost($host) === null, 'Rejected CIMD host: ' . $host);
}
verify($apps->matchCallbacks(['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'])['key'] === 'claude',
    'Callbacks of one application');
verify($apps->matchCallbacks(['https://claude.ai/api/mcp/auth_callback', 'https://vscode.dev/redirect']) === null, 'Mixed applications');
verify($apps->matchCallbacks([]) === null, 'No callbacks match nothing');

$apps->setEnabled('chatgpt', false);
$apps->setEnabled('chatgpt', false);
verify($apps->find('chatgpt') === null && $apps->matchCimdHost('chatgpt.com') === null
    && $apps->matchCallback('https://chatgpt.com/connector/oauth/abc') === null, 'Disabled application matches nothing');
verify($apps->all()['chatgpt']['enabled'] === false, 'Disabled application stays listed');
$apps->setEnabled('chatgpt', true);
verify($apps->find('chatgpt')['name'] === 'ChatGPT', 'Application can be enabled again');
rejects(fn() => $apps->setEnabled('missing', true), 'app: unknown', 'Unknown application');
rejects(fn() => $apps->remove('chatgpt'), 'app: built_in', 'Built-in application');

foreach (['', '  ', "a\nb", str_repeat('a', 101), "\xff"] as $name) {
    rejects(fn() => $apps->add($name, ['https://app.example.test/cb']), 'name: invalid', 'Application name');
}
foreach ([
    'http://app.example.test/cb', 'http://127.0.0.1/cb', 'http://127.0.0.1:8390/*', 'http://127.0.0.1.evil.test:8390/cb',
    'http://127.0.0.1:0/cb', 'https://app.example.test:65536/cb', 'https://*.example.test/cb', 'https://*/cb',
    'https://app.example.test/*/cb', 'https://app.example.test/cb-*', 'https://app.example.test/cb?x=*',
    'https://app.example.test/%41/*', 'https://app.example.test/a/../*', 'https://app.example.test/a/%2E./b',
    'https://app.example.test/a%2fb', 'https://user@app.example.test/cb', 'https://app.example.test/cb#x',
    'https://app.example.test', 'https://App.example.test/cb', 'https://app.example.test/a b', 'javascript://x/y', 'app:/cb',
] as $callback) {
    rejects(fn() => $apps->add('Custom', [$callback]), 'callbacks: invalid', $callback);
}
rejects(fn() => $apps->add('Custom', []), 'callbacks: count', 'No callbacks');
rejects(fn() => $apps->add('Custom', [['https://app.example.test/cb']]), 'callbacks: invalid', 'Callback type');
foreach (['https://app.example.test', 'app.example.test:443', '*.example.test', 'App.example.test', ''] as $host) {
    rejects(fn() => $apps->add('Custom', ['https://app.example.test/cb'], [$host]), 'cimd_hosts: invalid', $host);
}

$key = $apps->add(' Custom ', ['https://app.example.test:8443/cb/*/*', 'http://127.0.0.1:8390/callback'], ['app.example.test']);
verify($apps->find($key)['name'] === 'Custom' && $apps->matchCimdHost('app.example.test')['key'] === $key, 'Custom application');
verify($apps->matchCallback('https://app.example.test:8443/cb/a/b')['key'] === $key, 'Two wildcard segments');
verify($apps->matchCallback('https://app.example.test:8443/cb/a') === null, 'Missing wildcard segment');
verify($apps->matchCallback('https://app.example.test:8443/cb/a/.') === null, 'Dot segment in the last wildcard');
verify($apps->matchCallback('http://127.0.0.1:8390/callback')['key'] === $key, 'Exact loopback callback');
$apps->setEnabled($key, false);
verify($apps->find($key) === null, 'Custom application can be disabled');
$apps->setEnabled($key, true);
verify($apps->find($key) !== null, 'Custom application can be enabled');

(new ClientStore())->create('manual', $key, '', ['http://127.0.0.1:8390/callback'], ['client_secret_post']);
$apps->remove($key);
verify(!isset($apps->all()[$key]) && !$connection->table('eoas_clients')->exists(), 'Removal deletes the application and its clients');
rejects(fn() => $apps->remove($key), 'app: unknown', 'Removed application');

$connection->table('eoas_apps')->insert(['app_key' => 'custom-broken', 'name' => 'Broken', 'callbacks' => '["https://*/cb",', 'enabled' => true, 'created_at' => 1]);
verify(!isset($apps->all()['custom-broken']), 'Malformed rows are ignored');
verify(CallbackPattern::parse('https://app.example.test/cb?source=evo')?->matches('https://app.example.test/cb?source=evo') === true,
    'Exact callback may carry a query');

if ($connection->getDriverName() !== 'sqlite') {
    $connection->statement('ALTER TABLE `' . $connection->getTablePrefix() . 'eoas_apps` ENGINE = MyISAM');
    $message = '';
    try {
        $apps->setEnabled('chatgpt', false);
    } catch (RuntimeException $error) {
        $message = $error->getMessage();
    }
    verify(str_contains($message, 'eoas_apps table to exist and use InnoDB'), 'MyISAM must fail closed');
}

$connection->getSchemaBuilder()->drop('eoas_apps');
$failed = false;
try {
    $apps->enabled();
} catch (QueryException) {
    $failed = true;
}
verify($failed, 'A missing table must not fall back to the defaults');

echo "Application catalog tests passed\n";
