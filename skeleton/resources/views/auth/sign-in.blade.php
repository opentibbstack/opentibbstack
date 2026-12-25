{{--
    The central sign-in screen (Phase 2 deliverable 3, task T9).

    Unstyled and functional on purpose: the OTS component set arrives with the
    admin screens in Phase 5, so this matches `errors/denied.blade.php` and
    `welcome.blade.php` — inline styles, no layout, no asset from a third party
    (AGENTS.md rule 31).

    It names no practice (decision 0015) and no account. The refusal, when there
    is one, is one sentence for every cause: an address no account holds, a wrong
    password, an account with no password yet, a stored value that is not a hash
    and an account type that may not sign in all render identically, in the same
    bytes apart from the CSRF token. A different sentence per cause is how a
    stranger learns which addresses hold accounts.

    There is no "forgot your password" link: OTS has no self-service reset, and
    an operator sets a first password with `ots:set-identity-password`.
    There is no "create an account" link either: an identity is created by the
    platform, never by a visitor.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sign in</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:22rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        label{display:block;margin:0 0 .25rem;font-weight:600}
        input{width:100%;box-sizing:border-box;padding:.5rem;margin:0 0 1rem;border:1px solid #a1a1aa;border-radius:.25rem}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;cursor:pointer}
        p.refusal{margin:0 0 1rem;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem}
    </style>
</head>
<body>
<main>
    <h1>Sign in</h1>

    @isset($refusal)
        {{-- Escaped like any other output (AGENTS.md rule 22). --}}
        <p class="refusal" role="alert">{{ $refusal }}</p>
    @endisset

    <form method="post" action="{{ route('ots.sign-in.attempt') }}">
        @csrf

        <label for="email">Email address</label>
        {{--
            The typed address is never rendered back into the field after a
            refusal. Echoing it costs nothing to a person who typed it and gives
            a reflected value to anybody who did not.
        --}}
        <input id="email" name="email" type="email" autocomplete="username" autocapitalize="none" spellcheck="false" required>

        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>

        <button type="submit">Sign in</button>
    </form>
</main>
</body>
</html>
