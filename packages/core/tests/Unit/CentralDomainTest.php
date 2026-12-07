<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\SubdomainRules;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The central domain the tenant subdomains sit under (Phase 1 deliverable 2,
 * task T5).
 *
 * Two things are pinned here. First, which configured values are accepted at
 * all: this value decides which hosts may hold a tenant, so a sloppy one is a
 * boot failure rather than a surprise at request time. Second, how a Host
 * header becomes either "the central host", "this label" or "nothing", which is
 * the whole of the host rule the application enforces on every route.
 */

/**
 * The domain used throughout, matching the local development guide.
 */
function centralDomain(): CentralDomain
{
    return CentralDomain::fromConfigValue('ots.test');
}

it('accepts a bare lowercase domain', function (string $value): void {
    expect(CentralDomain::fromConfigValue($value)->domain)->toBe($value);
})->with([
    'two labels' => 'ots.test',
    'three labels' => 'app.opentibbstack.com',
    'hyphenated label' => 'open-tibb-stack.test',
    'digits in a label' => 'ots2.test',
    'long tld' => 'opentibbstack.clinic',
]);

it('refuses a value that is not a domain tenant subdomains can sit under', function (mixed $value): void {
    CentralDomain::fromConfigValue($value);
})->with([
    'not set' => null,
    'empty' => '',
    'not a string' => 1,
    'array' => [['ots.test']],
    'leading space' => ' ots.test',
    'trailing space' => 'ots.test ',
    'inner space' => 'ots test',
    'newline' => "ots.test\n",
    'uppercase' => 'OTS.test',
    'scheme' => 'http://ots.test',
    'port' => 'ots.test:8080',
    'path' => 'ots.test/',
    'userinfo' => 'user@ots.test',
    'underscore' => 'ots_test.test',
    'ipv6 literal' => '[::1]',
    'leading dot' => '.ots.test',
    'trailing dot' => 'ots.test.',
    'empty label' => 'ots..test',
    'single label' => 'localhost',
    'ipv4 address' => '127.0.0.1',
    'all-digit tld' => 'ots.123',
    'label with a leading hyphen' => '-ots.test',
    'label with a trailing hyphen' => 'ots-.test',
])->throws(RuntimeException::class);

it('refuses a label longer than a dns label', function (): void {
    CentralDomain::fromConfigValue(str_repeat('a', 64).'.test');
})->throws(RuntimeException::class, 'longer than 63 characters');

it('refuses a domain longer than a domain name may be', function (): void {
    // 25 labels of ten characters, which is 274 bytes with the dots.
    CentralDomain::fromConfigValue(implode('.', array_fill(0, 25, str_repeat('a', 10))));
})->throws(RuntimeException::class, 'longer than 253 characters');

it('names the environment variable in the refusal, not the file it looked in', function (): void {
    // An operator reading a boot failure needs to know what to set.
    expect(static fn (): CentralDomain => CentralDomain::fromConfigValue(null))
        ->toThrow(RuntimeException::class, CentralDomain::ENV_KEY);
});

it('lowercases a host and strips a port and one trailing dot', function (string $header, string $expected): void {
    expect(CentralDomain::hostFromHeader($header))->toBe($expected);
})->with([
    'plain' => ['demo.ots.test', 'demo.ots.test'],
    'mixed case' => ['DEMO.Ots.TEST', 'demo.ots.test'],
    'port' => ['demo.ots.test:8080', 'demo.ots.test'],
    'fqdn' => ['demo.ots.test.', 'demo.ots.test'],
    'fqdn with a port' => ['demo.ots.test.:443', 'demo.ots.test'],
    'one trailing dot only' => ['demo.ots.test..', 'demo.ots.test.'],
    'empty' => ['', ''],
    'ipv6 literal with a port' => ['[::1]:80', '[::1]'],
]);

it('does not trim a host', function (): void {
    // Whitespace in a Host header is not a host that needs repairing, which is
    // the same discipline SubdomainRules applies to a candidate subdomain. The
    // padding stays on the label and the checker refuses it as whitespace, so
    // the padded host reaches no query and no tenant.
    expect(CentralDomain::hostFromHeader(' demo.ots.test'))->toBe(' demo.ots.test')
        ->and(centralDomain()->labelFor(' demo.ots.test'))->toBe(' demo')
        ->and((new SubdomainRules)->refusalFor(' demo'))->toBe(SubdomainRefusal::Whitespace);
});

it('knows the central host itself', function (): void {
    expect(centralDomain()->isCentralHost('ots.test'))->toBeTrue()
        ->and(centralDomain()->labelFor('ots.test'))->toBeNull();
});

it('does not mistake another host for the central one', function (string $host): void {
    expect(centralDomain()->isCentralHost($host))->toBeFalse();
})->with([
    'subdomain' => 'demo.ots.test',
    'suffix without the dot' => 'notots.test',
    'longer host' => 'ots.test.evil.test',
    'empty' => '',
]);

it('reads the one label below the central domain', function (string $host, string $expected): void {
    expect(centralDomain()->labelFor($host))->toBe($expected);
})->with([
    'tenant' => ['demo.ots.test', 'demo'],
    'hyphenated tenant' => ['clinic-two.ots.test', 'clinic-two'],
    'reserved name' => ['www.ots.test', 'www'],
    'malformed label' => ['-demo.ots.test', '-demo'],
    'punycode label' => ['xn--80ak6aa92e.ots.test', 'xn--80ak6aa92e'],
    'several labels come back as one candidate' => ['a.b.ots.test', 'a.b'],
]);

it('reads no label from a host that holds none', function (string $host): void {
    expect(centralDomain()->labelFor($host))->toBeNull();
})->with([
    'the central host' => 'ots.test',
    'empty host' => '',
    'empty label' => '.ots.test',
    'outside the central domain' => 'demo.evil.test',
    'central domain as a prefix' => 'demo.ots.test.evil.test',
    'suffix without a dot boundary' => 'xots.test',
    'suffix without a dot boundary, longer' => 'notots.test',
    'ipv4 address' => '127.0.0.1',
    'ipv6 literal' => '[::1]',
    'unrelated host' => 'localhost',
]);

it('never repairs the label it reads', function (): void {
    // The checker is the only place that decides what a legal label is, so
    // this class hands back exactly what sat below the domain. A candidate
    // with a dot in it is refused by the checker as an illegal character, not
    // split further here.
    expect(centralDomain()->labelFor('A.B.ots.test'))->toBe('A.B')
        ->and(centralDomain()->labelFor('demo-.ots.test'))->toBe('demo-');
});
