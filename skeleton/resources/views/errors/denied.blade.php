{{--
    The page a signed-in person gets on a route whose permission they do not
    hold (Phase 2 deliverable 10, task T7).

    Rendered by the `AccessDenied` mapping in `bootstrap/app.php`. The message is
    the exception's own: one sentence that names no permission, no role
    (`Role`: a role name never reaches a message, a log line, an audit entry or a
    context bag), no identity and no tenant. It is escaped like any other output
    (AGENTS.md rule 22).

    This is the one access refusal that is not the neutral not-found page, and
    the reason is who is reading it: somebody who is signed in and belongs to
    this practice. Every other refusal — no identity, no current tenant, a route
    with no declaration — is answered by `NeutralNotFound`, which says nothing at
    all.

    Inline styles and no layout, matching `read-only.blade.php` and
    `welcome.blade.php`: the OTS component set arrives with the admin screens in
    Phase 5, and no asset is loaded from a third party (rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>No access</title>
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
    <h1>No access</h1>
    <p>{{ $message }}</p>
    <p>Ask an administrator at this practice if you need it.</p>
</main>
</body>
</html>
