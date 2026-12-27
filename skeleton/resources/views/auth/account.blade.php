{{--
    Where a signed-in person lands, and chooses a practice (Phase 2 deliverables
    3 and 5, decisions 0022 and 0024, tasks T14 and T10).

    The first page in OTS served behind the bare `ots.central` declaration: an
    identity, and no current practice. Reaching it means a password was accepted,
    a second factor was passed, the identity row was re-read and still had a
    password, a confirmed factor and an account type that may sign in, and the
    sign-in was audited before the guard was called.

    Task T10 gave it the list below: one form per membership, each posting a
    membership id to the first leg of the handoff. A membership and never a
    tenant id or a subdomain, because the server reads that row and refuses
    unless its identity is the signed-in one — so there is nothing here to
    enumerate that is not already this person's own, and the practice is never
    named by the client at all (AGENTS.md rule 17).

    **Subdomains, never names** (decision 0015). The subdomain is what the person
    types to get there and what the address bar shows a second later; the
    practice name is personal data about the practice, and a specialist clinic's
    name beside somebody's account is close to a diagnosis.

    **No practice state.** A suspended practice and one that has left the
    platform are listed like any other, and choosing one answers the one refusal
    sentence that every other cause answers with. Marking a practice as
    unavailable here would be a per-practice state readable from a central page,
    and a different answer per cause is how a stranger learns which practices
    exist.

    It still names no address, no account type and no identity id. Unstyled,
    matching `errors/denied.blade.php` (AGENTS.md rule 31).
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
        main{width:100%;max-width:34rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        p.refusal{color:#27272a;font-weight:600}
        ul{margin:0 0 1.5rem;padding:0;list-style:none;border:1px solid #a1a1aa;border-radius:.25rem;
            background:#fafafa;text-align:left}
        li+li{border-top:1px solid #e4e4e7}
        li form{margin:0}
        li button{width:100%;text-align:left;padding:.625rem .75rem;border:0;background:transparent;
            color:#27272a;font:inherit;cursor:pointer}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
    </style>
</head>
<body>
<main>
    <h1>Signed in</h1>

    @if ($refusal !== null)
        {{--
            One sentence for every cause — a membership that is somebody else's,
            an account that may not sign in, a suspended practice, an exited one,
            a central host that cannot hand off, a handle that is not a handle, a
            stale credential version. It names no practice, no subdomain, no
            state and no account (decision 0024 section 8). Escaped like any other
            output (AGENTS.md rule 22).
        --}}
        <p class="refusal">{{ $refusal }}</p>
    @endif

    @if ($memberships === [])
        <p>
            You are signed in. Your account is not a member of any practice yet.
        </p>
    @else
        <p>
            You are signed in. Choose a practice to work in.
        </p>

        <ul>
            @foreach ($memberships as $membership)
                <li>
                    {{--
                        A POST, because the first leg writes: the chosen practice
                        is remembered in this session so that the leg that mints
                        the token does not take it from a query. A GET that did
                        that could be triggered from an <img> tag.
                    --}}
                    <form method="post" action="{{ route('ots.handoff.start') }}">
                        @csrf
                        <input type="hidden" name="{{ $field }}" value="{{ $membership['id'] }}">
                        <button type="submit">{{ $membership['subdomain'] }}</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
