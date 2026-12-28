{{--
    Where a signed-in person lands, and chooses a practice (Phase 2 deliverables
    3, 4 and 5, decisions 0022 and 0024, tasks T14, T10 and T11).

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

    **Names, with the subdomain beside them.** Task T11, decided by Max on
    2026-12-27 and to be recorded as decision 0025: every signed-in person,
    patients included, sees the names of their own practices, with the subdomain
    as smaller secondary text. Both are inside the button, so a screen reader
    reads both. This supersedes the "named by subdomain and never by
    `tenants.name`" half of one bullet in decision 0024 section 8 and nothing
    else in it.

    It does not change decision 0015: `tenants.name` stays classified
    `encrypted`, with no index and no `ORDER BY`, and stays out of logs,
    exception messages, URLs, cache keys, queue payloads and audit entries.
    0015's reason for that classification is that a solo practice is very often
    named after its practitioner, so the schema cannot tell an organisation's
    name from a person's. The one reader of this list is the account that holds
    the memberships, which is not a disclosure to anybody.

    Escaped like every other value here (AGENTS.md rule 22), and a long name
    wraps rather than widening the list: `overflow-wrap:anywhere` on the name,
    which breaks a single unbroken run of characters that no space would break.

    **No practice state.** A suspended practice and one that has left the
    platform are listed like any other, and choosing one answers the one refusal
    sentence that every other cause answers with. Marking a practice as
    unavailable here would be a per-practice state readable from a central page,
    and a different answer per cause is how a stranger learns which practices
    exist.

    **One membership still renders the list.** Entering it automatically would
    make this page a redirect, and "Leave this practice" comes back here — so
    signing out of the only practice somebody belongs to would send them straight
    back into it.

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
        li button .practice-name{display:block;overflow-wrap:anywhere}
        li button .practice-subdomain{display:block;font-size:.8125rem;color:#52525b;overflow-wrap:anywhere}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
        p.sign-out-note{margin:.5rem 0 0;font-size:.8125rem;color:#52525b}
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
            stale credential version. The sentence names no practice, no
            subdomain, no state and no account (decision 0024 section 8) — the
            list under it is the list the person was already looking at, and
            nothing says which entry was refused or why. Escaped like any other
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
                        {{--
                            Both lines inside the button, so the accessible name
                            of the control is the practice name and the
                            subdomain, and a screen reader reads both rather
                            than one of them and a stray label.
                        --}}
                        <button type="submit">
                            <span class="practice-name">{{ $membership['name'] }}</span>
                            <span class="practice-subdomain">{{ $membership['subdomain'] }}</span>
                        </button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    {{--
        One sign-out control, and it ends every session the account holds (Phase
        2 deliverable 13, decision 0026 section 11, task T17). There is no
        separate "sign out everywhere" button: two controls, one of which leaves
        three practices open, is a choice nobody wants to have to get right while
        handing a shared machine over.

        The sentence under the button is the whole of the warning. It names no
        practice and no device count — it is a statement about what the button
        does, not a report on where somebody is signed in.
    --}}
    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
        <p class="sign-out-note">This signs you out of every practice, on every device.</p>
    </form>
</main>
</body>
</html>
