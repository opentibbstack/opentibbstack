{{--
    Where a signed-in person lands (Phase 2 deliverable 5, decision 0022, task
    T14).

    The first page in OTS served behind the bare `ots.central` declaration: an
    identity, and no current practice. Reaching it means a password was accepted,
    a second factor was passed, the identity row was re-read and still had a
    password, a confirmed factor and an account type that may sign in, and the
    sign-in was audited before the guard was called.

    Deliberately one sentence and a sign-out button. Choosing which practice to
    work in is the tenant picker (deliverable 4, task T11) and the handoff token
    to a practice subdomain is task T10, so there is nothing here to pick from
    yet.

    It names no practice (decision 0015), no address, no account type and no
    identity id: everything on this page is true of every account, so nothing on
    it is a fact about the person reading it. Unstyled, matching
    `errors/denied.blade.php` (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Signed in</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:34rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
    </style>
</head>
<body>
<main>
    <h1>Signed in</h1>
    <p>
        You are signed in. Choosing which practice to work in is not available yet.
    </p>

    <form method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
