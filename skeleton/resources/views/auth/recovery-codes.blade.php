{{--
    The recovery codes, shown once (Phase 2 deliverable 5, decision 0023 section
    3, task T14).

    **This is the only response that ever carries them.** There is no route that
    shows them again, by design, and the controller sends
    `Cache-Control: no-store` on this response so that a shared browser, a proxy
    or a back-button restore cannot produce credentials that were shown once — the
    rule decision 0020 already set for the authenticator secret.

    Somebody who closes this page creates a new set, which replaces this one. That
    is why the sentence below says to save them *before* leaving, and why Continue
    is on this page rather than only on the page before it: finishing the sign-in
    from here means nobody has to go back for the button.

    Each code is 24 characters shown in six groups of four, which is how a person
    reads them off a screen without losing their place. The grouping is formatting
    only: spaces and hyphens are stripped on the way back in.

    It names no practice (decision 0015), no account and no address. Unstyled,
    matching `auth/totp-enrol.blade.php` (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Save your recovery codes</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:34rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        p{margin:0 0 1rem;color:#52525b}
        p.keep{color:#27272a;font-weight:600}
        ul{margin:0 0 1.5rem;padding:0;list-style:none;border:1px solid #a1a1aa;border-radius:.25rem;
            background:#fafafa}
        li{padding:.375rem .75rem;font:600 1rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
            letter-spacing:.05em}
        li+li{border-top:1px solid #e4e4e7}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        form.sign-out{margin-top:2rem}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
    </style>
</head>
<body>
<main>
    <h1>Save your recovery codes</h1>

    <p class="keep">
        Save these now, before you leave this page. They are shown once and cannot be shown again.
    </p>

    <p>
        Keep them somewhere you can reach without this device — printed, or in a password manager. Each
        code works once, and any one of them gets you in if you lose your authenticator app or your
        passkey.
    </p>

    <ul>
        @foreach ($codes as $code)
            {{-- Escaped like any other output (AGENTS.md rule 22). --}}
            <li>{{ $code }}</li>
        @endforeach
    </ul>

    {{--
        Continue from here, so that saving the codes and finishing the sign-in are
        one path rather than two pages. A POST, because it changes what this
        browser is: a GET that signed somebody in could be triggered from an <img>
        tag on any page on the internet.
    --}}
    <form method="post" action="{{ route('ots.sign-in.continue') }}">
        @csrf
        <button type="submit">I have saved them — continue</button>
    </form>

    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
