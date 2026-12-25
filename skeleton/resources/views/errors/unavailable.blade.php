{{--
    A sign-in that could not be recorded (Phase 2 deliverable 3, task T9).

    Rendered by the `SignInUnavailable` mapping in `bootstrap/app.php`. The
    password was right and the platform could not write the audit entry that
    `AGENTS.md` rule 18 requires for a login, so nothing happened: no session was
    started and nothing about the account changed.

    It is deliberately not the sign-in refusal sentence, which says the details
    were wrong — that would be a lie, and it would send somebody to retype a
    password that was correct.

    The message is the exception's own: one sentence that names no address, no
    identity, no database and no driver. The operator's copy is the reported
    exception, which carries a SQLSTATE and an error number and nothing from the
    statement (AGENTS.md rules 11 and 12).

    Inline styles and no layout, matching `errors/denied.blade.php`.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Unavailable</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:34rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 .5rem;color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Unavailable</h1>
    <p>{{ $message }}</p>
</main>
</body>
</html>
