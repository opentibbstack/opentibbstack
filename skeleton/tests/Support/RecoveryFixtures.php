<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Identity\ResetIdentityFactors;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * The fixtures the recovery-code tests share (Phase 2 deliverable 5, decision
 * 0023, task T14).
 *
 * A trait rather than Pest helper functions, for the reason {@see TotpFixtures}
 * gives: Pest declares `function` helpers globally for the whole suite.
 *
 * It builds on {@see TotpFixtures}: a recovery code is a third second factor on
 * the same pending state task T9 ships, so every test here starts with a
 * password.
 *
 * The codes are read **out of the response**, because that one response is the
 * only place they exist — there is no route that shows them again and nothing
 * stores them in the clear. Parsing a page is normally a test smell; here it is
 * the only honest way to get at what a person was actually shown.
 */
trait RecoveryFixtures
{
    /**
     * A second password, for making a pending session stale.
     *
     * A committed fixture and a credential for nothing, like
     * {@see TotpFixtures::PASSWORD}: it protects an account that exists for one
     * test.
     */
    protected const string SECOND_PASSWORD = 'another correct horse';

    /**
     * Create a set of codes through the real POST, and return what was shown.
     *
     * @return list<string> The ten codes, formatted exactly as the page showed
     *                      them.
     */
    protected function recoveryCreate(): array
    {
        return $this->recoveryCodesIn($this->post(self::HOST.'/sign-in/recovery-codes'));
    }

    /**
     * The codes a response showed, in order.
     *
     * @return list<string>
     */
    protected function recoveryCodesIn(TestResponse $response): array
    {
        $matched = [];

        preg_match_all(
            '/<li>([A-Z2-7]{4}(?: [A-Z2-7]{4}){5})<\/li>/',
            $response->getContent() === false ? '' : $response->getContent(),
            $matched,
        );

        return array_values($matched[1]);
    }

    /**
     * How many unused codes an identity holds, read straight off the connection.
     */
    protected function unusedRecoveryCodes(int $identityId): int
    {
        return DB::connection(LandlordMigrations::CONNECTION)
            ->table(RecoveryCodeFactor::TABLE)
            ->where('identity_id', $identityId)
            ->whereNull('used_at')
            ->count();
    }

    /**
     * Every code row an identity holds, in order.
     *
     * @return list<object>
     */
    protected function recoveryCodeRows(int $identityId): array
    {
        return DB::connection(LandlordMigrations::CONNECTION)
            ->table(RecoveryCodeFactor::TABLE)
            ->where('identity_id', $identityId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Spend every code but one, by marking the rows directly.
     *
     * Not through the screens: spending nine codes over nine requests would need
     * nine fresh pending sessions and would prove nothing this does not. The
     * single-use path itself is proved over real requests in
     * `RecoveryCodeUseTest`.
     */
    protected function spendAllRecoveryCodesBut(int $identityId, int $keep): void
    {
        $rows = $this->recoveryCodeRows($identityId);

        $spend = array_slice($rows, 0, max(0, count($rows) - $keep));

        foreach ($spend as $row) {
            DB::connection(LandlordMigrations::CONNECTION)
                ->table(RecoveryCodeFactor::TABLE)
                // @phpstan-ignore-next-line property.nonObject (a stdClass row)
                ->where('id', $row->id)
                ->update(['used_at' => now()->toDateTimeString()]);
        }
    }

    /**
     * The credential version the row currently holds.
     */
    protected function credentialVersion(int $identityId): int
    {
        $value = DB::connection(LandlordMigrations::CONNECTION)
            ->table(Identity::TABLE)
            ->where('id', $identityId)
            ->value('credential_version');

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Make this session stale by setting a new password, the way an operator
     * does.
     *
     * The factor rows survive, which is what makes this the column of the
     * staleness matrix that isolates the credential version: nothing else about
     * the account has changed.
     */
    protected function staleByPasswordChange(int $identityId): void
    {
        app(SetIdentityPassword::class)->set($identityId, self::SECOND_PASSWORD);
    }

    /**
     * Make this session stale by resetting the account's factors.
     *
     * Deliberately over-determined: a reset deletes the factor rows and the codes
     * as well as raising the version, so a refusal afterwards has more than one
     * cause. That is the real operator path, and
     * {@see staleByPasswordChange()} is the narrow one beside it.
     */
    protected function staleByReset(int $identityId): void
    {
        app(ResetIdentityFactors::class)->reset($identityId, 'A test reset.');
    }

    /**
     * An account holding an authenticator, a passkey and a set of recovery codes,
     * with a pending session that has passed a factor.
     *
     * The host and the origin are passed in rather than read from
     * {@see PasskeyFixtures}: a trait cannot reach another trait's protected
     * constants without assuming which traits a test class composes, and the two
     * values are `self::PASSKEY_HOST` and `self::PASSKEY_ORIGIN` at every call
     * site. The caller switches passkeys on first.
     *
     * @return array{0: int, 1: list<string>} The identity id and its codes.
     */
    protected function fullyEnrolled(string $host, string $origin): array
    {
        [$identity] = $this->totpEnrolled();

        $this->get($origin.'/sign-in/passkey/enrol')->assertOk();

        $this->postJson($origin.'/sign-in/passkey/enrol', [
            'label' => 'A key',
            'response' => PasskeyAuthenticator::create()->register(
                $this->passkeyChallenge(),
                $host,
                $origin,
            ),
        ])->assertOk();

        return [(int) $identity->id, $this->recoveryCreate()];
    }

    /**
     * A second, independent connection to the same landlord database.
     *
     * A configuration clone rather than a second configured connection: what is
     * wanted is a second **session** on the same server, and nothing about this
     * one is special. It is deliberately not the guarded landlord connection —
     * the statement guard is attached to that one by name — and everything the
     * tests do with it is a read.
     *
     * A test using this has to be on {@see CleansLandlordRows}: a second
     * connection cannot see rows held inside another connection's open
     * transaction, so {@see RollsBackLandlordRows} would hide them.
     */
    protected function probeConnection(): Connection
    {
        config([
            'database.connections.landlord_probe' => config(
                'database.connections.'.LandlordMigrations::CONNECTION,
            ),
        ]);

        return DB::connection('landlord_probe');
    }

    /**
     * Drop the probe's own PDO.
     *
     * Called from a test's `afterEach`, so the suite holds one probe connection
     * per test rather than one per test that ever ran.
     */
    protected function forgetProbeConnection(): void
    {
        DB::purge('landlord_probe');
    }

    /**
     * One code's selector, as the table stores it.
     */
    protected function selectorOf(string $formatted): string
    {
        return substr(str_replace(' ', '', $formatted), 0, RecoveryCode::SELECTOR_LENGTH);
    }
}
