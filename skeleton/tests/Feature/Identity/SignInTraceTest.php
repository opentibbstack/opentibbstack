<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\SensitiveProbe;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * No part of a password, and no address, reaches the log when a sign-in fails
 * (MASTERPLAN Phase 2 deliverable 14, `AGENTS.md` rule 11, task T18).
 *
 * PHP builds an exception's stack trace with the **arguments** of every frame,
 * truncating a string at fifteen characters, unless `zend.exception_ignore_args`
 * is on. That setting is on in the shipped production `php.ini` and in nothing
 * else — not in PHP itself, not on a developer machine, not in every container
 * image — so with it off, one reported exception from below
 * `VerifiesCredentials::verify()` would write the typed address and the first
 * fifteen characters of the password into the application log.
 *
 * A second setting, `zend.exception_string_param_max_len`, decides how much of a
 * string a trace keeps. It is 15 in PHP itself and 0 in the shipped production
 * `php.ini`, which CI runs with, so both are set here and both are put back.
 *
 * `#[SensitiveParameter]` is what closes that, whatever the setting says, and
 * `tests/Architecture/SensitiveParameterTest.php` is what keeps the attribute on.
 * This file is the other half: it turns the setting **off**, makes the one thing
 * that fails an accepted password fail, and reads the log.
 *
 * The audit failure is the case worth proving because it is the one path where a
 * correct password reaches a reported exception: `AGENTS.md` rule 18 puts a login
 * in the list of actions that write an entry, so a login that cannot be recorded
 * did not happen, and the exception says so (task T9, `SignInUnavailable`).
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs. The password below is a committed fixture and is a
 * credential for nothing.
 */

uses(RollsBackLandlordRows::class, StampsSessions::class, TotpFixtures::class);

/**
 * A password long enough that its first fifteen characters are distinctive, so
 * that finding *part* of it in a log is an assertion and not a coincidence.
 */
const T18_TRACED_PASSWORD = 'quintessential-badger-parade';

beforeEach(function (): void {
    $this->traceSetting = ini_get('zend.exception_ignore_args');

    $this->traceLength = ini_get('zend.exception_string_param_max_len');

    $this->traceArgsAvailable = ini_set('zend.exception_ignore_args', '0') !== false
        && ini_set('zend.exception_string_param_max_len', '15') !== false;
});

afterEach(function (): void {
    if (is_string($this->traceSetting)) {
        ini_set('zend.exception_ignore_args', $this->traceSetting);
    }

    if (is_string($this->traceLength)) {
        ini_set('zend.exception_string_param_max_len', $this->traceLength);
    }
});

it('can turn argument capture on, or says plainly that it cannot', function (): void {
    // Both settings are PHP_INI_ALL, so this is expected to work and the whole
    // file depends on it. It is asserted rather than assumed: if a build ever
    // makes one PHP_INI_SYSTEM, the tests below would silently stop proving
    // anything, and this is the one that says so.
    expect($this->traceArgsAvailable)->toBeTrue(
        'The two zend.exception_ settings could not be changed at run time on this build, so the stack-trace '
        .'assertions below cannot prove what they claim. The attribute is still enforced by '
        .'tests/Architecture/SensitiveParameterTest.php, which needs no ini setting. Set '
        .'zend.exception_ignore_args=0 and zend.exception_string_param_max_len=15 in the suite php.ini '
        .'and run this again, or read that test as the '
        .'remaining proof.',
    );
});

it('puts an unmarked argument in a trace, and keeps a marked one out', function (): void {
    // The control. Without it the assertions below would pass on a machine where
    // argument capture is off, having proved nothing about the attribute.
    expect(SensitiveProbe::traceUnmarked(T18_TRACED_PASSWORD))
        ->toContain(substr(T18_TRACED_PASSWORD, 0, 15));

    expect(SensitiveProbe::traceMarked(T18_TRACED_PASSWORD))
        ->not->toContain(substr(T18_TRACED_PASSWORD, 0, 10))
        ->and(SensitiveProbe::traceMarked(T18_TRACED_PASSWORD))
        ->toContain('SensitiveParameterValue');
});

it('writes neither the address nor any part of the password when the audit write fails', function (): void {
    $this->totpIdentity('traced');

    // A distinctive password, set the way an operator sets one, so that finding
    // part of it in a log would be an assertion rather than a coincidence.
    app(SetIdentityPassword::class)->set(
        (int) Identity::query()->where('email', 'traced@example.invalid')->value('id'),
        T18_TRACED_PASSWORD,
    );

    $path = (string) tempnam(sys_get_temp_dir(), 'ots-t18-trace-');

    config([
        'logging.default' => 't18trace',
        'logging.channels.t18trace' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'],
    ]);

    app()->forgetInstance('log');

    // The one thing allowed to fail an accepted password. The exception it throws
    // is reported, and its trace runs through `verify()`.
    $this->app->bind(WritesAudit::class, fn (): WritesAudit => new class implements WritesAudit
    {
        public function write(
            string $action,
            string $subjectType,
            ?string $subjectId = null,
            ?int $tenantId = null,
            ?string $reason = null,
            array $context = [],
        ): void {
            throw new RuntimeException('no audit log');
        }
    });

    foreach ([VerifiesCredentials::class, VerifyCredentials::class] as $singleton) {
        app()->forgetInstance($singleton);
    }

    try {
        $this->post('http://ots.test/sign-in', [
            'email' => 'traced@example.invalid',
            'password' => T18_TRACED_PASSWORD,
        ])->assertStatus(503)->assertSee(SignInUnavailable::MESSAGE);

        $log = (string) file_get_contents($path);

        // The log really did get the failure, or the assertions below would be
        // about an empty file.
        expect($log)->toContain('no audit log');

        // And it got none of the credential. Fifteen characters is what PHP would
        // have written; ten is asserted so that a shorter truncation in a future
        // PHP is caught too.
        expect($log)->not->toContain(substr(T18_TRACED_PASSWORD, 0, 10))
            ->and($log)->not->toContain('traced@example.invalid')
            ->and($log)->not->toContain('traced@example.')
            // The folded address is what reaches `identityFor()` and the
            // derivation, so the local part alone is checked as well.
            ->and($log)->not->toContain('traced@')
            // And the frames that carry them are in the trace, marked.
            ->and($log)->toContain('SensitiveParameterValue');
    } finally {
        @unlink($path);
    }
});
