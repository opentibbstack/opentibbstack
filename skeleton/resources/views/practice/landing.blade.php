{{--
    Where somebody who has entered a practice lands (Phase 2 deliverable 3,
    decision 0024 section 5, task T10 PR B).

    The first page in OTS served on a practice host. Reaching it means the host
    resolved to a practice, the practice serves requests, a handoff token was
    spent against the browser handle this host's session held, the exchange was
    audited, and the guard was called — and then, on this request, that the
    signed-in identity still holds a **membership** of this practice, which the
    `ots.practice` declaration re-asks on every page view.

    Deliberately one sentence and a sign-out button, like the account page it
    came from. It names **no practice** (decision 0015) and no subdomain, no
    address, no account type and no role: everything on it is true of everybody
    who can reach it, so nothing on it is a fact about the person reading it.
    What a practice's screens actually are is Phase 5, with the OTS component
    set.

    Signing out here ends **this host's** session and nothing else. Cookies are
    host-only and practice sessions sit in per-tenant Redis key spaces, so
    somebody who has entered three practices holds four sessions; ending the
    others needs a session index and is task T17's. The sentence below does not
    promise more than that.

    The sign-out POST carries an ordinary CSRF token — it is not the exempt path,
    because this page is served by the same host it posts to. Unstyled, matching
    `auth/account.blade.php` (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Inside this practice</title>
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
    <h1>Inside this practice</h1>

    <p>
        You are signed in to this practice. There is nothing here to do yet.
    </p>

    {{--
        A POST, never a GET: a GET sign-out can be triggered from an <img> tag on
        any page on the internet. It ends this practice session and sends you back
        to the central host you came from.

        The action is written relative, unlike every other form in the
        application: an absolute one would spell this practice's subdomain into
        the page, and this page names no practice. It posts to the host the
        browser is already on either way.
    --}}
    <form method="post" action="{{ route('ots.practice.sign-out', absolute: false) }}">
        @csrf
        <button type="submit">Leave this practice</button>
    </form>
</main>
</body>
</html>
