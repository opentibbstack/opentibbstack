<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use JsonException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\Exception\CounterException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * The only class in OTS that names the WebAuthn library (Phase 2 deliverable 5,
 * decision 0021 sections 2 and 5, task T13).
 *
 * Everything above it — {@see VerifyPasskey}, the controller, the views —
 * exchanges JSON strings and plain arrays with this class and never a
 * `Webauthn\` type. That is decision 0021 section 2, and
 * `skeleton/tests/Architecture/PasskeyLibraryBoundaryTest.php` fails the check
 * command if a second class reaches for the namespace.
 *
 * Why the boundary is drawn here rather than at the published contract alone:
 * the library's option and response classes are its own versioned surface, and a
 * value object from it appearing in an OTS signature is an upgrade OTS would then
 * have to coordinate across every caller. A JSON string is what the browser needs
 * anyway, and a plain array is what a database row is.
 *
 * ## It verifies and it decides nothing else
 *
 * No session, no database, no audit entry, no configuration beyond what it is
 * handed. The relying-party ID and the origin arrive as constructor values
 * resolved from configuration by the service provider (decision 0021 section 3),
 * so this class cannot read a host from a request even by accident.
 *
 * ## Attestation is `none`, and nothing else is accepted
 *
 * The attestation statement support manager holds `NoneAttestationStatementSupport`
 * and nothing else, which is also the library's own default. A response in any
 * other format fails to denormalise and is refused. Verifying a real attestation
 * would need a FIDO metadata service, a trust store and a process for updating it,
 * and the library's advisory history is concentrated in exactly that code
 * (decision 0021 section 1). The factory's metadata support is never switched on
 * and no class from that part of the library is named anywhere in OTS —
 * `PasskeyLibraryBoundaryTest` fails the check command if one appears, and its
 * rule is deliberately strict enough that even a mention in prose trips it, which
 * is why this paragraph names none.
 *
 * ## The counter, and the one refusal that is reported back
 *
 * The library's `CheckCounter` step runs **after** `CheckSignature` and throws
 * `CounterException` when a received counter is not above the stored one — with
 * the pair `0` and `0` deliberately exempt, because many platform authenticators
 * always report zero. That ordering is what lets decision 0021 section 5 say the
 * regression is audited "after the signature has verified": by the time the
 * exception is thrown, the signature is already good. So
 * {@see verifyAssertion()} answers with a counter regression distinguished from
 * every other failure, and nothing else is.
 *
 * Internal (decision 0014 section 3).
 */
final class PasskeyCeremonies
{
    /**
     * What the browser is asked for. Decision 0021 section 5 fixes all four.
     */
    public const string ATTESTATION = PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE;

    public const string USER_VERIFICATION = AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED;

    public const string RESIDENT_KEY = AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_DISCOURAGED;

    /**
     * How long the browser is told the ceremony may take, in milliseconds.
     *
     * The same figure as `PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS`, so the
     * two agree — but the hint is advisory and client-side, and the session's
     * expiry is what decides.
     */
    public const int TIMEOUT_MILLISECONDS = PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS * 1000;

    /**
     * The COSE algorithms accepted, most preferred first: ES256 then RS256.
     *
     * Spelt as the COSE identifiers rather than imported from the algorithm
     * library, because these two numbers are the wire format and not an
     * implementation detail. ES256 is what every modern authenticator produces;
     * RS256 is kept for older Windows Hello credentials.
     *
     * @var list<int>
     */
    private const array ALGORITHMS = [-7, -257];

    /**
     * @param  Closure(): string  $relyingPartyId  The canonical central host,
     *                                             from configuration alone.
     * @param  Closure(): string  $origin  `https://` plus that host. Never built
     *                                     from a request, a header or a
     *                                     generated URL (AGENTS.md rule 17,
     *                                     decision 0021 section 3).
     * @param  Closure(): string  $relyingPartyName  What an authenticator app
     *                                               shows this platform as.
     */
    public function __construct(
        private readonly Closure $relyingPartyId,
        private readonly Closure $origin,
        private readonly Closure $relyingPartyName,
    ) {}

    /**
     * The creation options for one registration ceremony, as JSON.
     *
     * @param  string  $challenge  Raw bytes, already issued and stored.
     * @param  string  $userHandle  The opaque user handle; see
     *                              {@see VerifyPasskey} for why it is the
     *                              identity id and what that does and does not
     *                              reveal.
     * @param  string  $userName  What the authenticator shows beside the
     *                            platform name. Never an email address
     *                            (decision 0021 section 3).
     * @param  list<string>  $excludeCredentialIds  Raw credential ids this
     *                                              identity already holds, so an
     *                                              authenticator that has one
     *                                              refuses to make a second.
     */
    public function creationOptions(
        string $challenge,
        string $userHandle,
        string $userName,
        array $excludeCredentialIds,
    ): string {
        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create(($this->relyingPartyName)(), ($this->relyingPartyId)()),
            user: PublicKeyCredentialUserEntity::create($userName, $userHandle, $userName),
            challenge: $challenge,
            pubKeyCredParams: array_map(
                static fn (int $algorithm): PublicKeyCredentialParameters => PublicKeyCredentialParameters::createPk(
                    $algorithm,
                ),
                self::ALGORITHMS,
            ),
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: self::USER_VERIFICATION,
                residentKey: self::RESIDENT_KEY,
            ),
            attestation: self::ATTESTATION,
            excludeCredentials: array_map(
                static fn (string $id): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                    PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    $id,
                ),
                $excludeCredentialIds,
            ),
            timeout: self::TIMEOUT_MILLISECONDS,
        );

        return $this->encode($options);
    }

    /**
     * The request options for one assertion ceremony, as JSON.
     *
     * @param  list<string>  $allowCredentialIds  Raw credential ids this identity
     *                                            holds. Always supplied: the
     *                                            identity is known from the
     *                                            pending session, so a
     *                                            discoverable credential buys
     *                                            nothing (decision 0021
     *                                            section 5).
     */
    public function requestOptions(string $challenge, array $allowCredentialIds): string
    {
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: $challenge,
            rpId: ($this->relyingPartyId)(),
            allowCredentials: array_map(
                static fn (string $id): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                    PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    $id,
                ),
                $allowCredentialIds,
            ),
            userVerification: self::USER_VERIFICATION,
            timeout: self::TIMEOUT_MILLISECONDS,
        );

        return $this->encode($options);
    }

    /**
     * Verify a registration response, or answer null.
     *
     * Null for every failure, with no reason: a malformed body, an unknown
     * attestation format, a wrong origin, a wrong relying-party hash, a bad
     * signature and a challenge mismatch all answer the same way, because the
     * caller renders one sentence for all of them.
     *
     * @param  string  $response  The browser's JSON, exactly as it arrived.
     * @param  string  $challenge  The raw challenge, already consumed from the
     *                             session.
     * @param  list<string>  $excludeCredentialIds  Raw credential ids this
     *                                              identity already holds.
     * @return array{credential_id: string, public_key: string, sign_count: int, transports: string|null}|null
     */
    public function verifyRegistration(
        string $response,
        string $challenge,
        string $userHandle,
        string $userName,
        array $excludeCredentialIds,
    ): ?array {
        try {
            $credential = $this->deserialize($response);

            $authenticatorResponse = $credential->response;

            if (! $authenticatorResponse instanceof AuthenticatorAttestationResponse) {
                // An assertion posted to the registration route. Refused here
                // rather than further in, at the same cost and with the same
                // answer (decision 0021, and the cross-route rule task T12 set).
                return null;
            }

            $record = $this->attestationValidator()->check(
                $authenticatorResponse,
                $this->creationOptionsObject($challenge, $userHandle, $userName, $excludeCredentialIds),
                ($this->relyingPartyId)(),
            );

            $transports = array_values(array_filter(
                $record->transports,
                static fn (string $transport): bool => $transport !== '',
            ));

            return [
                'credential_id' => $record->publicKeyCredentialId,
                'public_key' => $record->credentialPublicKey,
                'sign_count' => $record->counter,
                // One short string, not a list: it is only ever handed back to
                // the browser as a hint, and a column is cheaper than a table.
                'transports' => $transports === [] ? null : implode(',', $transports),
            ];
        } catch (Throwable) {
            // Deliberately every throwable and deliberately no reason. The
            // library distinguishes a dozen failures; the person at the screen is
            // told one sentence, and the distinctions are not worth a second
            // shape of answer. Task T18 put a wait ladder in front of this
            // endpoint; it did not make a second sentence worth having.
            return null;
        }
    }

    /**
     * Verify an assertion response.
     *
     * The row arrives as the caller read it, and the allowed list is every
     * credential id this identity holds.
     *
     * @param  array{credential_id: string, public_key: string, sign_count: int, transports: string|null}  $stored
     * @param  list<string>  $allowCredentialIds
     */
    public function verifyAssertion(
        string $response,
        string $challenge,
        string $userHandle,
        array $stored,
        array $allowCredentialIds,
    ): PasskeyAssertionOutcome {
        try {
            $credential = $this->deserialize($response);

            $authenticatorResponse = $credential->response;

            if (! $authenticatorResponse instanceof AuthenticatorAssertionResponse) {
                // A registration posted to the assertion route.
                return PasskeyAssertionOutcome::refused();
            }

            if (! hash_equals($stored['credential_id'], $credential->rawId)) {
                // The row the caller read is not the credential that answered.
                // The caller looks the row up by the submitted id, so this is a
                // guard against a future caller rather than a reachable state.
                return PasskeyAssertionOutcome::refused();
            }

            $checked = $this->assertionValidator()->check(
                $this->credentialRecord($stored, $userHandle),
                $authenticatorResponse,
                $this->requestOptionsObject($challenge, $allowCredentialIds),
                ($this->relyingPartyId)(),
                $userHandle,
            );

            return PasskeyAssertionOutcome::accepted($checked->counter);
        } catch (CounterException) {
            // The signature verified and the counter went backwards: the library
            // runs CheckCounter after CheckSignature, which is what makes this
            // distinction safe to report. The caller audits it and refuses.
            return PasskeyAssertionOutcome::counterRegressed();
        } catch (Throwable) {
            return PasskeyAssertionOutcome::refused();
        }
    }

    /**
     * The creation options object, rebuilt for verification.
     *
     * The same values the page was given. They are rebuilt rather than stored
     * because everything in them is derived: the challenge comes from the
     * session, the relying party from configuration, and the exclusion list from
     * the database. Storing a serialised options document would mean trusting a
     * session value to describe what the server asked for.
     *
     * @param  list<string>  $excludeCredentialIds
     */
    private function creationOptionsObject(
        string $challenge,
        string $userHandle,
        string $userName,
        array $excludeCredentialIds,
    ): PublicKeyCredentialCreationOptions {
        $json = $this->creationOptions($challenge, $userHandle, $userName, $excludeCredentialIds);

        return $this->serializer()->deserialize($json, PublicKeyCredentialCreationOptions::class, 'json');
    }

    /**
     * @param  list<string>  $allowCredentialIds
     */
    private function requestOptionsObject(
        string $challenge,
        array $allowCredentialIds,
    ): PublicKeyCredentialRequestOptions {
        $json = $this->requestOptions($challenge, $allowCredentialIds);

        return $this->serializer()->deserialize($json, PublicKeyCredentialRequestOptions::class, 'json');
    }

    /**
     * The stored row as the library's credential record.
     *
     * `EmptyTrustPath` and a null AAGUID because attestation is `none`: the
     * client replaced the statement with an empty map and zeroed the AAGUID, so
     * there is no trust path to carry and no device model to name. OTS stores
     * neither (decision 0021 section 4).
     *
     * @param  array{credential_id: string, public_key: string, sign_count: int, transports: string|null}  $stored
     */
    private function credentialRecord(array $stored, string $userHandle): CredentialRecord
    {
        return CredentialRecord::create(
            publicKeyCredentialId: $stored['credential_id'],
            type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            transports: $stored['transports'] === null ? [] : explode(',', $stored['transports']),
            attestationType: 'none',
            trustPath: EmptyTrustPath::create(),
            aaguid: self::nullAaguid(),
            credentialPublicKey: $stored['public_key'],
            userHandle: $userHandle,
            counter: $stored['sign_count'],
        );
    }

    /**
     * The all-zero AAGUID, which is what `attestation: none` leaves behind.
     */
    private static function nullAaguid(): Uuid
    {
        return Uuid::fromString('00000000-0000-0000-0000-000000000000');
    }

    private function attestationValidator(): AuthenticatorAttestationResponseValidator
    {
        return AuthenticatorAttestationResponseValidator::create(
            $this->ceremonyFactory()->creationCeremony([($this->origin)()]),
        );
    }

    private function assertionValidator(): AuthenticatorAssertionResponseValidator
    {
        return AuthenticatorAssertionResponseValidator::create(
            $this->ceremonyFactory()->requestCeremony([($this->origin)()]),
        );
    }

    /**
     * The ceremony factory, configured and never widened.
     *
     * `setAllowedOrigins()` with exactly one origin is what makes the origin
     * check an exact-match against configuration rather than against the request
     * host, and `allowSubdomains` is left false so a practice subdomain is not an
     * acceptable origin for a central credential.
     */
    private function ceremonyFactory(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;

        $factory->setAttestationStatementSupportManager($this->attestationSupport());
        $factory->setAllowedOrigins([($this->origin)()], allowSubdomains: false);

        return $factory;
    }

    /**
     * Attestation `none` and nothing else, ever.
     */
    private function attestationSupport(): AttestationStatementSupportManager
    {
        return new AttestationStatementSupportManager([new NoneAttestationStatementSupport]);
    }

    private function serializer(): SerializerInterface
    {
        return (new WebauthnSerializerFactory($this->attestationSupport()))->create();
    }

    private function deserialize(string $response): PublicKeyCredential
    {
        return $this->serializer()->deserialize($response, PublicKeyCredential::class, 'json');
    }

    /**
     * One options document as JSON.
     *
     * Null values are skipped, because an authenticator reads a missing key and
     * an explicit null differently, and the browser's own serialisation omits
     * them.
     *
     * @throws JsonException never in practice; declared because the serializer
     *                       may raise one and the caller treats it as a refusal.
     */
    private function encode(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): string
    {
        return $this->serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);
    }
}
