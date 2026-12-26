{{--
    "Password verified and second factor verified" (Phase 2 deliverable 5, task
    T12).

    The page a person reaches when their code was accepted. Nobody is signed in
    yet: a passed factor marks the session and nothing more, and the Continue
    button below is what asks the one class allowed to call the guard to finish
    (decision 0022 section 1, task T14).

    The step exists so that this page is reachable at all. Enrolling a further
    factor is permitted only from a pending session that has already passed one
    (decision 0021 section 6), and the enrolment screens declare
    `ots.central:pending`, so signing somebody in the instant a factor passed
    would have made "Add a passkey" unreachable for the one session that is
    allowed to use it.

    Choosing which practice to work in is the tenant picker (deliverable 4, task
    T11) and the handoff token to a practice subdomain is task T10.

    It replaces `auth/second-factor.blade.php`, which task T9 shipped to say that
    the second step was not available yet. It is, so that page is gone.

    It names no practice (decision 0015), no account and no address. Unstyled,
    matching `errors/denied.blade.php` (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Second step complete</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:34rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        a{color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Second step complete</h1>
    <p>
        Your second step was accepted. Choose Continue when you are ready, or add another way to sign
        in first.
    </p>

    {{--
        The last step, and a POST: it changes what this browser is, and a GET
        that signed somebody in could be triggered from an <img> tag on any page
        on the internet. It is served to any pending session, including one that
        has not passed a factor — the server refuses that one and sends it back
        to the sign-in screen, which is the same answer a stranger gets.
    --}}
    <form method="post" action="{{ route('ots.sign-in.continue') }}">
        @csrf
        <button type="submit">Continue</button>
    </form>

    @if ($passkey ?? false)
        {{--
            Adding a further factor is permitted now, and only now: this session
            has passed one (decision 0021 section 6). The link appears only where
            a ceremony can actually run — passkeys on, and this the canonical
            central host.
        --}}
        <p><a href="{{ route('ots.sign-in.passkey.enrol', absolute: false) }}">Add a passkey</a></p>
    @endif

    <form method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
