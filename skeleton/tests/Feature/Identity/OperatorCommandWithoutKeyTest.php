<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\KnownBrowser;
use OpenTibbStack\Core\Identity\LoginGuard;
use OpenTibbStack\Core\Identity\ResetIdentityFactors;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * The two operator commands succeed with no derivation key (MASTERPLAN Phase 2
 * deliverable 14, decision 0027 section 8, task T18).
 *
 * Both hand an account back to the person who owns it, and both clear that
 * account's wait ladders and forget its remembered browsers **after** their own
 * transaction has committed, because Redis is not in it.
 *
 * After that commit nothing may throw. The password is set, or the factors are
 * gone, and the audited entry saying so is written: a throw at that point would
 * print a failure for work that succeeded and send the operator to run the
 * command again. The shared password ladder is the one thing that needs
 * `OTS_PSEUDONYM_KEY`, so it is the one thing skipped when the key is unusable —
 * which in `local` and `testing` is a state a developer can really be in, because
 * the boot refusal is relaxed there.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
});

/**
 * Take the derivation key away, as an installation that never set one has it.
 */
function t18ForgetTheKey(): void
{
    config([AddressPseudonym::CONFIG_KEY => null]);

    // The pseudonym reads the key per call, so nothing has to be rebuilt; the
    // guard is forgotten anyway, so that a test cannot pass on a cached one.
    app()->forgetInstance(AddressPseudonym::class);
    app()->forgetInstance(LoginGuard::class);
    app()->forgetInstance(SetIdentityPassword::class);
    app()->forgetInstance(ResetIdentityFactors::class);
}

/**
 * Whether a ladder key exists in Redis.
 */
function t18LadderExists(string $suffix): bool
{
    $keys = app(AttemptCounter::class)->fullKeys($suffix);

    $prefix = (string) config('database.redis.options.prefix');

    $answer = Redis::connection(MigrationLock::CONNECTION)
        ->command('exists', [substr($keys['count'], strlen($prefix))]);

    return $answer === 1;
}

it('sets a password and clears what it can with no derivation key', function (): void {
    [$identity] = $this->totpSignedIn('nokeypassword');

    $identityId = (int) $identity->id;

    // Something on every ladder this account has, and one remembered browser from
    // the sign-in above.
    app(LoginGuard::class)->chargeFactor($identityId);
    app(LoginGuard::class)->chargeEnrolment($identityId);

    expect(t18LadderExists(AttemptCounter::SCOPE_FACTOR.$identityId))->toBeTrue()
        ->and(t18LadderExists(AttemptCounter::SCOPE_ENROLMENT.$identityId))->toBeTrue()
        ->and(KnownBrowser::query()->where('identity_id', $identityId)->count())->toBe(1);

    t18ForgetTheKey();

    // The command's work, which must succeed.
    $set = app(SetIdentityPassword::class)->set($identityId, 'a different long password');

    expect($set->id)->toBe($identity->id)
        ->and(Identity::query()->where('id', $identityId)->value('password'))->not->toBeNull();

    // And everything that needs no key is cleared.
    expect(t18LadderExists(AttemptCounter::SCOPE_FACTOR.$identityId))->toBeFalse()
        ->and(t18LadderExists(AttemptCounter::SCOPE_ENROLMENT.$identityId))->toBeFalse()
        ->and(KnownBrowser::query()->where('identity_id', $identityId)->count())->toBe(0);
});

it('resets the factors and clears what it can with no derivation key', function (): void {
    [$identity] = $this->totpSignedIn('nokeyreset');

    $identityId = (int) $identity->id;

    app(LoginGuard::class)->chargeFactor($identityId);

    expect(t18LadderExists(AttemptCounter::SCOPE_FACTOR.$identityId))->toBeTrue()
        ->and(TotpFactor::query()->where('identity_id', $identityId)->count())->toBe(1);

    t18ForgetTheKey();

    $counts = app(ResetIdentityFactors::class)->reset($identityId, 'lost the phone');

    expect($counts['totp'])->toBe(1)
        ->and(TotpFactor::query()->where('identity_id', $identityId)->count())->toBe(0)
        // The password is taken away, which is the command's point.
        ->and(Identity::query()->where('id', $identityId)->value('password'))->toBeNull();

    expect(t18LadderExists(AttemptCounter::SCOPE_FACTOR.$identityId))->toBeFalse()
        ->and(KnownBrowser::query()->where('identity_id', $identityId)->count())->toBe(0);
});

it('clears the shared ladder too when the key is there', function (): void {
    // The other half, so that the two tests above are read as "the key was
    // missing" rather than as "the shared ladder is never cleared".
    $identity = $this->totpIdentity('withkey');

    $identityId = (int) $identity->id;

    foreach (range(1, 6) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'withkey@example.invalid',
            'password' => 'not the password',
        ]);
    }

    $shared = AttemptCounter::SCOPE_PASSWORD.app(AddressPseudonym::class)->for('withkey@example.invalid');

    expect(t18LadderExists($shared))->toBeTrue();

    app(SetIdentityPassword::class)->set($identityId, 'a different long password');

    expect(t18LadderExists($shared))->toBeFalse();
});

it('says in the log what it could not clear, naming the setting and not the value', function (): void {
    $identity = $this->totpIdentity('nokeylog');

    $path = (string) tempnam(sys_get_temp_dir(), 'ots-t18-nokey-');

    config([
        'logging.default' => 't18nokey',
        'logging.channels.t18nokey' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'],
    ]);

    app()->forgetInstance('log');

    try {
        t18ForgetTheKey();

        app(SetIdentityPassword::class)->set((int) $identity->id, 'a different long password');

        $log = (string) file_get_contents($path);

        expect($log)->toContain(AddressPseudonym::ENV_KEY)
            // It says the command succeeded, so an operator reading the log does
            // not run it again.
            ->and($log)->toContain('succeeded')
            ->and($log)->not->toContain('nokeylog')
            ->and($log)->not->toContain('example.invalid');
    } finally {
        @unlink($path);
    }
});
