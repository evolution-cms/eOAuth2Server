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
        h1 { margin: 0 0 .75rem; font-size: 1.5rem; } p, li { line-height: 1.5; } ul { padding-inline-start: 1.25rem; }
        form { display: flex; justify-content: flex-end; gap: .75rem; margin-top: 1.75rem; flex-wrap: wrap; }
        button, .button { font: inherit; padding: .6rem 1rem; border: 1px solid var(--border); border-radius: .35rem; background: var(--surface); color: inherit; text-decoration: none; cursor: pointer; }
        .primary { color: #fff; background: #2456a5; border-color: #2456a5; }
        :focus-visible { outline: 2px solid light-dark(#2456a5, #9cbfff); outline-offset: 3px; }
    </style>
</head>
<body>
<main>
    @if (isset($error))
        <h1>Authorization unavailable</h1>
        <p>{{ $error }}</p>
    @elseif (isset($manager))
        <h1>Sign in to Evolution CMS</h1>
        <p>Sign in to review the request from <strong>{{ $client }}</strong>.</p>
        <p><a class="button primary" href="{{ $manager }}" target="_blank" rel="noopener noreferrer">Open Evolution CMS manager</a></p>
        <p><a href="">Continue after signing in</a></p>
    @else
        <h1>Allow {{ $client }} to connect?</h1>
        <p>This app will use your Evolution CMS account to access <strong>{{ $resourceName }}</strong>.</p>
        <ul>
            @foreach ($scopes as $label)
                <li>{{ $label }}</li>
            @endforeach
        </ul>
        <p>After approval, you will return to <strong>{{ $host }}</strong>.</p>
        <form method="post">
            <input type="hidden" name="nonce" value="{{ $nonce }}">
            <button type="submit" name="decision" value="deny">Deny</button>
            <button type="submit" name="decision" value="allow" class="primary">Allow access</button>
        </form>
    @endif
</main>
</body>
</html>
