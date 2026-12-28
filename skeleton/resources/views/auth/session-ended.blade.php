{{--
    Where a browser lands when its session has just been ended (Phase 2
    deliverable 13, decision 0026 section 4, task T17).

    One sentence, for every cause and both host classes. An idle timeout, an
    absolute timeout, a credential change and a session with no stamp at all read
    identically here: a person can act on none of the four differently, and a
    sentence that named the cause would say on a practice host which of them it
    was.

    It names no practice (decision 0015), no subdomain, no account and no
    address, and it carries no query string — the gate redirects here with
    nothing attached, because a cause in a URL is a cause in a browser history
    and in a referrer header.

    The link goes to /account rather than to /sign-in: a browser that still holds
    a session on this central host should land back where it was working, and one
    that does not is sent on to the sign-in screen by `ots.central` anyway. One
    link, correct either way. It is generated as a relative URL, so it stays on
    the central host the request arrived on — every central host serves these
    pages, and an absolute URL would move the browser to the canonical one, where
    its session cookie does not go.

    **The sentence is written out here rather than read from core.** The one that
    answers a JSON request is `OpenTibbStack\Core\Identity\SessionEnded::MESSAGE`,
    and the obvious thing would be to render that constant — but the application
    layer may not name a core internal (decision 0014 section 4, enforced by
    Deptrac), and the sentence is not on a published contract. So the two are kept
    in step by a test instead: `tests/Feature/Identity/SessionEndedPageTest.php`
    fails if this page stops containing that constant.

    Unstyled, matching `errors/denied.blade.php` and the other Phase 2 screens
    (AGENTS.md rule 31). The OTS component set arrives in Phase 5.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Session ended</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:26rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1.5rem;color:#52525b}
        a{display:inline-block;padding:.5rem 1rem;border-radius:.25rem;background:#27272a;color:#fafafa;
            font:inherit;text-decoration:none}
    </style>
</head>
<body>
<main>
    <h1>Session ended</h1>

    <p>Your session has ended. Please sign in again.</p>

    <a href="{{ route('ots.account', [], false) }}">Continue</a>
</main>
</body>
</html>
