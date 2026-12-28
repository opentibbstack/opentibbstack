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
 * What it must never do: show a reason for a failure. Every sentence it can
 * render is one of the page's own, carried on a data attribute from a constant on
 * PasskeyController — never a status code, never a response body, never a
 * JavaScript error name or message. It picks between those sentences by one
 * distinction only: whether a POST was attempted.
 *
 *   - The browser refused, or threw, before anything was sent — a certificate
 *     error, a cancelled prompt, a timeout. Nothing reached the server and the
 *     challenge is still unused, so the button stays enabled and the next click
 *     runs the ceremony again from a freshly built options object.
 *   - A POST was attempted and was not accepted — a refusal, a non-JSON answer or
 *     a network failure. The server consumes a challenge before it verifies, so
 *     the options in this page are spent: the button is relabelled and the next
 *     click reloads the page, which is issued a new challenge. It never starts a
 *     second ceremony with the old options.
 *   - A POST met a **wait** (task T18). The server charges the account's wait
 *     ladder before it consumes the challenge, so nothing was spent and nothing
 *     changed: the page says so in a sentence of its own and the button keeps its
 *     job. This is told apart from a refusal by one flag the answer carries, never
 *     by a status code and never by anything rendered from the body.
 *
 * The options in the data block are therefore read and never written: each click
 * decodes a fresh copy, because decoding in place would leave base64url fields
 * holding ArrayBuffers and make the second click throw.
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

    /** A shallow copy, so nothing here writes to the parsed data block. */
    function copy(source) {
        var out = {};
        Object.keys(source).forEach(function (key) {
            out[key] = source[key];
        });
        return out;
    }

    /**
     * One decoded options object, built from the data block and never over it.
     *
     * Called once per click. Every field the browser needs as an ArrayBuffer is
     * decoded into the copy, which leaves the block's own strings as strings and
     * lets the next click build another one.
     */
    function freshOptions(config) {
        var source = config.options;
        var options = copy(source);

        options.challenge = decode(source.challenge);

        if (config.ceremony === 'create') {
            options.user = copy(source.user);
            options.user.id = decode(source.user.id);
            options.excludeCredentials = descriptors(source.excludeCredentials);

            return options;
        }

        options.allowCredentials = descriptors(source.allowCredentials);

        return options;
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

    /** The credential the browser produced, in the shape the server reads. */
    function payload(config, credential) {
        if (config.ceremony === 'create') {
            var label = document.getElementById('ots-passkey-label');

            return {
                label: label ? label.value : '',
                response: JSON.stringify({
                    id: credential.id,
                    rawId: encode(credential.rawId),
                    type: credential.type,
                    response: {
                        clientDataJSON: encode(credential.response.clientDataJSON),
                        attestationObject: encode(credential.response.attestationObject),
                        transports: credential.response.getTransports ? credential.response.getTransports() : []
                    }
                })
            };
        }

        return {
            response: JSON.stringify({
                id: credential.id,
                rawId: encode(credential.rawId),
                type: credential.type,
                response: {
                    clientDataJSON: encode(credential.response.clientDataJSON),
                    authenticatorData: encode(credential.response.authenticatorData),
                    signature: encode(credential.response.signature),
                    userHandle: credential.response.userHandle ? encode(credential.response.userHandle) : null
                }
            })
        };
    }

    /**
     * Post a ceremony result and follow the server's answer.
     *
     * Resolves true when the answer was an acceptance and the page is leaving,
     * the string 'wait' when a wait is in force, false for everything else, and
     * never rejects: the caller tells a refused POST from a browser-side failure
     * by that answer alone, and only a POST that was attempted may render the
     * refusal sentence.
     *
     * The 'wait' answer is read from one flag the server sets and **not** from the
     * status code, and the sentence it leads to is the page's own: nothing from a
     * response body is ever rendered. The flag is needed because a wait is not a
     * refusal — nothing about the ceremony was wrong, and saying "that passkey was
     * not accepted" would send somebody to look for a broken key.
     *
     * The server answers JSON on both paths, but it does not always get to: an
     * audit failure renders the HTML "temporarily unavailable" page with a 503,
     * and a session that expired mid-ceremony gets a redirect to the sign-in
     * form. So the body is parsed defensively and a non-JSON answer is a false,
     * never a rendered response body, which on the 503 path is a whole HTML
     * document.
     */
    function send(url, body) {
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
                body: JSON.stringify(body)
            })
            .then(function (response) {
                return response
                    .json()
                    .catch(function () {
                        return null;
                    })
                    .then(function (answer) {
                        if (response.ok && answer && answer.ok && answer.redirect) {
                            window.location.assign(answer.redirect);

                            return true;
                        }

                        if (answer && answer.wait === true) {
                            return 'wait';
                        }

                        return false;
                    });
            })
            .catch(function () {
                return false;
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
        var browserFailure = button.getAttribute('data-browser-failure');
        var retry = button.getAttribute('data-retry');
        var unsupported = button.getAttribute('data-unsupported');
        var wait = button.getAttribute('data-wait');

        // Set once a POST was attempted and not accepted. The challenge behind the
        // options in this page is spent by then, so the button's job changes from
        // running a ceremony to fetching a page that carries a new one.
        var spent = false;

        // A secure context is required: https, or localhost. A named host over
        // plain http is not one, which is why the development profile needs local
        // TLS. The message is rendered rather than the button hidden, so somebody
        // on the wrong URL is told why. This is the one state that leaves the
        // button disabled: no number of clicks can make a ceremony possible here.
        if (!window.isSecureContext || !window.PublicKeyCredential || !navigator.credentials) {
            button.disabled = true;
            say(unsupported);
            return;
        }

        button.addEventListener('click', function () {
            if (spent) {
                window.location.reload();
                return;
            }

            busy(true);

            var ceremony;

            try {
                ceremony =
                    config.ceremony === 'create'
                        ? navigator.credentials.create({ publicKey: freshOptions(config) })
                        : navigator.credentials.get({ publicKey: freshOptions(config) });
            } catch (error) {
                // Thrown rather than rejected, which some browsers do for a
                // malformed or impossible request. Nothing was sent.
                say(browserFailure);
                busy(false);
                return;
            }

            ceremony
                .then(function (credential) {
                    return send(config.url, payload(config, credential));
                })
                .then(function (accepted) {
                    if (accepted === 'wait') {
                        // A wait, which is not a refusal: nothing about the
                        // ceremony was wrong and the server read none of it. The
                        // challenge is **not** spent — it is charged before the
                        // challenge is consumed — so the options in this page are
                        // still good and the button keeps its job. The sentence is
                        // the page's own and carries no number: the page would have
                        // to be reloaded to show one that is still true.
                        say(wait);

                        return;
                    }

                    if (accepted === false) {
                        say(refusal);
                        spent = true;
                        // textContent for the reason say() gives, and the label is
                        // the server's own constant.
                        button.textContent = retry;
                    }
                })
                .catch(function () {
                    // Only reachable before the fetch: a rejected ceremony, or a
                    // credential this cannot read. send() resolves either way, so
                    // nothing that was posted lands here.
                    say(browserFailure);
                })
                .then(function () {
                    // Every path but the unsupported one leaves the button usable:
                    // a ceremony to run again, or a page to reload.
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
