{{--
    The passkey is set up on another address (Phase 2 deliverable 5, decision
    0021 section 3, task T13).

    A passkey's relying-party ID is the canonical central host, and a ceremony
    only works on the host that name belongs to. This page is what somebody sees
    when their account's only usable factor is a passkey and they typed their
    password on a different central host.

    **It does not redirect, deliberately.** The session cookie is host-only, so a
    redirect between central hosts arrives with no pending session and would send
    somebody who has just typed their password straight back to the form. A link
    they click knowingly is the honest answer.

    The authenticator-app route is offered only when the account really holds a
    confirmed one. A link to a screen that would bounce straight back is worse
    than no link.

    It names no practice (decision 0015), no account and no address.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Passkeys are set up on another address</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:34rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        code{font:600 1rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;word-break:break-all}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        form.sign-out{margin-top:2rem}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
        a{color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Passkeys are set up on another address</h1>
    <p>
        This account signs in with a passkey, and passkeys only work on
        <code>https://{{ $canonical }}</code>. Open that address and sign in there.
    </p>

    @if ($totp)
        <p><a href="{{ route('ots.sign-in.totp', absolute: false) }}">
            Use your authenticator app instead
        </a></p>
    @endif

    @if ($recovery ?? false)
        {{--
            Task T14. Offered here as well as on the working screens, and
            deliberately **after** the address above: somebody on the wrong host
            can fix that by opening the right one, and nobody should spend a
            single-use code because they typed the wrong address.
        --}}
        <p><a href="{{ route('ots.sign-in.recovery', absolute: false) }}">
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
