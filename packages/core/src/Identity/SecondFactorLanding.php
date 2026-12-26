<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Tenancy\CentralHosts;

/**
 * Where a person goes after their password is accepted (Phase 2 deliverable 5,
 * decision 0021 section 3, task T13).
 *
 * The implementation behind {@see ChoosesSecondFactor}. One decision, in one
 * place, because three callers need the same answer and a second copy would
 * drift: the sign-in controller after an accepted password, and the two
 * second-factor controllers when their own screens have nothing to do. Task T12
 * answered it with one boolean inside the sign-in controller, which stopped being
 * enough the moment there were two kinds of factor and one of them could be
 * switched off.
 *
 * ## The table it implements
 *
 * `T` is a confirmed time-based factor, `P` is at least one passkey, `E` is
 * `ots.passkeys` **and** this being the canonical central host:
 *
 * | T   | P   | E   | Where it lands                               |
 * | --- | --- | --- | -------------------------------------------- |
 * | no  | no  | off | enrol a time-based factor                    |
 * | no  | no  | on  | enrol a time-based factor, passkey offered   |
 * | yes | no  | any | the code screen                              |
 * | no  | yes | on  | the passkey screen                           |
 * | no  | yes | off | **recovery**, **unavailable** or **wrong host** |
 * | yes | yes | on  | the passkey screen, code screen offered      |
 * | yes | yes | off | the code screen                              |
 *
 * Task T14 changed one cell of that table and nothing else: the row with a
 * passkey and no code screen now lands on the recovery screen when the account
 * holds an unused recovery code, and keeps the dead end when it does not
 * (decision 0023, proposal 0006).
 *
 * Passkey first when both exist and passkeys can run: fewer steps and
 * phishing-resistant, with the code screen always one link away so a lost phone
 * is not a dead end.
 *
 * The first two rows both land on the time-based enrolment screen, which is why
 * task T9's and task T12's destination assertions are unchanged by task T13.
 *
 * ## Off the canonical host
 *
 * A passkey ceremony only works on the host the relying-party ID was taken from
 * (decision 0021 section 3), so off that host a passkey is not offered at all: a
 * confirmed time-based factor goes to the code screen as usual, and a
 * passkey-only identity gets {@see ChoosesSecondFactor::DESTINATION_WRONG_HOST},
 * a page naming the canonical host — and naming the code route only when the
 * account actually holds one, never otherwise.
 *
 * The two dead ends are told apart deliberately: **wrong host** is something the
 * person can act on, by opening the canonical host, and **unavailable** is not,
 * because the installation has switched passkeys off and only an operator can
 * help. One sentence for both would have been simpler and would have sent
 * somebody to a host that cannot help them either.
 *
 * ## The current host is read, and is used for nothing else
 *
 * It decides whether to *offer* a passkey. It never becomes a relying-party ID or
 * an origin: those come from configuration alone (decision 0021 section 3,
 * AGENTS.md rule 17), and {@see PasskeyCeremonies} is handed them as closures over
 * configuration so it cannot reach a request even by accident.
 *
 * Internal (decision 0014 section 3). Phase 5's admin screens may want "which
 * factors does this account hold" as a published question; nothing outside core
 * asks it today.
 */
final readonly class SecondFactorLanding implements ChoosesSecondFactor
{
    /**
     * @param  Closure(): bool  $passkeysEnabled  Whether `ots.passkeys` is on, as
     *                                            a factory, so configuration is
     *                                            read per request rather than at
     *                                            construction.
     * @param  Closure(): string  $currentHost  The host this request arrived on,
     *                                          normalised the one way the host
     *                                          gate normalises it.
     */
    public function __construct(
        private PendingSecondFactor $pending,
        private SecondFactorEnrolment $factors,
        private RecoveryCodes $codes,
        private CredentialVersion $version,
        private CentralHosts $hosts,
        private Closure $passkeysEnabled,
        private Closure $currentHost,
    ) {}

    public function destination(): string
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            // No pending session, or a stale one. Answered as "nothing enrolled",
            // because no route reaches this far: the middleware refuses first,
            // and an answer that said more would say whether a session existed.
            return self::DESTINATION_ENROL_TOTP;
        }

        $totp = $this->factors->holdsAConfirmedTotp($identityId);
        $passkey = $this->factors->holdsAPasskey($identityId);

        if (! $totp && ! $passkey) {
            return self::DESTINATION_ENROL_TOTP;
        }

        if ($passkey && $this->passkeysUsable()) {
            return self::DESTINATION_PASSKEY;
        }

        if ($totp) {
            return self::DESTINATION_TOTP;
        }

        // A passkey and nothing else, and passkeys cannot run here. Either this
        // is the wrong host, which the person can act on, or the installation has
        // switched them off, which only an operator can.
        if (($this->passkeysEnabled)()) {
            return self::DESTINATION_WRONG_HOST;
        }

        // Task T14: the dead end has a door now, when the account holds one
        // (decision 0023). Only this arm of the table changes — the wrong-host
        // page keeps its own answer and gains a link, because somebody there can
        // still fix it by opening the right address and should not spend a code
        // to avoid the trip.
        return $this->offersRecovery() ? self::DESTINATION_RECOVERY : self::DESTINATION_UNAVAILABLE;
    }

    public function canonicalHost(): string
    {
        return $this->hosts->canonical();
    }

    public function offersTotp(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        return $identityId !== null && $this->factors->holdsAConfirmedTotp($identityId);
    }

    public function offersPasskey(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        return $identityId !== null && $this->passkeysUsable() && $this->factors->holdsAPasskey($identityId);
    }

    public function offersPasskeyEnrolment(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        return $identityId !== null && $this->passkeysUsable() && ! $this->factors->holdsAPasskey($identityId);
    }

    public function offersRecovery(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return false;
        }

        // Both halves, and the first one matters: an account with codes and no
        // confirmed factor belongs on the enrolment screen, because a recovery
        // code is a way back into an account that has a second factor and never a
        // substitute for enrolling one. `RecoveryCodes::verify()` enforces the
        // same rule on the server.
        return $this->factors->holdsAConfirmedFactor($identityId)
            && $this->codes->unusedCount($identityId) > 0;
    }

    public function recoveryCodesRemaining(): ?int
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return null;
        }

        // A password alone does not entitle anybody to a count of somebody's
        // remaining credentials.
        if ($this->pending->secondFactorVerifiedAt() === null) {
            return null;
        }

        // And neither does a session opened before the credentials changed. Null
        // rather than zero here is load bearing: an operator reset deletes the
        // codes and raises the version together, so a caller reading zero would
        // mistake a reset account for one that merely needs a new set, and would
        // keep a stale session alive to say so.
        if (! $this->version->matchesPending()) {
            return null;
        }

        return $this->codes->unusedCount($identityId);
    }

    /**
     * Whether a passkey ceremony could run on this request at all.
     *
     * Both halves matter: the installation has to have switched passkeys on, and
     * this has to be the host whose name is in every credential already
     * registered.
     */
    public function passkeysUsable(): bool
    {
        return ($this->passkeysEnabled)() && ($this->currentHost)() === $this->hosts->canonical();
    }
}
