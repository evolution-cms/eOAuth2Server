<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('eOpenAuthServer::global.consent.page_title') }} · Evolution CMS</title>
    <style>
        :root { color-scheme: light dark; font-family: system-ui, sans-serif; --surface: light-dark(#fff, #202529); --canvas: light-dark(#eef1f4, #141719); --border: light-dark(#d5dce2, #495058); }
        body { margin: 0; min-height: 100svh; display: grid; place-items: center; padding: 1.25rem; box-sizing: border-box; background: var(--canvas); }
        main { box-sizing: border-box; width: min(100%, 30rem); padding: clamp(1.25rem, 5vw, 2rem); background: var(--surface); border: 1px solid var(--border); border-radius: .65rem; overflow-wrap: anywhere; }
        h1 { margin: 0 0 .75rem; font-size: 1.5rem; } p { line-height: 1.5; }
        fieldset { margin: 1.25rem 0; padding: 0; border: 0; min-width: 0; } legend { padding: 0; margin-bottom: .25rem; font-weight: 600; }
        label { display: flex; gap: .75rem; align-items: flex-start; padding: .65rem 0; border-top: 1px solid var(--border); line-height: 1.4; cursor: pointer; }
        input[type=checkbox] { flex: none; width: 1.25rem; height: 1.25rem; margin: .05rem 0 0; accent-color: light-dark(#2456a5, #9cbfff); }
        label > span:first-of-type { flex: 1; min-width: 0; }
        .requested { flex: none; padding: .05rem .5rem; border: 1px solid var(--border); border-radius: 1rem; font-size: .8125rem; }
        .secondary { color: light-dark(#525c65, #b3bcc4); font-size: .9375rem; }
        .notice { padding: .65rem .85rem; border-inline-start: 4px solid light-dark(#a15c00, #f0b35a); background: var(--canvas); }
        .actions { display: flex; justify-content: flex-end; gap: .75rem; margin-top: 1.75rem; flex-wrap: wrap; }
        button { font: inherit; padding: .6rem 1rem; border: 1px solid var(--border); border-radius: .35rem; background: var(--surface); color: inherit; cursor: pointer; }
        .primary { color: #fff; background: #2456a5; border-color: #2456a5; }
        :focus-visible { outline: 2px solid light-dark(#2456a5, #9cbfff); outline-offset: 3px; }
    </style>
</head>
<body>
<main>
    @if (isset($error))
        <h1>{{ __('eOpenAuthServer::global.consent.error_title') }}</h1>
        <p>{{ $error }}</p>
    @elseif (isset($signIn))
        <h1>{{ __('eOpenAuthServer::global.consent.sign_in_title') }}</h1>
        <p>{!! strtr(e(__('eOpenAuthServer::global.consent.sign_in_intro')), [':app' => '<strong>' . e($client) . '</strong>']) !!}</p>
        <form method="post">
            <button type="submit" name="decision" value="sign_in" class="primary">{{ __('eOpenAuthServer::global.consent.sign_in') }}</button>
        </form>
        <p class="secondary">{!! strtr(e(__('eOpenAuthServer::global.consent.sign_in_note')), [':reload' => '<a href="">' . e(__('eOpenAuthServer::global.consent.sign_in_reload')) . '</a>']) !!}</p>
    @else
        <h1>{{ __('eOpenAuthServer::global.consent.title', ['app' => $client]) }}</h1>
        <p>{!! strtr(e(__('eOpenAuthServer::global.consent.intro')), [':resource' => '<strong>' . e($resourceName) . '</strong>']) !!}</p>
        <p>{!! strtr(e(__('eOpenAuthServer::global.consent.callback')), [':host' => '<strong>' . e($host) . '</strong>']) !!}</p>
        @if ($loopback)
            <p class="notice">{{ __('eOpenAuthServer::global.consent.loopback') }}</p>
        @endif
        @if ($selfName !== '')
            <p class="secondary">{!! strtr(e(__('eOpenAuthServer::global.consent.self_name')), [':name' => '<bdi>' . e($selfName) . '</bdi>']) !!}</p>
        @endif
        <form method="post">
            <input type="hidden" name="nonce" value="{{ $nonce }}">
            <fieldset @if ($empty) aria-describedby="empty" @endif>
                <legend>{{ __('eOpenAuthServer::global.consent.permissions') }}</legend>
                @if ($empty)
                    <p class="notice" id="empty" role="alert">{{ __('eOpenAuthServer::global.consent.empty') }}</p>
                @endif
                @foreach ($scopes as $scope => $label)
                    <label>
                        <input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, $checked, true))>
                        <span>{{ $label }}</span>
                        @if (in_array($scope, $requested, true))
                            <span class="requested">{{ __('eOpenAuthServer::global.consent.requested') }}</span>
                        @endif
                    </label>
                @endforeach
            </fieldset>
            <div class="actions">
                <button type="submit" name="decision" value="deny">{{ __('eOpenAuthServer::global.consent.deny') }}</button>
                <button type="submit" name="decision" value="allow" class="primary">{{ __('eOpenAuthServer::global.consent.allow') }}</button>
            </div>
        </form>
    @endif
</main>
</body>
</html>
