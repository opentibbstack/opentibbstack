{{--
    Leg 3 of the handoff: the page that posts the token to the practice (Phase 2
    deliverable 3, decision 0024 section 4, task T10 PR B).

    **This is the only response that ever carries a handoff token.** The
    controller sends `Cache-Control: no-store` on it, as every response carrying
    a credential does (decision 0023 section 3), and
    `Referrer-Policy: no-referrer` as every leg of the handoff does. The token is
    in the form body below and in no URL, no log line and no second render.

    ## Why a form and not a redirect

    A query string puts a credential in the practice host's access log, in the
    `Referer` of every sub-resource on the page that answers it, and in browser
    history. A fragment never reaches the server and still survives in history.
    So the token travels in a POST body, across hosts, carrying the practice
    host's own session cookie — which is where the browser handle the token is
    bound to lives.

    ## No inline script, and Continue is always there

    The submit is in `public/js/handoff.js`, a static file under `public/` loaded
    with a relative path: not a Vite entry and not an npm package, so a
    contributor who has not run `npm install` gets a working screen (AGENTS.md
    rule 31 — nothing is loaded from another host). No inline script anywhere, so
    a later `script-src 'self'` policy needs no exception for this page.

    The **Continue** button is an ordinary, always-visible submit button rather
    than one inside `<noscript>`: if the script is blocked, missing, or fails for
    any reason a `<noscript>` block cannot see, the person can still finish the
    handoff themselves. The script submits the same form.

    It names no practice (decision 0015) and no subdomain in its text — the form's
    action is the practice origin, which is the address the browser is about to go
    to in any case — and no address, no account and no state.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Opening the practice</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:30rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
    </style>
</head>
<body>
<main>
    <h1>Opening the practice</h1>

    <p>
        You are being taken to the practice. If this page does not continue on its own, choose
        Continue.
    </p>

    {{--
        The action is the practice origin the server answered with, plus this
        application's own exchange path. Escaped like any other output (AGENTS.md
        rule 22).

        No @csrf. This is the one path in OTS exempt from the CSRF check, and it
        has to be: this page is served by the central host, which cannot read the
        practice host's token and must never be able to. What replaces it is the
        browser handle in the practice host's own session (decision 0024 section
        6).
    --}}
    <form id="ots-handoff" method="post" action="{{ $action }}">
        <input type="hidden" name="{{ $field }}" value="{{ $token }}">
        <button type="submit">Continue</button>
    </form>
</main>
<script src="/js/handoff.js" defer></script>
</body>
</html>
