<?php

declare(strict_types=1);

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A software authenticator, for tests only (Phase 2 deliverable 5, task T13).
 *
 * WebAuthn publishes no test vectors the way RFC 6238 does (decision 0021
 * section 1), so the proof that OTS verifies a ceremony correctly is a
 * round-trip against a thing that behaves like an authenticator, plus a set of
 * negative fixtures that each flip exactly one field. This is that thing.
 *
 * ## It calls openssl directly, and that is test-only
 *
 * `openssl_*` is banned outside `OpenTibbStack\Core\Encryption`
 * (`phpstan-disallowed.neon`), and that ban does not reach here: `phpstan.neon`
 * analyses `app`, `tools`, `../packages/core/src` and `../packages/ui/src`, and
 * no test directory is in that list. The allowance is deliberate and bounded —
 * production code never generates a key pair, never signs anything and never
 * assembles authenticator data; it only ever verifies, through the library
 * behind `OpenTibbStack\Core\Identity\PasskeyCeremonies`.
 *
 * Nothing here is a credential for anything: the key pair lives for one test.
 *
 * ## What it builds
 *
 * Registration: `clientDataJSON`, authenticator data carrying the attested
 * credential data and a COSE ES256 public key, and a CBOR attestation object with
 * `fmt: none` and an empty statement — which is what a conforming client produces
 * when the relying party asks for `attestation: none`.
 *
 * Assertion: `clientDataJSON`, authenticator data, and a DER ECDSA signature over
 * `authenticatorData ‖ sha256(clientDataJSON)`.
 *
 * Every field a negative test needs to corrupt is a named parameter, so a fixture
 * reads as "the same ceremony, with the origin wrong" rather than as a second
 * copy of this file.
 */
final class PasskeyAuthenticator
{
    /**
     * Authenticator data flags. UP is user present, UV is user verified, AT says
     * attested credential data follows.
     */
    public const int FLAG_USER_PRESENT = 0x01;

    public const int FLAG_USER_VERIFIED = 0x04;

    public const int FLAG_ATTESTED_DATA = 0x40;

    private OpenSSLAsymmetricKey $key;

    /**
     * @param  string  $credentialId  Raw bytes. 32 by default, which is inside the
     *                                specification's 1023-byte maximum and long
     *                                enough to be unique across a test run.
     */
    public function __construct(
        public readonly string $credentialId = '',
    ) {
        $key = openssl_pkey_new(self::keyOptions());

        if (! $key instanceof OpenSSLAsymmetricKey) {
            // The error string is in the message on purpose: the usual cause is
            // configuration rather than code, and a bare "could not generate"
            // sends the next contributor looking in the wrong place.
            throw new RuntimeException(sprintf(
                'Could not generate a test key pair: %s',
                openssl_error_string() ?: 'no OpenSSL error reported',
            ));
        }

        $this->key = $key;
    }

    /**
     * The key-generation options, with an OpenSSL configuration file when this
     * platform needs one named.
     *
     * The Windows PHP build looks for `openssl.cnf` at a fixed path under
     * `Program Files` unless `OPENSSL_CONF` says otherwise, and a developer
     * machine generally has it beside the binary instead, so `openssl_pkey_new()`
     * fails there with "error:80000002". Naming the file keeps the suite
     * independent of a machine-wide environment variable. On Linux — which is
     * what CI runs — none of the candidates exist and the system default is used,
     * so nothing is passed.
     *
     * @return array<string, mixed>
     */
    private static function keyOptions(): array
    {
        $options = [
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ];

        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            PHP_BINDIR.'/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
        ], static fn (?string $path): bool => is_string($path) && is_file($path));

        if ($candidates !== []) {
            $options['config'] = (string) reset($candidates);
        }

        return $options;
    }

    /**
     * A fresh authenticator with a random credential id.
     */
    public static function create(?string $credentialId = null): self
    {
        return new self($credentialId ?? random_bytes(32));
    }

    /**
     * A registration response, as the browser would post it.
     *
     * @param  string  $challenge  The raw challenge, exactly as the server issued
     *                             it.
     */
    public function register(
        string $challenge,
        string $relyingPartyId,
        string $origin,
        int $signCount = 0,
        ?string $type = null,
        ?string $rpIdHashOverride = null,
    ): string {
        $clientData = self::clientData($type ?? 'webauthn.create', $challenge, $origin);

        $authData = $this->authenticatorData(
            $rpIdHashOverride ?? hash('sha256', $relyingPartyId, true),
            self::FLAG_USER_PRESENT | self::FLAG_USER_VERIFIED | self::FLAG_ATTESTED_DATA,
            $signCount,
            withAttestedData: true,
        );

        $attestation = MapObject::create()
            ->add(new TextStringObject('fmt'), new TextStringObject('none'))
            ->add(new TextStringObject('attStmt'), MapObject::create())
            ->add(new TextStringObject('authData'), new ByteStringObject($authData));

        return self::encode([
            'id' => self::base64url($this->credentialId),
            'rawId' => self::base64url($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::base64url($clientData),
                'attestationObject' => self::base64url((string) $attestation),
                'transports' => ['internal'],
            ],
        ]);
    }

    /**
     * An assertion response, as the browser would post it.
     *
     * @param  string|null  $signatureOverride  Raw bytes to send instead of a
     *                                          real signature, for the fixture
     *                                          that proves a bad signature is
     *                                          refused.
     */
    public function assert(
        string $challenge,
        string $relyingPartyId,
        string $origin,
        int $signCount = 1,
        string $userHandle = '',
        ?string $type = null,
        ?string $rpIdHashOverride = null,
        ?string $signatureOverride = null,
    ): string {
        $clientData = self::clientData($type ?? 'webauthn.get', $challenge, $origin);

        $authData = $this->authenticatorData(
            $rpIdHashOverride ?? hash('sha256', $relyingPartyId, true),
            self::FLAG_USER_PRESENT | self::FLAG_USER_VERIFIED,
            $signCount,
            withAttestedData: false,
        );

        $signature = $signatureOverride ?? $this->sign($authData.hash('sha256', $clientData, true));

        return self::encode([
            'id' => self::base64url($this->credentialId),
            'rawId' => self::base64url($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::base64url($clientData),
                'authenticatorData' => self::base64url($authData),
                'signature' => self::base64url($signature),
                'userHandle' => $userHandle === '' ? null : self::base64url($userHandle),
            ],
        ]);
    }

    /**
     * The COSE-encoded public key, which is what the server stores.
     */
    public function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->key);

        if ($details === false || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Could not read the test key pair.');
        }

        // COSE_Key for ES256: kty 2 (EC2), alg -7, crv 1 (P-256), x, y. The
        // coordinates are left-padded to 32 bytes, because openssl trims a
        // leading zero byte and a 31-byte coordinate is not a P-256 coordinate.
        return (string) MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), new ByteStringObject(
                str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT),
            ))
            ->add(NegativeIntegerObject::create(-3), new ByteStringObject(
                str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT),
            ));
    }

    /**
     * `clientDataJSON`, exactly as a browser writes it.
     */
    private static function clientData(string $type, string $challenge, string $origin): string
    {
        return self::encode([
            'type' => $type,
            'challenge' => self::base64url($challenge),
            'origin' => $origin,
            'crossOrigin' => false,
        ]);
    }

    /**
     * Authenticator data: the relying-party hash, flags, counter, and for a
     * registration the attested credential data.
     */
    private function authenticatorData(
        string $rpIdHash,
        int $flags,
        int $signCount,
        bool $withAttestedData,
    ): string {
        $data = $rpIdHash.chr($flags).pack('N', $signCount);

        if (! $withAttestedData) {
            return $data;
        }

        // Sixteen zero bytes: `attestation: none` means the client zeroes the
        // AAGUID, and OTS stores no AAGUID at all (decision 0021 section 4).
        return $data
            .str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$this->coseKey();
    }

    private function sign(string $message): string
    {
        $signature = '';

        // No config option here: signing with an already-loaded key reads no
        // configuration file, unlike generating one.
        if (! openssl_sign($message, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the test assertion.');
        }

        return $signature;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function encode(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
