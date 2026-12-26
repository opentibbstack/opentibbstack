{{--
    The account's only second factor cannot be used here (Phase 2 deliverable 5,
    decision 0021, task T13).

    One state reaches this page: the account's only factor is a passkey, this
    installation has switched passkeys off (`ots.passkeys`), **and** the account
    holds no unused recovery code. There is nothing the person can do about it —
    enrolling an authenticator app would need a passed second factor (decision 0021
    section 6) and their only factor is the one that is switched off — so the page
    says so plainly and offers sign-out. An operator runs
    `ots:reset-identity-factors`.

    With an unused recovery code the same account lands on
    `auth/recovery.blade.php` instead (task T14, decision 0023), which is the one
    cell of the landing table that task changed. This page is what is left when
    there is no code either.

    It is told apart from `auth/passkey-wrong-host.blade.php` deliberately: that
    one is something a person can act on, by opening the canonical host. This one
    is not, and offering a host that cannot help them would be worse than saying
    nothing.

    Rendered in place rather than redirected to: there is nothing on it to reload
    and nothing to link to, so it gets no URL of its own.

    It names no practice (decision 0015), no account and no address, and it does
    not say which factor the account holds beyond what the person already knows.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Your second step is not available</title>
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
    <h1>Your second step is not available</h1>
    <p>
        This account signs in with a passkey, and passkeys are switched off here. Ask your
        administrator.
    </p>

    <form method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
