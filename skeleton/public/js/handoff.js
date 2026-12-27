/*
 * The browser half of the handoff's third leg (Phase 2 deliverable 3, decision
 * 0024 section 4, task T10 PR B).
 *
 * It submits one form: the one the central host served, carrying a handoff token
 * to the practice host. That is the whole file.
 *
 * A static file under public/, served by the web server and loaded with a
 * relative path. Not a Vite entry and not an npm package, for the reason
 * passkey.js gives: it needs no library, and a build step would mean a
 * contributor who has not run `npm install` gets a broken screen. Nothing is
 * loaded from another host (AGENTS.md rule 31). No inline script anywhere, so a
 * later `script-src 'self'` policy needs no exception for this page.
 *
 * ## Nothing here is load bearing
 *
 * The page carries an ordinary, always-visible **Continue** button that submits
 * the same form. If this file is blocked, missing, stale in a cache or broken by
 * a browser extension, the handoff still finishes — the person presses the
 * button. That is deliberate and is why the button is not inside a `<noscript>`
 * block: `<noscript>` answers only the case where scripting is switched off, and
 * every other way a script fails leaves the page with no way forward at all.
 *
 * ## What it must never do
 *
 * Read the token, log it, copy it anywhere, or put it in a URL. It never touches
 * the field: `form.submit()` sends what the server rendered. It renders no
 * sentence of its own and reports no failure — there is nothing a person can do
 * about one that pressing Continue does not already do.
 *
 * It submits **once**. The token is single use, so a second submit of the same
 * form is a request the server refuses; the guard below is what stops a stray
 * second call turning into one.
 */
(function () {
    'use strict';

    var form = document.getElementById('ots-handoff');

    if (!form) {
        return;
    }

    var submitted = false;

    /** Submit the form the server rendered, exactly once. */
    function go() {
        if (submitted) {
            return;
        }

        submitted = true;

        form.submit();
    }

    // `defer` means the document is already parsed, so the form above exists and
    // there is nothing to wait for. The readyState check is for a page this file
    // is ever loaded into some other way.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', go);
    } else {
        go();
    }
})();
