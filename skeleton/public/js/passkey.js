/*
 * The browser half of a passkey ceremony (Phase 2 deliverable 5, decision 0021,
 * task T13).
 *
 * A static file under public/, served by the web server and loaded with a
 * relative path. Not a Vite entry and not an npm package: it needs no library,
 * and a build step would mean a contributor who has not run `npm install` gets a
 * broken screen where the authenticator screens work. Nothing is loaded from
 * another host (AGENTS.md rule 31).
 *
 * No inline script anywhere. The ceremony options arrive in a
 * <script type="application/json"> block, which is data rather than executable
 * script, so a later script-src 'self' policy needs no exception for any of this.
 *
 * What it must never do: show the server's reason for a refusal. The server
 * answers one sentence for every cause, and this file renders that sentence and
 * nothing else — not a status code, not a response body, not a JavaScript error.
 */
(function () {
    'use strict';

    /** base64url to ArrayBuffer. */
    function decode(value) {
        var padded = value.replace(/-/g, '+').replace(/_/g, '/');
        while (padded.length % 4 !== 0) {
            padded += '=';
        }
        var binary = window.atob(padded);
        var bytes = new Uint8Array(binary.length);
        for (var i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    }

    /** ArrayBuffer to base64url, with no padding, which is what the server reads. */
    function encode(buffer) {
        var bytes = new Uint8Array(buffer);
        var binary = '';
        for (var i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return window
            .btoa(binary)
            .replace(/\+/g, '-')
            .replace(/\//g, '_')
            .replace(/=+$/, '');
    }

    function descriptors(list) {
        return (list || []).map(function (descriptor) {
            var mapped = { type: descriptor.type, id: decode(descriptor.id) };
            if (descriptor.transports) {
                mapped.transports = descriptor.transports;
            }
            return mapped;
        });
    }

    function say(message) {
        var box = document.getElementById('ots-passkey-message');
        if (box) {
            // textContent, never innerHTML: the only strings that reach here are
            // the page's own, and keeping it to text means that stays true if a
            // later change passes something else.
            box.textContent = message;
            box.hidden = false;
        }
    }

    function busy(on) {
        var button = document.getElementById('ots-passkey-button');
        if (button) {
            button.disabled = on;
        }
    }

    /**
     * Post a ceremony result and follow the server's answer.
     *
     * The server answers JSON on both paths, but it does not always get to: an
     * audit failure renders the HTML "temporarily unavailable" page with a 503,
     * and a session that expired mid-ceremony gets a redirect to the sign-in
     * form. So the body is parsed defensively and a non-JSON answer is reported
     * as the page's own one sentence — never as the response body, which on the
     * 503 path is a whole HTML document.
     */
    function send(url, payload, refusal) {
        return window
            .fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(payload)
            })
            .then(function (response) {
                return response
                    .json()
                    .catch(function () {
                        return null;
                    })
                    .then(function (body) {
                        if (response.ok && body && body.ok && body.redirect) {
                            window.location.assign(body.redirect);
                            return;
                        }
                        say(refusal);
                    });
            })
            .catch(function () {
                say(refusal);
            });
    }

    function start() {
        var block = document.getElementById('ots-passkey-options');
        var button = document.getElementById('ots-passkey-button');
        if (!block || !button) {
            return;
        }

        var config = JSON.parse(block.textContent);
        var refusal = button.getAttribute('data-refusal');
        var unsupported = button.getAttribute('data-unsupported');

        // A secure context is required: https, or localhost. A named host over
        // plain http is not one, which is why the development profile needs local
        // TLS. The message is rendered rather than the button hidden, so somebody
        // on the wrong URL is told why.
        if (!window.isSecureContext || !window.PublicKeyCredential || !navigator.credentials) {
            button.disabled = true;
            say(unsupported);
            return;
        }

        button.addEventListener('click', function () {
            busy(true);

            var options = config.options;
            options.challenge = decode(options.challenge);

            if (config.ceremony === 'create') {
                options.user.id = decode(options.user.id);
                options.excludeCredentials = descriptors(options.excludeCredentials);

                navigator.credentials
                    .create({ publicKey: options })
                    .then(function (credential) {
                        var label = document.getElementById('ots-passkey-label');
                        return send(
                            config.url,
                            {
                                label: label ? label.value : '',
                                response: JSON.stringify({
                                    id: credential.id,
                                    rawId: encode(credential.rawId),
                                    type: credential.type,
                                    response: {
                                        clientDataJSON: encode(credential.response.clientDataJSON),
                                        attestationObject: encode(credential.response.attestationObject),
                                        transports: credential.response.getTransports
                                            ? credential.response.getTransports()
                                            : []
                                    }
                                })
                            },
                            refusal
                        );
                    })
                    .catch(function () {
                        say(refusal);
                    })
                    .then(function () {
                        busy(false);
                    });

                return;
            }

            options.allowCredentials = descriptors(options.allowCredentials);

            navigator.credentials
                .get({ publicKey: options })
                .then(function (credential) {
                    return send(
                        config.url,
                        {
                            response: JSON.stringify({
                                id: credential.id,
                                rawId: encode(credential.rawId),
                                type: credential.type,
                                response: {
                                    clientDataJSON: encode(credential.response.clientDataJSON),
                                    authenticatorData: encode(credential.response.authenticatorData),
                                    signature: encode(credential.response.signature),
                                    userHandle: credential.response.userHandle
                                        ? encode(credential.response.userHandle)
                                        : null
                                }
                            })
                        },
                        refusal
                    );
                })
                .catch(function () {
                    say(refusal);
                })
                .then(function () {
                    busy(false);
                });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
