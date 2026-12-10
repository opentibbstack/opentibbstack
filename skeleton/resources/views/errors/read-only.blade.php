{{--
    The page a refused write gets while a practice is read-only (decision 0008,
    Phase 1 task T10).

    Rendered by the `TenantWriteRefused` mapping in `bootstrap/app.php`. The
    message is the exception's own: it names the state and the tenant id, and
    never the practice name (decision 0015) or the statement (AGENTS.md rule 11).
    It is escaped like any other output (rule 22).

    Inline styles and no layout, matching `welcome.blade.php`: the OTS component
    set arrives with the admin screens in Phase 5, and no asset is loaded from a
    third party (rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Read-only</title>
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
    <h1>This practice is read-only</h1>
    <p>Your records can be read but not changed. Nothing was saved.</p>
    <p>{{ $message }}</p>
</main>
</body>
</html>
