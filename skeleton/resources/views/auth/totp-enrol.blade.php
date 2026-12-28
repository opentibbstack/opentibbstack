{{--
    Enrolling a time-based second factor (Phase 2 deliverable 5, decision 0020,
    task T12).

    The secret is shown three ways: as a QR image, as text, and as the otpauth://
    URI (task T12a). The image arrived with its own approval, which is what
    decision 0020 section 2 asked for.

    The image is inline SVG drawn from data core hands over — a viewBox extent in
    module units and a path string of digits, spaces, minus signs and the letters
    M, h, v and z — and it is rendered with ordinary escaped output like every
    other value on this page (AGENTS.md rule 22). There is no raw Blade output
    here, no data URI, no script and no request to another address (rule 31).

    The image is the provisioning URI, so it is the secret: a photograph of it
    enrols an app. It carries the same no-store header and the same silence in
    logs as the key beside it. When core could not make one, $qr is null and this
    page is exactly what it was before this task.

    The label inside the URI is `identity:<id>` and never an email address
    (decision 0020 section 4): rule 11 bans personal data in URLs, and this is a
    URL even though it is only ever shown as text.

    The response carries `Cache-Control: no-store`, set by the controller. A
    shared browser, a proxy or a back-button restore must not be able to produce
    a credential that was shown once.

    It names no practice (decision 0015), no account and no address. Unstyled,
    matching `auth/sign-in.blade.php`: the OTS component set is Phase 5 and
    nothing is loaded from a third party (AGENTS.md rule 31).
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Set up your authenticator</title>
    <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{width:100%;max-width:34rem}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 1rem}
        h2{font-size:1rem;font-weight:600;margin:1.5rem 0 .25rem}
        p{margin:0 0 1rem;color:#52525b}
        code{display:block;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem;background:#fafafa;
            font:600 1rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;word-break:break-all}
        label{display:block;margin:1.5rem 0 .25rem;font-weight:600}
        input{width:100%;box-sizing:border-box;padding:.5rem;margin:0 0 1rem;border:1px solid #a1a1aa;
            border-radius:.25rem;font:1.25rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
            letter-spacing:.25em}
        button{padding:.5rem 1rem;border:0;border-radius:.25rem;background:#27272a;color:#fafafa;font:inherit;
            cursor:pointer}
        p.refusal{margin:0 0 1rem;padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.25rem;color:#27272a}
        /* 280px, never wider than the screen it is on: at 240px a module is about
           four pixels, and a test scanner missed half the codes at 100% zoom. The fills are
           written on the elements rather than inherited, so the code stays black
           on white whatever colour scheme the browser is in: a scanner needs
           dark modules on a light ground and an inverted QR code does not
           read. */
        svg.qr{display:block;box-sizing:border-box;width:280px;max-width:100%;height:auto;margin:0 0 1rem;
            border:1px solid #a1a1aa;border-radius:.25rem}
        form.sign-out{margin-top:2rem}
        form.sign-out button{background:transparent;color:#52525b;padding:0;text-decoration:underline}
        p.other{margin-top:1.5rem}
        a{color:#52525b}
    </style>
</head>
<body>
<main>
    <h1>Set up your authenticator</h1>

    @if ($refusal !== null)
        {{-- Escaped like any other output (AGENTS.md rule 22). --}}
        <p class="refusal" role="alert">{{ $refusal }}</p>
    @endif

    <p>
        @if (($qr ?? null) !== null)
            Scan this code with your authenticator app, then type the six-digit code it shows.
        @else
            Add this account to an authenticator app, then type the six-digit code it shows to finish.
        @endif
        This setup key is shown once and is not shown again after you finish.
    </p>

    @if (($qr ?? null) !== null)
        {{--
            Escaped output like everything else on this page (AGENTS.md rule 22):
            the size is an integer and the path holds only digits, spaces, minus
            signs and the letters M, h, v and z, so escaping changes neither of
            them and the template does not have to trust that.

            role="img" with a label, because the picture is the content: without
            it a screen reader meets an unnamed graphic, and with a description
            of the modules it would meet nonsense. Somebody who cannot use the
            image has the setup key below, which is the same credential.
        --}}
        <svg class="qr" xmlns="http://www.w3.org/2000/svg"
             viewBox="0 0 {{ $qr['size'] }} {{ $qr['size'] }}"
             role="img" aria-label="QR code for your authenticator app">
            <rect width="{{ $qr['size'] }}" height="{{ $qr['size'] }}" fill="#ffffff"></rect>
            <path d="{{ $qr['path'] }}" fill="#000000"></path>
        </svg>

        <h2>Cannot scan it?</h2>
    @endif

    <h2>Setup key</h2>
    <code>{{ $grouped }}</code>

    <h2>Or paste this link into your app</h2>
    <code>{{ $uri }}</code>

    <form method="post" action="{{ route('ots.sign-in.totp.enrol.attempt') }}">
        @csrf

        <label for="code">Six-digit code</label>
        {{--
            inputmode numeric and autocomplete one-time-code, so a phone shows a
            number pad and an operating system can offer the code it just saw.
            maxlength is 7 rather than 6 because an app shows "123 456" and a
            person pastes what they see; the space is stripped on the server and
            the length is checked there, not here.
        --}}
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
               autocapitalize="none" spellcheck="false" maxlength="7" required>

        <button type="submit">Finish setup</button>
    </form>

    @if ($passkey ?? false)
        {{--
            The other way to set up a second factor (task T13). Shown only where a
            passkey ceremony can actually run: passkeys on, and this the
            canonical central host, which is where the relying-party ID belongs.
        --}}
        <p class="other"><a href="{{ route('ots.sign-in.passkey.enrol', absolute: false) }}">
            Use a passkey instead
        </a></p>
    @endif

    <form class="sign-out" method="post" action="{{ route('ots.sign-out') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
