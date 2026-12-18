<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ $dark ? 'dark' : '' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('eOpenAuthServer::global.access.title') }}</title>
    <style>
        :root { color-scheme: light; --bg: #f5f6f8; --card: #fff; --text: #1f2937; --muted: #5b6472; --line: #dfe3e8; --accent: #2563eb; --ok-bg: #ecfdf5; --ok-text: #065f46; --err-bg: #fef2f2; --err-text: #991b1b; --code-bg: #f3f4f6; --danger: #b91c1c; --link: oklch(62.5% 0.174 249); }
        html.dark { color-scheme: dark; --bg: #1b1f27; --card: #232833; --text: #e5e7eb; --muted: #a3abb8; --line: #3b4453; --accent: #2f6fed; --ok-bg: #064e3b; --ok-text: #d1fae5; --err-bg: #7f1d1d; --err-text: #fee2e2; --code-bg: #111827; --danger: #f87171; --link: oklch(62.5% 0.174 249); }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 20px; background: var(--bg); color: var(--text); font: 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 1100px; }
        h1 { font-size: 20px; margin: 0 0 4px; } h2 { font-size: 16px; margin: 0 0 8px; } p { margin: 0 0 10px; }
        section { background: var(--card); border: 1px solid var(--line); border-radius: 8px; padding: 18px; margin-top: 18px; }
        .muted { color: var(--muted); }
        .notice { border-radius: 6px; padding: 10px 12px; margin: 10px 0; overflow-wrap: anywhere; }
        .ok { background: var(--ok-bg); color: var(--ok-text); } .err { background: var(--err-bg); color: var(--err-text); }
        code, pre, textarea { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; }
        code { overflow-wrap: anywhere; } .address { user-select: all; }
        pre { background: var(--code-bg); border: 1px solid var(--line); border-radius: 6px; padding: 10px; overflow: auto; }
        ul { margin: 0 0 10px; padding-inline-start: 20px; } li { margin: 4px 0; }
        .scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: start; padding: 8px 6px; border-bottom: 1px solid var(--line); vertical-align: top; }
        th { color: var(--muted); font-weight: 600; } td div + div { margin-top: 2px; }
        .pill { display: inline-block; border: 1px solid var(--line); border-radius: 999px; padding: 0 8px; font-size: 12px; white-space: nowrap; }
        .field { max-width: 640px; margin: 14px 0; } .field label { display: block; font-weight: 600; margin-bottom: 4px; }
        input[type=text], textarea { width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 6px; background: var(--card); color: var(--text); }
        [aria-invalid=true] { border-color: var(--danger) !important; } .error { color: var(--danger); }
        input[type=checkbox] { width: 18px; height: 18px; margin: 2px 0 0; accent-color: var(--accent); }
        button { margin-top: 12px; font: inherit; font-weight: 600; border: 0; border-radius: 6px; padding: 8px 14px; background: var(--accent); color: #fff; cursor: pointer; }
        a { color: var(--link); }
        .pages { float: right; display: flex; gap: 14px; }
        button.copy { margin: 0 6px; padding: 2px 10px; font-weight: 500; } .address[data-copy] { cursor: copy; }
        button.delete { margin: 0; background: none; color: var(--danger); padding: 0; font-weight: 500; text-decoration: underline; }
        summary { cursor: pointer; font-weight: 600; } details p { margin-top: 10px; }
        :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    @if ($pages !== [])
        <nav class="pages">
            @foreach ($pages as $page)
                <a href="{{ $page['url'] }}">{{ $page['label'] }}</a>
            @endforeach
        </nav>
    @endif
    <h1>{{ __('eOpenAuthServer::global.access.title') }}</h1>
    <p class="muted">{{ __('eOpenAuthServer::global.access.intro') }}</p>
    @if ($flash !== null)
        <div class="notice {{ $flash['error'] ? 'err' : 'ok' }}" role="status">{{ $flash['message'] }}</div>
    @endif

    <section>
        <h2>{{ __('eOpenAuthServer::global.access.resources.title') }}</h2>
        @if ($addresses !== [])
            <p class="muted">{{ __('eOpenAuthServer::global.access.resources.intro') }}</p>
            <ul>
                @foreach ($addresses as $uri => $name)
                    <li>
                        <code class="address" data-copy="{{ $uri }}" title="{{ __('eOpenAuthServer::global.access.resources.copy') }}">{{ $uri }}</code>
                        <button type="button" class="copy" data-copy="{{ $uri }}" data-copied="{{ __('eOpenAuthServer::global.access.resources.copied') }}">{{ __('eOpenAuthServer::global.access.resources.copy') }}</button>
                        <span class="muted">{{ $name }}</span>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="muted">{{ __('eOpenAuthServer::global.access.resources.' . ($checks === [] ? 'no_issuer' : 'empty')) }}</p>
        @endif
    </section>

    <section>
        <h2>{{ __('eOpenAuthServer::global.access.status.title') }}</h2>
        <p class="notice {{ $status === 'ok' ? 'ok' : 'err' }}">{!! strtr(e(__('eOpenAuthServer::global.access.status.' . $status)), [
            ':issuer' => '<code>' . e($issuer) . '</code>',
            ':address' => '<code>' . e($address) . '</code>',
            ':setting' => '<code>issuer</code>',
            ':file' => '<code>core/custom/config/cms/settings/eOpenAuthServer.php</code>',
        ]) !!}</p>
        @if ($checks !== [])
            <p>{{ __('eOpenAuthServer::global.access.status.checks') }}</p>
            <ul>
                @foreach ($checks as $check)
                    <li>
                        <code>{{ $check['url'] }}</code>
                        <span class="pill" role="status" data-check="{{ $check['url'] }}" data-field="{{ $check['field'] }}" data-value="{{ $check['value'] }}"
                              data-checking="{{ __('eOpenAuthServer::global.access.status.checking') }}"
                              data-reachable="{{ __('eOpenAuthServer::global.access.status.reachable') }}"
                              data-failed="{{ __('eOpenAuthServer::global.access.status.failed') }}">{{ __('eOpenAuthServer::global.access.status.script') }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
        <details id="rules">
            <summary>{{ __('eOpenAuthServer::global.access.status.rules') }}</summary>
            <p>{{ __('eOpenAuthServer::global.access.status.rules_intro') }}</p>
            <p>{{ __('eOpenAuthServer::global.access.status.rules_apache') }}</p>
<pre>RewriteRule ^\.well-known/oauth-authorization-server/?$ index.php [L,QSA]
RewriteRule ^\.well-known/oauth-protected-resource(?:/.*)?$ index.php [L,QSA]</pre>
            <p>{{ __('eOpenAuthServer::global.access.status.rules_nginx') }}</p>
<pre>location ^~ /.well-known/oauth- {
    rewrite ^ /index.php last;
}</pre>
        </details>
    </section>

    <section>
        <h2>{{ __('eOpenAuthServer::global.access.apps.title') }}</h2>
        <p class="muted">{{ __('eOpenAuthServer::global.access.apps.intro') }}</p>
        <p id="apps-warning">{{ __('eOpenAuthServer::global.access.apps.warning') }}</p>
        <form method="post" action="{{ $url }}" aria-describedby="apps-warning">
            {!! csrf_field() !!}
            <div class="scroll">
                <table>
                    <thead>
                    <tr>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.apps.enabled') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.apps.name') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.apps.callbacks') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.apps.registration') }}</th>
                        <td></td>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($apps as $key => $app)
                        <tr>
                            <td>
                                <input type="hidden" name="shown[{{ $key }}]" value="{{ $app['enabled'] ? '1' : '0' }}">
                                <input type="checkbox" id="app-{{ $key }}" name="enabled[{{ $key }}]" value="1" @checked($app['enabled'])>
                            </td>
                            <td>
                                <label for="app-{{ $key }}">{{ $app['name'] }}</label>
                                @if (!$app['built_in'])
                                    <span class="pill">{{ __('eOpenAuthServer::global.access.apps.custom') }}</span>
                                @endif
                            </td>
                            <td>
                                @foreach ($app['callbacks'] as $callback)
                                    <div><code>{{ $callback }}</code></div>
                                @endforeach
                                @if ($app['cimd_hosts'] !== [])
                                    <div class="muted">{{ __('eOpenAuthServer::global.access.apps.hosts', ['hosts' => implode(', ', $app['cimd_hosts'])]) }}</div>
                                @endif
                            </td>
                            <td>
                                @foreach ($app['registration'] as $way)
                                    <div>{{ __('eOpenAuthServer::global.access.registration.' . $way) }}</div>
                                @endforeach
                            </td>
                            <td>
                                @if (!$app['built_in'])
                                    <button type="submit" class="delete" form="remove-{{ $key }}" aria-label="{{ __('eOpenAuthServer::global.access.delete') }}: {{ $app['name'] }}">{{ __('eOpenAuthServer::global.access.delete') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <button type="submit">{{ __('eOpenAuthServer::global.access.apps.save') }}</button>
        </form>
        @foreach ($apps as $key => $app)
            @if (!$app['built_in'])
                <form method="post" action="{{ $url }}/apps/remove" id="remove-{{ $key }}" data-confirm="{{ __('eOpenAuthServer::global.access.custom.confirm', ['name' => $app['name']]) }}">
                    {!! csrf_field() !!}
                    <input type="hidden" name="app" value="{{ $key }}">
                </form>
            @endif
        @endforeach
    </section>

    <section>
        <h2>{{ __('eOpenAuthServer::global.access.custom.title') }}</h2>
        <form method="post" action="{{ $url }}/apps">
            {!! csrf_field() !!}
            @foreach (['name', 'callbacks', 'cimd_hosts'] as $field)
                <div class="field">
                    <label for="{{ $field }}">{{ __('eOpenAuthServer::global.access.custom.' . $field) }}</label>
                    @if ($field === 'name')
                        <input type="text" id="name" name="name" maxlength="100" required value="{{ $input['name'] }}" aria-describedby="name-hint" aria-invalid="{{ isset($invalid['name']) ? 'true' : 'false' }}">
                    @else
                        <textarea id="{{ $field }}" name="{{ $field }}" rows="3" spellcheck="false" aria-describedby="{{ $field }}-hint" aria-invalid="{{ isset($invalid[$field]) ? 'true' : 'false' }}" @required($field === 'callbacks')>{{ $input[$field] }}</textarea>
                    @endif
                    <div id="{{ $field }}-hint">
                        @if (isset($invalid[$field]))
                            <div class="error" role="alert">{{ __('eOpenAuthServer::global.access.errors.' . $field . '_' . $invalid[$field]) }}</div>
                        @endif
                        <div class="muted">{{ __('eOpenAuthServer::global.access.custom.' . $field . '_hint') }}</div>
                    </div>
                </div>
            @endforeach
            <button type="submit">{{ __('eOpenAuthServer::global.access.custom.add') }}</button>
        </form>
    </section>

    <section>
        <h2>{{ __('eOpenAuthServer::global.access.clients.title') }}</h2>
        <p class="muted">{{ __('eOpenAuthServer::global.access.clients.intro') }}</p>
        @if ($clients === [])
            <p>{{ __('eOpenAuthServer::global.access.clients.empty') }}</p>
        @else
            <div class="scroll">
                <table>
                    <thead>
                    <tr>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.clients.client') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.clients.application') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.clients.owner') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.clients.created') }}</th>
                        <th scope="col">{{ __('eOpenAuthServer::global.access.clients.used') }}</th>
                        <td></td>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($clients as $client)
                        <tr>
                            <td>
                                @if ($client['name'] !== '')
                                    <div>{{ $client['name'] }}</div>
                                @endif
                                <code>{{ $client['client_id'] }}</code>
                            </td>
                            <td>
                                {{ $client['app_name'] }}
                                @if (!$client['enabled'])
                                    <span class="pill">{{ __('eOpenAuthServer::global.access.clients.app_disabled') }}</span>
                                @endif
                            </td>
                            <td>{{ $client['owner'] }}</td>
                            <td>{{ date('Y-m-d', $client['created_at']) }}</td>
                            <td>{{ $client['last_used_at'] === null ? __('eOpenAuthServer::global.access.clients.never') : date('Y-m-d', $client['last_used_at']) }}</td>
                            <td>
                                <form method="post" action="{{ $url }}/clients/remove" data-confirm="{{ __('eOpenAuthServer::global.access.clients.confirm', ['client' => $client['name'] !== '' ? $client['name'] : $client['client_id'], 'owner' => $client['owner']]) }}">
                                    {!! csrf_field() !!}
                                    <input type="hidden" name="client_id" value="{{ $client['client_id'] }}">
                                    <button type="submit" class="delete" aria-label="{{ __('eOpenAuthServer::global.access.delete') }}: {{ $client['client_id'] }}">{{ __('eOpenAuthServer::global.access.delete') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</main>
<script>
    document.addEventListener('submit', event => {
        const question = event.target.dataset.confirm;
        if (question && !window.confirm(question)) {
            event.preventDefault();
        }
    });
    document.querySelectorAll('[data-check]').forEach(async badge => {
        badge.textContent = badge.dataset.checking;
        let works = false;
        try {
            const response = await fetch(badge.dataset.check, {credentials: 'omit', cache: 'no-store', redirect: 'error'});
            works = response.ok && (await response.json())[badge.dataset.field] === badge.dataset.value;
        } catch {
            // Without the rules the answer is usually an HTML page.
        }
        badge.textContent = works ? badge.dataset.reachable : badge.dataset.failed;
        badge.classList.add(works ? 'ok' : 'err');
        if (!works) {
            document.getElementById('rules').open = true;
        }
    });
    document.querySelectorAll('[data-copy]').forEach(element => element.addEventListener('click', async () => {
        const button = element.closest('li').querySelector('button.copy');
        try {
            await navigator.clipboard.writeText(element.dataset.copy);
        } catch {
            // No clipboard access (plain http): select the address for Ctrl+C.
            getSelection().selectAllChildren(element.closest('li').querySelector('.address'));
            return;
        }
        const label = button.dataset.label ??= button.textContent;
        button.textContent = button.dataset.copied;
        clearTimeout(button.reset);
        button.reset = setTimeout(() => button.textContent = label, 2000);
    }));
    document.querySelector('[aria-invalid=true]')?.focus();
</script>
</body>
</html>
