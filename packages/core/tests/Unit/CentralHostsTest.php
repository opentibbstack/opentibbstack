<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\ReservedSubdomains;
use OpenTibbStack\Core\Tenancy\SubdomainRules;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The hosts that serve the central side of the platform (Phase 2 task T8).
 *
 * Three things are pinned here. First, which configured lists are accepted at
 * all: this list decides which hosts hold no tenant, so a sloppy one is a boot
 * failure rather than a surprise at request time. Second, that no accepted entry
 * can also be a tenant, which is the half of the host rule that a precedence
 * check in the middleware cannot prove on its own. Third, the canonical entry,
 * which task T13 reads for the passkey relying-party ID and which every
 * generated URL sits on.
 */

/**
 * The tenant domain space used throughout, matching the local development
 * guide.
 */
function t8Domain(): CentralDomain
{
    return CentralDomain::fromConfigValue('ots.test');
}

/**
 * The list as configured, against that domain.
 */
function t8Hosts(mixed $value): CentralHosts
{
    return CentralHosts::fromConfigValue($value, t8Domain());
}

it('uses the tenant domain space alone when the list is unset', function (): void {
    // The shipped default and every environment today, so task T8 changes no
    // existing deployment.
    $hosts = t8Hosts(null);

    expect($hosts->all())->toBe(['ots.test'])
        ->and($hosts->canonical())->toBe('ots.test')
        ->and($hosts->includes('ots.test'))->toBeTrue();
});

it('accepts one host', function (): void {
    expect(t8Hosts('ots.test')->all())->toBe(['ots.test']);
});

it('accepts several hosts and keeps the configured order', function (): void {
    $hosts = t8Hosts('auth.ots.test,ots.test,my.ots.test');

    expect($hosts->all())->toBe(['auth.ots.test', 'ots.test', 'my.ots.test']);
});

it('takes the canonical host from the first entry', function (): void {
    // One value, visible in configuration, rather than a fourth environment
    // variable that has to agree with the list.
    expect(t8Hosts('auth.ots.test,ots.test')->canonical())->toBe('auth.ots.test')
        ->and(t8Hosts('ots.test,auth.ots.test')->canonical())->toBe('ots.test');
});

it('refuses a value that is not a string', function (mixed $value): void {
    t8Hosts($value);
})->with([
    'an integer' => 1,
    'an array' => [['ots.test']],
    'a boolean' => true,
])->throws(RuntimeException::class, CentralHosts::ENV_KEY);

it('refuses an empty list rather than reading it as the default', function (string $value): void {
    // "Unset" and "set to nothing" are different statements and only one of them
    // is a request for the default.
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, 'it is empty');
})->with([
    'empty string' => '',
    'one separator' => ',',
    'several separators' => ',,,',
]);

it('refuses an entry that is not a normalised host', function (string $value): void {
    // Each of these would be repaired by hostFromHeader(), so none of them is
    // the string the Host header is compared against. Nothing in this namespace
    // quietly fixes its input.
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, 'it is not a normalised host');
})->with([
    'uppercase' => 'OTS.TEST',
    'one uppercase character' => 'auth.Ots.test',
    'port' => 'auth.ots.test:8443',
    'trailing dot' => 'auth.ots.test.',
    'trailing dot and a port' => 'auth.ots.test.:443',
    'a second entry with a port' => 'ots.test,auth.ots.test:8443',
]);

it('names the space when an entry is padded', function (string $value): void {
    // The mistake an operator actually makes. hostFromHeader() does not trim, so
    // the padded entry survives the normalisation check and is named by the
    // domain rules underneath it.
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, 'it holds whitespace');
})->with([
    'a space after the comma' => 'ots.test, auth.ots.test',
    'a space before the comma' => 'ots.test ,auth.ots.test',
    'a padded single entry' => ' ots.test',
    'a tab' => "ots.test,\tauth.ots.test",
    'a newline' => "ots.test,auth.ots.test\n",
]);

it('refuses an entry that is not a host', function (string $value, string $reason): void {
    // The same rules the central domain itself passes, reported inside a message
    // that names which entry failed.
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, $reason);
})->with([
    'scheme' => ['https://ots.test', 'it is not a host'],
    'path' => ['ots.test/', 'it is not a host'],
    'userinfo' => ['user@ots.test', 'it is not a host'],
    'underscore' => ['ots_test.test', 'it is not a host'],
    'ipv6 literal' => ['[::1]', 'it is not a host'],
    'leading dot' => ['.ots.test', 'it starts or ends with a dot'],
    'empty label' => ['ots..test', 'it holds an empty label'],
    'single label' => ['localhost', 'it is a single label'],
    'ipv4 address' => ['127.0.0.1', 'its last label is all digits'],
    'label with a leading hyphen' => ['-auth.ots.test', 'one of its labels starts or ends with a hyphen'],
    'an empty entry beside a real one' => ['ots.test,', 'it is not set'],
]);

it('names which entry is wrong', function (): void {
    // An operator with four hosts configured needs to know which one, and the
    // index is the only thing that says so without echoing the whole list.
    expect(static fn (): CentralHosts => t8Hosts('ots.test,auth.ots.test,localhost'))
        ->toThrow(RuntimeException::class, 'entry [2]');
});

it('refuses a repeated host', function (string $value): void {
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, 'it repeats a host already listed');
})->with([
    'the same entry twice' => 'ots.test,ots.test',
    'not adjacent' => 'ots.test,auth.ots.test,ots.test',
]);

it('refuses a second spelling of a listed host before it can become a duplicate', function (string $value): void {
    // Case, a port and a trailing dot are each refused as not normalised, so
    // they never reach the duplicate check. That is what makes a duplicate an
    // exact string duplicate rather than a comparison with a normaliser in it.
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, 'it is not a normalised host');
})->with([
    'case variant' => 'ots.test,OTS.TEST',
    'port variant' => 'ots.test,ots.test:443',
    'trailing dot variant' => 'ots.test,ots.test.',
]);

it('accepts a host under the tenant domain space when its label is reserved', function (string $label): void {
    // Every host Phase 2 and Phase 9 actually need. A reserved label is never
    // issued to a tenant, so these cannot collide with a practice.
    expect(t8Hosts($label.'.ots.test')->all())->toBe([$label.'.ots.test'])
        ->and(ReservedSubdomains::all())->toContain($label);
})->with(['auth', 'login', 'signin', 'my', 'portal', 'api', 'admin', 'app']);

it('refuses a host under the tenant domain space whose label is not reserved', function (string $label): void {
    // A practice could already hold it, or be given it tomorrow, and then the
    // gate's two branches would disagree about who the request belongs to.
    expect(static fn (): CentralHosts => t8Hosts($label.'.ots.test'))
        ->toThrow(RuntimeException::class, 'is not reserved');
})->with([
    'a plausible second sign-in host' => 'login2',
    'a name a practice might hold' => 'demo',
    'the other local development tenant' => 'clinic-two',
]);

it('names the reserved list in that refusal', function (): void {
    // The operator's next step is a one-line change to that class, so the
    // message says which one.
    expect(static fn (): CentralHosts => t8Hosts('login2.ots.test'))
        ->toThrow(RuntimeException::class, ReservedSubdomains::class);
});

it('accepts the tenant domain space itself', function (): void {
    // Today's configuration. No label sits below it, so it holds no tenant.
    expect(t8Hosts('ots.test')->all())->toBe(['ots.test'])
        ->and(t8Domain()->labelFor('ots.test'))->toBeNull();
});

it('accepts a host several labels below the tenant domain space', function (): void {
    // No reserved-label rule applies, because no tenant can ever hold it: the
    // candidate carries a dot and the checker refuses it.
    expect(t8Hosts('a.b.ots.test')->all())->toBe(['a.b.ots.test'])
        ->and(t8Domain()->labelFor('a.b.ots.test'))->toBe('a.b')
        ->and((new SubdomainRules)->refusalFor('a.b'))->toBe(SubdomainRefusal::IllegalCharacter);
});

it('accepts a host outside the tenant domain space', function (string $host): void {
    expect(t8Hosts($host)->all())->toBe([$host])
        ->and(t8Domain()->labelFor($host))->toBeNull()
        ->and(t8Domain()->isCentralHost($host))->toBeFalse();
})->with([
    'another domain' => 'opentibbstack.com',
    'a host under another domain' => 'auth.opentibbstack.com',
    'a domain the central one is a prefix of' => 'ots.test.example.com',
]);

it('includes every host it was given and nothing else', function (): void {
    $hosts = t8Hosts('ots.test,auth.ots.test');

    expect($hosts->includes('ots.test'))->toBeTrue()
        ->and($hosts->includes('auth.ots.test'))->toBeTrue()
        ->and($hosts->includes('demo.ots.test'))->toBeFalse()
        ->and($hosts->includes('www.ots.test'))->toBeFalse()
        ->and($hosts->includes('auth.ots.test.evil.test'))->toBeFalse()
        ->and($hosts->includes('evil.test'))->toBeFalse()
        ->and($hosts->includes(''))->toBeFalse()
        // A padded or unnormalised host cannot match, because the gate hands it
        // a host that has been through hostFromHeader() and the list holds only
        // strings that method returns unchanged.
        ->and($hosts->includes(' ots.test'))->toBeFalse()
        ->and($hosts->includes('OTS.TEST'))->toBeFalse();
});

it('holds only hosts a Host header can be compared against', function (): void {
    // The round trip that keeps configuration and the header comparison in step:
    // every accepted entry is a string hostFromHeader() returns unchanged, so
    // includes() needs no normaliser of its own.
    foreach (t8Hosts('auth.ots.test,ots.test,a.b.ots.test,opentibbstack.com')->all() as $host) {
        expect(CentralDomain::hostFromHeader($host))->toBe($host);
    }
});

it('builds trusted-host patterns from the list', function (): void {
    // One wildcard over the tenant domain space, which covers the domain and
    // every host under it, plus one anchored pattern per central host outside
    // it.
    expect(t8Hosts(null)->trustedHostPatterns())->toBe(['^(.+\.)?ots\.test$'])
        ->and(t8Hosts('ots.test,auth.ots.test')->trustedHostPatterns())->toBe(['^(.+\.)?ots\.test$'])
        ->and(t8Hosts('ots.test,auth.ots.test,a.b.ots.test')->trustedHostPatterns())->toBe(['^(.+\.)?ots\.test$'])
        ->and(t8Hosts('auth.opentibbstack.com,ots.test')->trustedHostPatterns())->toBe([
            '^(.+\.)?ots\.test$',
            '^auth\.opentibbstack\.com$',
        ]);
});

it('matches each of its hosts with the patterns it builds, and no tenant-looking impostor', function (): void {
    $hosts = t8Hosts('ots.test,auth.ots.test,auth.opentibbstack.com');
    $patterns = $hosts->trustedHostPatterns();

    $matches = static function (string $host) use ($patterns): bool {
        foreach ($patterns as $pattern) {
            if (preg_match('{'.$pattern.'}i', $host) === 1) {
                return true;
            }
        }

        return false;
    };

    foreach ($hosts->all() as $host) {
        expect($matches($host))->toBeTrue();
    }

    expect($matches('demo.ots.test'))->toBeTrue()
        // Trusted hosts are not the host rule: a tenant host is trusted for URL
        // generation and refused or resolved by the gate, which is a different
        // question. What must not match is a host that only looks like one.
        ->and($matches('ots.test.evil.test'))->toBeFalse()
        ->and($matches('auth.opentibbstack.com.evil.test'))->toBeFalse()
        ->and($matches('xots.test'))->toBeFalse();
});

it('names the environment variable in every refusal, not the file it looked in', function (mixed $value): void {
    // An operator reading a boot failure needs to know what to set.
    expect(static fn (): CentralHosts => t8Hosts($value))
        ->toThrow(RuntimeException::class, CentralHosts::ENV_KEY);
})->with([
    'not a string' => 1,
    'empty' => '',
    'not normalised' => 'OTS.TEST',
    'not a host' => 'localhost',
    'repeated' => 'ots.test,ots.test',
    'not reserved' => 'demo.ots.test',
]);

it('says nothing but what configuration holds', function (mixed $value): void {
    // A boot failure is operator-facing and must never carry a practice name
    // (decision 0015). It cannot: nothing here reads the database, and the only
    // value echoed is the operator's own configuration. The tenant domain space
    // appears because the operator set it.
    $message = '';

    try {
        t8Hosts($value);
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->not->toBe('')
        ->and($message)->not->toContain('Practice');
})->with([
    'not a host' => 'localhost',
    'not reserved' => 'demo.ots.test',
    'repeated' => 'ots.test,ots.test',
]);
