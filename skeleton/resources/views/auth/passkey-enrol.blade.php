{{--
    Registering a passkey (Phase 2 deliverable 5, decision 0021, task T13).

    The creation options arrive in a <script type="application/json"> block,
    which is data and not executable script, so a later script-src 'self' policy
    needs no exception for it. No separate options endpoint: the challenge is
    bound to this page view, and a stale tab cannot mint a fresh one.

    The browser half is /js/passkey.js, a static file served from this host. No
    inline script, no npm package and nothing from another host (AGENTS.md
    rule 31).

    It names no practice (decision 0015), no account and no address — the
    `otpauth`-style identity label a passkey needs is the identity's row id, and
    the server put it in the options, not this template.

    Unstyled, matching `auth/totp-enrol.blade.php`: the OTS component set is
    Phase 5.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Add a passkey</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:30rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        p{margin:0 0 1rem;color:#52525b}
        label{display:block;margin:1.5rem 0 .25rem;font-weight:600}
        input{width:100%;box-sizing:border-box;padding:.5rem;margin:0 0 1rem;border:1px solid #a1a1aa;
            border-radius:.25rem;font:inherit}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        button[disabled]{opacity:.5;cursor:not-allowed}
        p.message{margin:0 0 1rem;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem;color:#27272a}
        form.sign-out{margin-top:2rem}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
    </style>
</head>
<body>
<main>
    <h1>Add a passkey</h1>

    <p class="message" role="alert" id="ots-passkey-message" hidden></p>

    <p>
        Use your device's fingerprint, face or screen lock, or a security key. Give it a name you will
        recognise, then continue.
    </p>

    <label for="ots-passkey-label">Name for this device</label>
    <input id="ots-passkey-label" name="label" type="text" maxlength="64" autocapitalize="words"
           spellcheck="false" required>

    <script type="application/json" id="ots-passkey-options">
        {{--
            Raw output justified (AGENTS.md rule 22): this is JSON built entirely from
            server-generated values — a literal, a route and the ceremony options core
            assembled from the challenge, the configured relying party and credential ids —
            never text a person typed, and all four JSON_HEX flags are set so no byte can
            close this element or open an attribute.
        --}}
        {!! json_encode([
            'ceremony' => 'create',
            'url' => route('ots.sign-in.passkey.enrol.attempt', absolute: false),
            'options' => json_decode($options, true),
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>

    {{--
        Every sentence the browser half can render is a server constant carried on
        a data attribute, and the button's second label with them: the script holds
        no text of its own, so nothing it renders can be anything but one of these.
    --}}
    <button type="button" id="ots-passkey-button"
            data-refusal="{{ $refusal }}"
            data-browser-failure="{{ $browserFailure }}"
            data-retry="{{ $retry }}"
            data-unsupported="{{ $unsupported }}"
            data-wait="{{ $wait }}">
        Continue
    </button>

    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
<script src="/js/passkey.js" defer></script>
</body>
</html>
