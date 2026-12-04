<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * The subdomains a tenant may not have (Phase 1 deliverable 3, task T4).
 *
 * Approved by Max as part of task T4.
 *
 * Why a list at all. Tenant subdomains live under one central domain with one
 * wildcard certificate (decision 0002), so a tenant holding `auth` would shadow
 * the central sign-in host (Phase 2 deliverable 3), one holding `my` or
 * `portal` would shadow the patient portal (Phase 9 deliverable 7), one holding
 * `mail` or `ns1` would break mail delivery or name service for every other
 * tenant, and one holding `static` or `cdn` would serve script from a host the
 * platform's own pages are liable to trust. These are isolation and phishing
 * problems, not naming taste.
 *
 * The list is code, not data. No migration is involved, so a later phase adds
 * an entry by editing this class, with no released migration touched
 * (AGENTS.md rule 23) and no risk that one deployment's database holds a
 * shorter list than another's. Removing an entry is the change that needs an
 * argument in review, because a name already in use by a tenant cannot be
 * reclaimed later without renaming that tenant's every URL.
 *
 * Every entry is itself a valid subdomain under SubdomainRules, which a test
 * proves: a reserved name that could never be typed anyway is dead weight that
 * hides a real gap.
 *
 * `demo` and `clinic-two` are deliberately absent. The local development guide
 * in skeleton/README.md uses them as real tenants.
 *
 * Internal (decision 0014 section 3). Callers go through the ChecksSubdomain
 * contract.
 */
final class ReservedSubdomains
{
    /**
     * Platform and product hosts: the names OTS itself serves, or is going to.
     *
     * @var list<string>
     */
    private const array PLATFORM = [
        'www',              // canonical marketing host for the central domain
        'admin',            // platform-admin screens (Phase 5 deliverable 5)
        'administrator',    // reads as the admin host, and as a privileged account name
        'root',             // reads as a privileged account name
        'app',              // conventional name for the central application host
        'auth',             // central sign-in host (Phase 2 deliverable 3)
        'login',            // obvious alias of the sign-in host
        'signin',           // obvious alias of the sign-in host
        'sso',              // single sign-on endpoint, if one is ever added
        'oauth',            // OAuth endpoints, if one is ever added
        'my',               // patient portal (Phase 9 deliverable 7)
        'portal',           // alias of the patient portal
        'patient',          // alias of the patient portal, singular
        'patients',         // alias of the patient portal, plural
        'api',              // the HTTP API host; a tenant here shadows every API route
        'webhook',          // inbound webhook endpoint, singular
        'webhooks',         // inbound webhook endpoint, plural
        'account',          // platform account host, singular
        'accounts',         // platform account host, plural
        'billing',          // platform billing host
        'pay',              // payment host
        'payments',         // payment host, plural
        'invoice',          // invoice host
        'dashboard',        // platform dashboard host
        'console',          // platform console host
        'platform',         // the platform side of the product
        'status',           // service status page
        'support',          // support host
        'help',             // help host
        'docs',             // documentation host
        'blog',             // marketing blog host
        'shop',             // commerce host
        'ots',              // the platform's own short name
        'opentibbstack',    // the platform's own full name
        'core',             // the framework core; confusing as a practice name
        'central',          // the central side of the system, in OTS's own vocabulary
        'landlord',         // the central database's name in OTS's own vocabulary
        'tenant',           // the tenant side, singular; a tenant called `tenant` is a support trap
        'tenants',          // the tenant side, plural
        'test',             // environment host, likely to exist beside production
        'staging',          // environment host
        'dev',              // environment host
        'local',            // environment host
        'localhost',        // reads as the loopback name
        'preview',          // environment host
        'beta',             // environment host
    ];

    /**
     * Mail, name service and certificate conventions. A tenant on one of these
     * breaks delivery, resolution or certificate issuance for the whole domain,
     * or claims a role name people are told to trust (RFC 2142).
     *
     * @var list<string>
     */
    private const array MAIL_AND_DNS = [
        'mail',             // mail service host
        'webmail',          // webmail host
        'smtp',             // outbound mail host
        'imap',             // mailbox access host
        'pop',              // mailbox access host
        'pop3',             // mailbox access host
        'mx',               // conventional MX target
        'mx1',              // conventional MX target
        'mx2',              // conventional MX target
        'ns',               // name-server host
        'ns1',              // name-server host
        'ns2',              // name-server host
        'ns3',              // name-server host
        'ns4',              // name-server host
        'dns',              // name-service host
        'autodiscover',     // mail-client auto-configuration host Outlook probes
        'autoconfig',       // mail-client auto-configuration host Thunderbird probes
        'wpad',             // proxy auto-discovery host; a tenant here could serve a proxy config
        'mta-sts',          // MTA-STS policy host for mail transport security
        'dmarc',            // mail-authentication reporting host
        'dkim',             // mail-signing key host
        'spf',              // mail-authentication policy host
        'acme',             // certificate issuance host; the wildcard certificate renews through one
        'pki',              // certificate infrastructure host
        'ocsp',             // certificate revocation responder
        'crl',              // certificate revocation list host
        'ftp',              // file-transfer host
        'sftp',             // file-transfer host
        'ssh',              // shell access host
        'vpn',              // network access host
        'proxy',            // network access host
        'gateway',          // network access host
        'relay',            // mail or network relay host
        'postmaster',       // RFC 2142 role name; must not be claimable as a host
        'webmaster',        // RFC 2142 role name
        'hostmaster',       // RFC 2142 role name
        'abuse',            // RFC 2142 role name, the one people report phishing to
    ];

    /**
     * Static and asset hosts. A tenant here could serve script and styles from
     * a host the platform's own pages are liable to trust.
     *
     * @var list<string>
     */
    private const array ASSETS = [
        'static',           // asset host
        'assets',           // asset host
        'cdn',              // asset host
        'img',              // per-type asset host
        'images',           // per-type asset host
        'media',            // per-type asset host
        'fonts',            // per-type asset host
        'js',               // per-type asset host
        'css',              // per-type asset host
        'files',            // file-delivery host (Phase 7)
        'uploads',          // file-delivery host
        'download',         // file-delivery host
        'downloads',        // file-delivery host
    ];

    /**
     * Infrastructure and operations hosts. None of these is ever a medical
     * practice, and several read as privileged.
     *
     * @var list<string>
     */
    private const array INFRASTRUCTURE = [
        'db',               // data-tier host
        'database',         // data-tier host
        'mysql',            // data-tier host
        'redis',            // cache and queue host (Phase 1 deliverable, task T8)
        'backup',           // backup host
        'backups',          // backup host
        'queue',            // background-processing host
        'jobs',             // background-processing host
        'worker',           // background-processing host
        'cron',             // scheduled-task host
        'logs',             // observability host
        'metrics',          // observability host
        'grafana',          // observability host
        'prometheus',       // observability host
        'kibana',           // observability host
        'git',              // source host
        'ci',               // build host
        'build',            // build host
        'registry',         // artefact host
        'internal',         // reads as a host nobody outside should reach
        'intranet',         // reads as a host nobody outside should reach
        'private',          // reads as a host nobody outside should reach
        'vault',            // reads as the key store; see decision 0005
        'keys',             // reads as the key store
        'secure',           // reads as a platform-operated host
        'security',         // reads as a platform-operated host
    ];

    /**
     * Words a credential-phishing host is built from. A practice has no use for
     * one, and a tenant holding one gets a host under the platform's own
     * wildcard certificate that reads as an instruction from the platform.
     *
     * @var list<string>
     */
    private const array PHISHING_PRONE = [
        'verify',           // classic credential-phishing hostname
        'confirm',          // classic credential-phishing hostname
        'update',           // classic credential-phishing hostname
        'reset',            // reads as a password-reset host
        'password',         // reads as a password host
        'bank',             // reads as a payment-details host
    ];

    /**
     * Every reserved subdomain, sorted and deduplicated.
     *
     * Sorted so that a diff on this file is readable and so that a name added
     * to two groups shows up as one entry rather than two.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $names = array_merge(
            self::PLATFORM,
            self::MAIL_AND_DNS,
            self::ASSETS,
            self::INFRASTRUCTURE,
            self::PHISHING_PRONE,
        );

        $names = array_values(array_unique($names));

        sort($names);

        return $names;
    }
}
