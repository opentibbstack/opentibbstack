{{--
    A sign-in attempt refused because a wait is in force (Phase 2 deliverable 14,
    decision 0027, task T18).

    Rendered by the `LoginThrottled` mapping in `bootstrap/app.php`. The request
    reached no password comparison, no code comparison, no signature check and no
    row lock, and it was not counted: a refused attempt during a wait changes
    nothing at all.

    The message is the exception's own: one sentence saying how long to wait, in
    whole minutes rounded up and in the singular at one, with no account state, no
    practice and no indication of whether an account exists. Every address gets
    this page — one that holds an account, one that holds none, and a value that
    is not an address — and gets the same sentence, because the seconds it is built
    from are the same. `Retry-After` carries the seconds, which is what a client
    reads.

    Inline styles and no layout, matching `errors/unavailable.blade.php`.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Too many attempts</title>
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
    <h1>Too many attempts</h1>
    <p>{{ $message }}</p>
</main>
</body>
</html>
