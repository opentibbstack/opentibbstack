{{--
    The recovery-code screen (Phase 2 deliverable 5, decision 0023, task T14).

    Served only to a session that holds a verified password and nothing further
    (`ots.central:pending`). It carries no credential of its own — a code is typed
    in, never shown here — so it sends no no-store header; the page that shows a
    set does.

    The refusal, when there is one, is one sentence for every cause: no codes at
    all, an unknown code, a code already used, a value that is not a code, an
    account with no confirmed second factor and a session opened before the
    account's credentials changed all render identically, in the same bytes apart
    from the CSRF token.

    The other two routes are offered only where they would work: a confirmed
    authenticator factor, and a passkey that can run on this host. A link to a
    screen that would bounce straight back is worse than no link.

    It names no practice (decision 0015), no account and no address. Unstyled,
    matching `auth/totp.blade.php` (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Use a recovery code</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:26rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        p{margin:0 0 1rem;color:#52525b}
        label{display:block;margin:0 0 .25rem;font-weight:600}
        input{width:100%;box-sizing:border-box;padding:.5rem;margin:0 0 1rem;border:1px solid #a1a1aa;
            border-radius:.25rem;font:1.125rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
            letter-spacing:.1em}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        p.refusal{margin:0 0 1rem;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem;color:#27272a}
        form.sign-out{margin-top:2rem}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
        p.other{margin-top:1.5rem}
        a{color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Use a recovery code</h1>

    @isset($refusal)
        {{-- Escaped like any other output (AGENTS.md rule 22). --}}
        <p class="refusal" role="alert">{{ $refusal }}</p>
    @endisset

    <p>
        Type one of the recovery codes you saved when you set this account up. Each code works once, and
        using one here does not use up the others.
    </p>

    <form method="post" action="{{ route('ots.sign-in.recovery.attempt') }}">
        @csrf

        <label for="code">Recovery code</label>
        {{--
            autocomplete="one-time-code", so a password manager can offer a saved
            code. Spaces and hyphens are stripped on the server and lower case is
            folded up, so a person can type what they see, however they saved it.
        --}}
        <input id="code" name="code" type="text" autocomplete="one-time-code" autocapitalize="characters"
               spellcheck="false" maxlength="40" autofocus required>

        <button type="submit">Continue</button>
    </form>

    @if ($totp ?? false)
        <p class="other"><a href="{{ route('ots.sign-in.totp', absolute: false) }}">
            Use your authenticator app instead
        </a></p>
    @endif

    @if ($passkey ?? false)
        <p class="other"><a href="{{ route('ots.sign-in.passkey', absolute: false) }}">
            Use your passkey instead
        </a></p>
    @endif

    {{--
        There is no "I have lost my codes" link. An operator runs
        ots:reset-identity-factors, and offering a self-service path here would be
        offering one that does not exist.
    --}}
    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
