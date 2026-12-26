{{--
    The second-factor code screen (Phase 2 deliverable 5, decision 0020, task
    T12).

    Served only to a session that holds a verified password and nothing further
    (`ots.central:pending`). It carries no secret, so it sends no no-store header
    of its own.

    The refusal, when there is one, is one sentence for every cause: no factor
    enrolled, a factor whose enrolment was never confirmed, a value that is not
    six digits, a wrong code and a correct code that has already been used all
    render identically, in the same bytes apart from the CSRF token.

    It names no practice (decision 0015), no account and no address. Unstyled,
    matching `auth/sign-in.blade.php` (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Enter your code</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:22rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        p{margin:0 0 1rem;color:#52525b}
        label{display:block;margin:0 0 .25rem;font-weight:600}
        input{width:100%;box-sizing:border-box;padding:.5rem;margin:0 0 1rem;border:1px solid #a1a1aa;
            border-radius:.25rem;font:1.25rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
            letter-spacing:.25em}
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
    <h1>Enter your code</h1>

    @isset($refusal)
        {{-- Escaped like any other output (AGENTS.md rule 22). --}}
        <p class="refusal" role="alert">{{ $refusal }}</p>
    @endisset

    <p>Open your authenticator app and type the six-digit code it shows for this account.</p>

    <form method="post" action="{{ route('ots.sign-in.totp.attempt') }}">
        @csrf

        <label for="code">Six-digit code</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
               autocapitalize="none" spellcheck="false" maxlength="7" autofocus required>

        <button type="submit">Continue</button>
    </form>

    @if ($passkey ?? false)
        {{--
            The other route, shown only when the account really holds a passkey
            and a ceremony can run here (task T13).
        --}}
        <p class="other"><a href="{{ route('ots.sign-in.passkey', absolute: false) }}">
            Use your passkey instead
        </a></p>
    @endif

    @if ($recovery ?? false)
        {{--
            Task T14. Shown only when the account really holds a confirmed factor
            and at least one unused code: a link to a screen that refuses
            everything is worse than no link.
        --}}
        <p class="other"><a href="{{ route('ots.sign-in.recovery', absolute: false) }}">
            Use a recovery code instead
        </a></p>
    @endif

    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
