<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Authorize an app · Evolution CMS</title>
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
        <h1>Authorization unavailable</h1>
        <p>{{ $error }}</p>
    @elseif (isset($signIn))
        <h1>Sign in to Evolution CMS</h1>
        <p>Sign in to review the request from <strong>{{ $client }}</strong>.</p>
        <form method="post">
            <button type="submit" name="decision" value="sign_in" class="primary">Sign in</button>
        </form>
        <p class="secondary">You will return to this request after signing in. If the manager opens instead, go back to this page and <a href="">reload it</a>.</p>
    @else
        <h1>Allow {{ $client }} to connect?</h1>
        <p>This app will use your Evolution CMS account to access <strong>{{ $resourceName }}</strong>.</p>
        <p>The response goes to <strong>{{ $host }}</strong>.</p>
        @if ($loopback)
            <p class="notice">This address is your own computer: a program running on it will receive the access. Continue only if you started this from that program.</p>
        @endif
        @if ($selfName !== '')
            <p class="secondary">The app calls itself “<bdi>{{ $selfName }}</bdi>”. This name is not verified.</p>
        @endif
        <form method="post">
            <input type="hidden" name="nonce" value="{{ $nonce }}">
            <fieldset @if ($empty) aria-describedby="empty" @endif>
                <legend>Permissions</legend>
                @if ($empty)
                    <p class="notice" id="empty" role="alert">Choose at least one permission, or deny the request.</p>
                @endif
                @foreach ($scopes as $scope => $label)
                    <label>
                        <input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, $checked, true))>
                        <span>{{ $label }}</span>
                        @if (in_array($scope, $requested, true))
                            <span class="requested">requested</span>
                        @endif
                    </label>
                @endforeach
            </fieldset>
            <div class="actions">
                <button type="submit" name="decision" value="deny">Deny</button>
                <button type="submit" name="decision" value="allow" class="primary">Allow access</button>
            </div>
        </form>
    @endif
</main>
</body>
</html>
