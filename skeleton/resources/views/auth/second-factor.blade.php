{{--
    "Password verified, second factor pending" (Phase 2 deliverable 3, task T9).

    The page a person reaches when their password was accepted. Nobody is signed
    in: MFA is mandatory for practice users and platform admins from the first
    sign-in (deliverable 5) and arrives with tasks T12 to T14, so task T9 never
    calls the guard and `$request->user()` stays null. Every access rule
    therefore still refuses, which is what makes this safe to render at all.

    It names no practice (decision 0015), no account and no address, and it does
    not say which second factor will be asked for — that is a decision tasks T12
    and T13 make.

    Unstyled, matching `errors/denied.blade.php`: the OTS component set is
    Phase 5 and nothing is loaded from a third party (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>One more step</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:34rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;cursor:pointer}
    </style>
</head>
<body>
<main>
    <h1>One more step</h1>
    <p>
        Your password was accepted. This account needs a second step to finish signing in,
        and that step is not available yet. Ask your administrator.
    </p>

    <form method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
