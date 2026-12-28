{{--
    Confirming it is you, before a sensitive action (Phase 2 deliverable 13,
    decision 0026 section 13, task T17 PR B).

    Served to a signed-in person on a central host (`ots.central`). It offers
    whichever controls the account can actually use, and both facts are server
    answers from core: nothing here is access control (AGENTS.md rule 16), and the
    server applies the same rules whatever this page shows.

    The refusal, when there is one, is one sentence for every cause: no confirmed
    authenticator factor, a value that is not six digits, a wrong code, a code
    already spent and a session opened before the account's credentials changed
    all render identically, in the same bytes apart from the CSRF token.

    **The lead sentence is written out here rather than read from core.** The one
    that answers a JSON request is
    `OpenTibbStack\Core\Identity\RequireRecentFactor::MESSAGE`, and the obvious
    thing would be to render that constant — but the application layer may not name
    a core internal (decision 0014 section 4, enforced by Deptrac), and the
    sentence is not on a published contract. So the two are kept in step by a test
    instead, exactly as `auth/session-ended.blade.php` and `SessionEnded::MESSAGE`
    are: `tests/Feature/Identity/ReAuthenticatePageTest.php` fails if this page
    stops containing the constant.

    It names no practice (decision 0015), no account and no address. The response
    carries `Cache-Control: no-store, private`, set by the controller, because
    which kinds of credential an account holds is a fact about somebody's
    credentials.

    Unstyled, matching `auth/totp.blade.php` and `auth/passkey.blade.php`
    (AGENTS.md rule 31). The OTS component set arrives in Phase 5.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Confirm it is you</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:24rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        h2{font-size:1rem;font-weight:600;margin:1.5rem 0 .5rem}
        p{margin:0 0 1rem;color:#52525b}
        label{display:block;margin:0 0 .25rem;font-weight:600}
        input{width:100%;box-sizing:border-box;padding:.5rem;margin:0 0 1rem;border:1px solid #a1a1aa;
            border-radius:.25rem;font:1.25rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
            letter-spacing:.25em}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        button[disabled]{opacity:.5;cursor:not-allowed}
        p.refusal,p.message{margin:0 0 1rem;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem;
            color:#27272a}
        form.sign-out{margin-top:2rem}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
        p.other{margin-top:1.5rem}
        a{color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Confirm it is you</h1>

    @isset($refusal)
        {{-- Escaped like any other output (AGENTS.md rule 22). --}}
        <p class="refusal" role="alert">{{ $refusal }}</p>
    @endisset

    <p>Please confirm it is you before you continue.</p>

    @if ($options !== null)
        {{--
            The passkey control, first when it is available: fewer steps and
            phishing-resistant, with the code form below it so a lost phone is not
            a dead end. The same shape as `auth/passkey.blade.php`, driven by the
            same `public/js/passkey.js`, which needs no change — it reads the
            ceremony, the URL and the options out of this block and nothing else.
        --}}
        <h2>Use your passkey</h2>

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
                'url' => route('ots.re-authenticate.passkey.attempt', absolute: false),
                'options' => json_decode($options, true),
            ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
        </script>

        {{--
            Every sentence the browser half can render is a server constant carried
            on a data attribute, and the button's second label with them: the script
            holds no text of its own, so nothing it renders can be anything but one
            of these.
        --}}
        <button type="button" id="ots-passkey-button"
                data-refusal="{{ $passkeyRefusal }}"
                data-browser-failure="{{ $browserFailure }}"
                data-retry="{{ $retry }}"
                data-unsupported="{{ $unsupported }}"
                data-wait="{{ $wait }}">
            Confirm
        </button>
    @endif

    @if ($totp)
        <h2>Use your authenticator app</h2>

        {{--
            Said before anybody types, and not only in a refusal: a code is single
            use and the column is the same one the sign-in spends, so somebody who
            has just signed in has to wait for the next one. Telling them
            afterwards would be telling them after they had already been refused.
        --}}
        <p>Open your authenticator app and type the six-digit code it shows. Each code can be used once, so if
            you have just used one, wait for the next.</p>

        <form method="post" action="{{ route('ots.re-authenticate.attempt') }}">
            @csrf

            <label for="code">Six-digit code</label>
            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
                   autocapitalize="none" spellcheck="false" maxlength="7"
                   @if ($options === null) autofocus @endif required>

            <button type="submit">Confirm</button>
        </form>
    @endif

    @if (! $totp && $options === null)
        @if ($canonical !== null)
            {{--
                A passkey and nothing else, on a central host a ceremony cannot run
                on. Something the person can act on, which is why decision 0021
                keeps it apart from the answer below.
            --}}
            <p>Confirming needs your passkey, which only works at {{ $canonical }}. Open that address and sign
                in there to continue.</p>
        @else
            {{--
                Nothing this account can present here, and no address that would
                change it: the installation has switched passkeys off. Only an
                operator can help, through `ots:reset-identity-factors`, and the
                sentence says so without naming a feature switch.
            --}}
            <p>Confirming needs an authenticator app or a passkey, and this account has neither available here.
                Ask an operator for help.</p>
        @endif
    @endif

    <p class="other"><a href="{{ route('ots.account', [], false) }}">Cancel</a></p>

    {{--
        The safety action, which is deliberately never behind a recent factor
        (decision 0026 section 11): somebody who believes a stranger holds their
        account must be able to press it at once, and offering it here is what
        makes it reachable to somebody who cannot confirm.
    --}}
    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
@if ($options !== null)
    <script src="/js/passkey.js" defer></script>
@endif
</body>
</html>
