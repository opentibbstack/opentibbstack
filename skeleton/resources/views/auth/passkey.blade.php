{{--
    Using a passkey as the second factor (Phase 2 deliverable 5, decision 0021,
    task T13).

    The request options arrive as a non-executable JSON data block, the same way
    the enrolment screen receives its creation options, and for the same reasons.
    This page carries no secret, so it sends no no-store header of its own: a
    challenge is single use and is already forgotten by the time a response is
    verified.

    The refusal, when there is one, is one sentence for every cause: a malformed
    body, a stale or missing challenge, a challenge issued for the other
    ceremony, an unknown credential, a bad signature, a credential belonging to
    somebody else and a regressed signature counter all render identically.

    It names no practice (decision 0015), no account and no address. Unstyled,
    matching `auth/totp.blade.php`.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Use your passkey</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:24rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        p{margin:0 0 1rem;color:#52525b}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        button[disabled]{opacity:.5;cursor:not-allowed}
        p.message{margin:0 0 1rem;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem;color:#27272a}
        form.other,form.sign-out{margin-top:1.5rem}
        form.other button,form.sign-out button{background:transparent;color:#52525b;padding:0;
            text-decoration:underline}
        a{color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Use your passkey</h1>

    <p class="message" role="alert" id="ots-passkey-message" hidden></p>

    <p>Continue with your device's fingerprint, face or screen lock, or your security key.</p>

    <script type="application/json" id="ots-passkey-options">
        {{--
            Raw output justified (AGENTS.md rule 22): this is JSON built entirely from
            server-generated values — a literal, a route and the ceremony options core
            assembled from the challenge, the configured relying party and credential ids —
            never text a person typed, and all four JSON_HEX flags are set so no byte can
            close this element or open an attribute.
        --}}
        {!! json_encode([
            'ceremony' => 'get',
            'url' => route('ots.sign-in.passkey.attempt', absolute: false),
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

    @if ($totp)
        {{--
            The other route, shown only when the account really holds a confirmed
            authenticator factor. A link to a screen that would bounce straight
            back is worse than no link.
        --}}
        <p class="other"><a href="{{ route('ots.sign-in.totp', absolute: false) }}">
            Use your authenticator app instead
        </a></p>
    @endif

    @if ($recovery ?? false)
        {{--
            Task T14. Shown only when the account really holds a confirmed factor
            and at least one unused code.
        --}}
        <p class="other"><a href="{{ route('ots.sign-in.recovery', absolute: false) }}">
            Use a recovery code instead
        </a></p>
    @endif

    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
<script src="/js/passkey.js" defer></script>
</body>
</html>
