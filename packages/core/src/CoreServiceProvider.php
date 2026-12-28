<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core;

use Carbon\CarbonImmutable;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\PermissionCatalogue;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Access\RefuseUndeclaredRoutes;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Access\RouteDeclarations;
use OpenTibbStack\Core\Access\TenantKey;
use OpenTibbStack\Core\Access\TenantMembership;
use OpenTibbStack\Core\Access\TenantPermissions;
use OpenTibbStack\Core\Audit\ActingIdentity;
use OpenTibbStack\Core\Audit\ActorResolver;
use OpenTibbStack\Core\Audit\AuditLog;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Console\AddIdentityMembershipCommand;
use OpenTibbStack\Core\Console\BlockedLaravelDatabaseCommand;
use OpenTibbStack\Core\Console\CreateIdentityCommand;
use OpenTibbStack\Core\Console\CreateTenantCommand;
use OpenTibbStack\Core\Console\MakeMigrationCommand;
use OpenTibbStack\Core\Console\MigrateLandlordCommand;
use OpenTibbStack\Core\Console\MigrateLandlordRollbackCommand;
use OpenTibbStack\Core\Console\MigrateLandlordStatusCommand;
use OpenTibbStack\Core\Console\MigrateTenantsCommand;
use OpenTibbStack\Core\Console\ResetIdentityFactorsCommand;
use OpenTibbStack\Core\Console\SetIdentityPasswordCommand;
use OpenTibbStack\Core\Console\SetTenantStateCommand;
use OpenTibbStack\Core\Console\TenantOrphansCommand;
use OpenTibbStack\Core\Console\TenantStatusCommand;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Contracts\ReAuthenticates;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\StatementGuard;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\StatementRule;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\CredentialVersion;
use OpenTibbStack\Core\Identity\DummyCredential;
use OpenTibbStack\Core\Identity\EnforceSessionLifetime;
use OpenTibbStack\Core\Identity\EnrolmentQrCode;
use OpenTibbStack\Core\Identity\GeneratesTotpCodes;
use OpenTibbStack\Core\Identity\HandoffAdmission;
use OpenTibbStack\Core\Identity\HandoffLifetime;
use OpenTibbStack\Core\Identity\HandoffSession;
use OpenTibbStack\Core\Identity\HandoffTokens;
use OpenTibbStack\Core\Identity\KnownBrowsers;
use OpenTibbStack\Core\Identity\LoginGuard;
use OpenTibbStack\Core\Identity\LoginLimits;
use OpenTibbStack\Core\Identity\MaySignIn;
use OpenTibbStack\Core\Identity\PasskeyAssertion;
use OpenTibbStack\Core\Identity\PasskeyCeremonies;
use OpenTibbStack\Core\Identity\PasskeyScope;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\ReAuthentication;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\RecoveryCodes;
use OpenTibbStack\Core\Identity\RequirePasskeys;
use OpenTibbStack\Core\Identity\RequireRecentFactor;
use OpenTibbStack\Core\Identity\ResetIdentityFactors;
use OpenTibbStack\Core\Identity\SecondFactorEnrolment;
use OpenTibbStack\Core\Identity\SecondFactorLanding;
use OpenTibbStack\Core\Identity\SessionDeadlines;
use OpenTibbStack\Core\Identity\SessionEnded;
use OpenTibbStack\Core\Identity\SessionLifetime;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\SignableIdentity;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\TenantHandoff;
use OpenTibbStack\Core\Identity\TotpAttempt;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Identity\VerifyTotp;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\HandoffHosts;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use OpenTibbStack\Core\Tenancy\RedisRequirements;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Service provider for the framework core package.
 *
 * Registered through Laravel package discovery, not through the skeleton's
 * bootstrap/providers.php, so an app that pulls in the package gets the core
 * wiring without editing its own bootstrap files.
 *
 * Encryption and the developer layer bind here in later phases. Tenancy
 * has its own provider, registered below, because the tenancy namespace carries
 * its own architecture exemption (decision 0014 section 5) and keeping its
 * wiring in one file keeps that boundary visible.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Core::class, static fn (): Core => new Core);

        $this->app->singleton(StatementPolicy::class, static fn (Application $app): StatementPolicy => new StatementPolicy(
            static fn (): string => $app->environment(),
        ));

        $this->app->singleton(StatementGuard::class);

        $this->registerAuditLog();

        $this->registerPermissions();

        $this->registerAccess();

        $this->registerCredentials();

        $this->app->register(TenancyServiceProvider::class);
    }

    public function boot(): void
    {
        $this->guardStatements();

        $this->refuseUndeclaredRoutes();

        $this->answerAbilities();

        $this->assertPasskeysAreUsable();

        if ($this->app->runningInConsole()) {
            $this->registerCommands();
        }
    }

    /**
     * Bind the central audit log (AGENTS.md rules 18 to 20, task T-A2).
     *
     * One singleton, reached through the WritesAudit contract so that an
     * application can replace it, and bound by its own class name as well
     * because the tolerant write that ots:migrate-landlord needs is not on the
     * contract (see AuditLog).
     *
     * Four things are resolved here rather than by a caller, because a caller
     * that could choose them could get them wrong (AGENTS.md rule 17): the
     * operating-system account behind a console command, whether this process
     * is a console one at all, who is signed in, and the address a request came
     * from. The IP is read inside the closure, per entry, so one singleton
     * serves every request in a long-running worker.
     *
     * ## The signed-in id, and why it is a closure over SignInSession
     *
     * Reading it means asking Laravel's guard, and decision 0022 section 1 lets
     * exactly one class do that. So this closure names
     * {@see SignInSession} and not the guard, the `auth()` helper or the `auth`
     * binding — naming any of those here would put this provider in the scan
     * `skeleton/tests/Architecture/GuardCallBoundaryTest.php` runs and turn the
     * one-file allow-list into a two-file one.
     *
     * It is also what keeps the three singletons from forming a construction
     * cycle. `AuditLog` holds `ActorResolver`, `ActorResolver` would otherwise
     * hold `SignInSession`, and `SignInSession` holds `WritesAudit`, which is
     * `AuditLog`. The closure is invoked at write time and never while anything
     * is being constructed, so whichever of the two is resolved first finishes
     * building before the other is asked for:
     *
     *  - resolve `WritesAudit` first and `AuditLog`, `ActorResolver` and
     *    `ActingIdentity` are built with no reference to `SignInSession` at all;
     *  - resolve `SignInSession` first and its `WritesAudit` dependency builds
     *    the three above, again without the closure running.
     *
     * `ActingIdentity` is a singleton with no dependencies of its own, which is
     * what lets the resolver and the sign-in path hold the same one.
     */
    private function registerAuditLog(): void
    {
        $this->app->singleton(ActingIdentity::class);

        $this->app->singleton(AuditLog::class, static fn (Application $app): AuditLog => new AuditLog(
            new ActorResolver(
                OsUser::forThisMachine(),
                static fn (): bool => $app->runningInConsole(),
                $app->make(ActingIdentity::class),
                static fn (): ?int => $app->make(SignInSession::class)->signedInIdentityId(),
            ),
            static function () use ($app): ?string {
                // A console command comes from no address. Resolving the
                // request here would hand back a synthetic one and store a
                // placeholder that looks like an address.
                if ($app->runningInConsole()) {
                    return null;
                }

                return $app->make(Request::class)->ip();
            },
            static fn (): AuditEntry => new AuditEntry,
        ));

        $this->app->singleton(WritesAudit::class, static fn (Application $app): WritesAudit => $app->make(AuditLog::class));
    }

    /**
     * Bind the permission registry (Phase 2 deliverable 9, task T3).
     *
     * One singleton, reached through the PermissionRegistry contract so that a
     * module can register its own permissions from its service provider without
     * core being edited (MASTERPLAN Phase 6 deliverable 1).
     *
     * Bound in register() rather than boot(), because a module's own service
     * provider must be able to register during boot, and the registry seals
     * itself on the first read. Nothing here reads it.
     *
     * Core's own permissions are not registered from this file: the catalogue
     * constructs its own provider, which is how the reserved owner `core` is
     * enforced against a string a module could otherwise copy.
     *
     * `RoleGrants` (task T4) is bound here as well, and as a singleton on
     * purpose: it reports a dead grant — a stored permission the installed code
     * no longer offers — once per role and name rather than once per read, and
     * one instance is what makes that once per process. Binding it reads the
     * registry not at all; the registry seals on its first read, and
     * `RoleGrants` reads it only when a tenant's grant rows are being checked.
     */
    private function registerPermissions(): void
    {
        $this->app->singleton(PermissionCatalogue::class);

        $this->app->singleton(
            PermissionRegistry::class,
            static fn (Application $app): PermissionRegistry => $app->make(PermissionCatalogue::class),
        );

        $this->app->singleton(RoleGrants::class, static fn (Application $app): RoleGrants => new RoleGrants(
            $app->make(PermissionRegistry::class),
            // A role name never reaches a log line (task T4): the context the
            // closure is handed carries the role id and the sanitised
            // permission name, and RoleGrants reads nothing else.
            static function (string $message, array $context): void {
                Log::warning($message, $context);
            },
        ));
    }

    /**
     * Bind deny-by-default for routes (Phase 2 deliverable 10, task T7).
     *
     * The three declaration middlewares, the parser both halves of the rule
     * read, the listener that refuses an undeclared route, and the resolver that
     * turns a tenant's rows into an answer.
     *
     * `TenantPermissions` is **scoped**, not a singleton: it memoises the answer
     * for a `(tenant, identity)` pair for the life of the instance, which is
     * exactly one request or one job, and a container that resets scoped
     * instances between requests is what keeps that true in a long-running
     * process. Every other binding here is stateless and a singleton.
     *
     * Nothing here reads the permission registry. The registry seals on its
     * first read, and sealing it while providers are still registering is how a
     * module's permissions end up half registered (task T3). The first read is
     * the first matched request or the first ability check.
     */
    /**
     * Bind the credential path: setting a password, and checking one
     * (Phase 2 deliverable 3, task T9).
     *
     * The hasher is injected rather than reached through the `Hash` facade, so
     * that a test can watch it: `Illuminate\Contracts\Hashing\Hasher` is not
     * aliased in the container — `Illuminate\Hashing\HashServiceProvider` binds
     * `hash` and `hash.driver` only — so it has to be named here or nothing
     * would autowire.
     */
    private function registerCredentials(): void
    {
        $this->registerLoginProtection();

        $this->app->singleton(
            SetIdentityPassword::class,
            static fn (Application $app): SetIdentityPassword => new SetIdentityPassword(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(HashManager::class),
                $app->make(LoginGuard::class),
                $app->make(KnownBrowsers::class),
            ),
        );

        $this->app->singleton(
            DummyCredential::class,
            static fn (Application $app): DummyCredential => new DummyCredential(
                $app->make(HashManager::class),
                static fn (): CacheRepository => $app->make(CacheFactory::class)->store(),
                static function () use ($app): string {
                    $config = $app->make(ConfigRepository::class);

                    // Driver and cost, so that two hashing configurations are
                    // two cache entries. See DummyCredential on why the cost is
                    // part of the key.
                    $driver = $config->get('hashing.driver');
                    $rounds = $config->get('hashing.bcrypt.rounds');

                    return (is_string($driver) ? $driver : 'unknown')
                        .':'.(is_scalar($rounds) ? (string) $rounds : 'unknown');
                },
            ),
        );

        $this->app->singleton(
            PendingSecondFactor::class,
            static fn (Application $app): PendingSecondFactor => new PendingSecondFactor(
                // Illuminate\Contracts\Session\Session is aliased to
                // `session.store`, so the contract resolves the request's own
                // store without naming the concrete class.
                static fn (): Session => $app->make(Session::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        $this->app->singleton(
            CredentialVersion::class,
            static fn (Application $app): CredentialVersion => new CredentialVersion(
                $app->make(PendingSecondFactor::class),
                $app->make(DatabaseManager::class),
            ),
        );
        // The three stamps a signed-in session carries, and the two deadlines
        // they are judged against (task T17). The session arrives as a factory
        // for PendingSecondFactor's reason: this is a singleton and the session
        // is per request.
        $this->app->singleton(
            SessionLifetime::class,
            static fn (Application $app): SessionLifetime => new SessionLifetime(
                static fn (): Session => $app->make(Session::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );
        // The pass a sensitive action asks for (task T17 PR B). A fourth session
        // vocabulary, with the session as a factory for the reason above.
        $this->app->singleton(
            RecentFactor::class,
            static fn (Application $app): RecentFactor => new RecentFactor(
                static fn (): Session => $app->make(Session::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );
        $this->app->singleton(
            SessionDeadlines::class,
            static fn (Application $app): SessionDeadlines => new SessionDeadlines(
                $app->make(ConfigRepository::class),
            ),
        );

        $this->app->singleton(MaySignIn::class);

        $this->app->singleton(
            SignableIdentity::class,
            static fn (Application $app): SignableIdentity => new SignableIdentity(
                $app->make(SecondFactorEnrolment::class),
                $app->make(MaySignIn::class),
            ),
        );

        $this->app->singleton(
            VerifyCredentials::class,
            static fn (Application $app): VerifyCredentials => new VerifyCredentials(
                $app->make(WritesAudit::class),
                $app->make(HashManager::class),
                $app->make(DummyCredential::class),
                $app->make(PendingSecondFactor::class),
                $app->make(MaySignIn::class),
                $app->make(SignInSession::class),
                $app->make(LoginGuard::class),
                $app->make(KnownBrowsers::class),
            ),
        );

        // Through the contract as well, because that is the only name an
        // application may use (decision 0014 section 2) and the one the sign-in
        // controller type-hints.
        $this->app->singleton(
            VerifiesCredentials::class,
            static fn (Application $app): VerifiesCredentials => $app->make(VerifyCredentials::class),
        );

        $this->registerSecondFactor();

        $this->registerSignIn();
    }

    /**
     * Login protection (Phase 2 deliverable 14, decision 0027, task T18).
     *
     * Registered before everything in {@see registerCredentials()} that asks it a
     * question, which is every sign-in surface there is.
     *
     * Three things are resolved here rather than by a caller, because a caller
     * that could choose them could get them wrong (AGENTS.md rule 17): the clock,
     * the request a cookie is read from, and whether cookies may be marked
     * secure. The request arrives as a closure and is resolved per call, so one
     * singleton serves every request in a long-running worker — the shape
     * {@see registerAuditLog()} uses for the IP address.
     */
    private function registerLoginProtection(): void
    {
        $this->app->singleton(
            AddressPseudonym::class,
            static fn (Application $app): AddressPseudonym => new AddressPseudonym(
                $app->make(ConfigRepository::class),
            ),
        );

        $this->app->singleton(
            LoginLimits::class,
            static fn (Application $app): LoginLimits => new LoginLimits(
                $app->make(ConfigRepository::class),
            ),
        );

        $this->app->singleton(
            AttemptCounter::class,
            static fn (Application $app): AttemptCounter => new AttemptCounter(
                $app->make(RedisFactory::class),
                $app->make(ConfigRepository::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        $this->app->singleton(
            KnownBrowsers::class,
            static fn (Application $app): KnownBrowsers => new KnownBrowsers(
                $app->make(DatabaseManager::class),
                $app->make(CookieJar::class),
                static fn (): Request => $app->make(Request::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
                // The same two environments `Tenancy\RedisRequirements` relaxes,
                // and for its reason: there is no TLS on a developer machine to
                // mark a cookie for, and a secure cookie there is a cookie the
                // browser never sends back.
                static fn (): bool => ! in_array(
                    $app->environment(),
                    RedisRequirements::RELAXED_ENVIRONMENTS,
                    true,
                ),
            ),
        );

        $this->app->singleton(
            LoginGuard::class,
            static fn (Application $app): LoginGuard => new LoginGuard(
                $app->make(WritesAudit::class),
                $app->make(AttemptCounter::class),
                $app->make(LoginLimits::class),
                $app->make(AddressPseudonym::class),
            ),
        );
    }

    /**
     * The time-based second factor (Phase 2 deliverable 5, decision 0020, task
     * T12).
     */
    private function registerSecondFactor(): void
    {
        $this->app->singleton(Totp::class);

        // Through the seam the sign-in path depends on, so that a test can put a
        // counting decorator in front of the real generator: the promise that
        // every attempt costs the same three code computations is only readable
        // if there is something to count.
        $this->app->singleton(
            GeneratesTotpCodes::class,
            static fn (Application $app): GeneratesTotpCodes => $app->make(Totp::class),
        );

        $this->app->singleton(
            SecondFactorEnrolment::class,
            static fn (Application $app): SecondFactorEnrolment => new SecondFactorEnrolment(
                $app->make(PendingSecondFactor::class),
            ),
        );

        // The comparison and the conditional write both surfaces that check a
        // code share (task T17 PR B). The generator arrives as a **factory**
        // rather than an instance, because `Tests\Support\CountsTotpOperations`
        // replaces the binding and forgets the services in front of it: a
        // generator captured here would survive that, and the cost test would
        // count nothing while passing.
        $this->app->singleton(
            TotpAttempt::class,
            static fn (Application $app): TotpAttempt => new TotpAttempt(
                $app->make(DatabaseManager::class),
                static fn (): GeneratesTotpCodes => $app->make(GeneratesTotpCodes::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        $this->app->singleton(
            VerifyTotp::class,
            static fn (Application $app): VerifyTotp => new VerifyTotp(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(GeneratesTotpCodes::class),
                $app->make(EnrolmentQrCode::class),
                $app->make(TotpAttempt::class),
                $app->make(PendingSecondFactor::class),
                $app->make(SecondFactorEnrolment::class),
                $app->make(CredentialVersion::class),
                $app->make(LoginGuard::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
                static function () use ($app): string {
                    // What an authenticator app shows this platform as. The
                    // application name and never a practice name (decision
                    // 0015): sign-in is central and names no practice.
                    $name = $app->make(ConfigRepository::class)->get('app.name');

                    return is_string($name) && $name !== '' ? $name : 'OpenTibbStack';
                },
            ),
        );

        $this->app->singleton(
            VerifiesSecondFactor::class,
            static fn (Application $app): VerifiesSecondFactor => $app->make(VerifyTotp::class),
        );

        $this->registerRecoveryCodes();

        $this->registerPasskeys();
    }

    /**
     * Recovery codes and the operator reset (Phase 2 deliverable 5, decision
     * 0023, task T14).
     *
     * The hasher is injected rather than reached through the `Hash` facade, for
     * the reason {@see registerCredentials()} gives, and it is the same hasher
     * the password path uses: one hasher, one habit.
     */
    private function registerRecoveryCodes(): void
    {
        $this->app->singleton(
            RecoveryCodes::class,
            static fn (Application $app): RecoveryCodes => new RecoveryCodes(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(HashManager::class),
                // The same stand-in hash the password path compares against when
                // there is no credential, so that a recovery attempt against an
                // account with no codes costs what one against an account with
                // codes costs.
                $app->make(DummyCredential::class),
                $app->make(PendingSecondFactor::class),
                $app->make(SecondFactorEnrolment::class),
                $app->make(CredentialVersion::class),
                $app->make(LoginGuard::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        // Through the contract as well, because that is the only name an
        // application may use (decision 0014 section 2) and the one the recovery
        // controller type-hints.
        $this->app->singleton(
            VerifiesRecoveryCodes::class,
            static fn (Application $app): VerifiesRecoveryCodes => $app->make(RecoveryCodes::class),
        );

        $this->app->singleton(
            ResetIdentityFactors::class,
            static fn (Application $app): ResetIdentityFactors => new ResetIdentityFactors(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(LoginGuard::class),
                $app->make(KnownBrowsers::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );
    }

    /**
     * Passkeys (Phase 2 deliverable 5, decision 0021, task T13).
     *
     * Every value the ceremonies need comes from configuration here, as a
     * closure, so that {@see PasskeyCeremonies} cannot read a host from a request
     * even by accident (decision 0021 section 3, AGENTS.md rule 17).
     */
    private function registerPasskeys(): void
    {
        $this->app->singleton(
            PasskeyCeremonies::class,
            static fn (Application $app): PasskeyCeremonies => new PasskeyCeremonies(
                static fn (): string => $app->make(CentralHosts::class)->canonical(),
                // The literal https, never the request's scheme: there is no
                // legitimate http origin for a passkey. No port, because
                // CentralHosts refuses an entry that carries one.
                static fn (): string => 'https://'.$app->make(CentralHosts::class)->canonical(),
                static function () use ($app): string {
                    $name = $app->make(ConfigRepository::class)->get('app.name');

                    return is_string($name) && $name !== '' ? $name : 'OpenTibbStack';
                },
            ),
        );

        // The parts of an assertion both surfaces share (task T17 PR B).
        $this->app->singleton(
            PasskeyAssertion::class,
            static fn (Application $app): PasskeyAssertion => new PasskeyAssertion(
                $app->make(PasskeyCeremonies::class),
                $app->make(DatabaseManager::class),
            ),
        );

        $this->app->singleton(
            VerifyPasskey::class,
            static fn (Application $app): VerifyPasskey => new VerifyPasskey(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(PasskeyCeremonies::class),
                $app->make(PasskeyAssertion::class),
                $app->make(PendingSecondFactor::class),
                $app->make(SecondFactorEnrolment::class),
                $app->make(CredentialVersion::class),
                $app->make(LoginGuard::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        $this->app->singleton(
            VerifiesPasskeys::class,
            static fn (Application $app): VerifiesPasskeys => $app->make(VerifyPasskey::class),
        );

        $this->app->singleton(
            RequirePasskeys::class,
            static fn (Application $app): RequirePasskeys => new RequirePasskeys(
                $app->make(NeutralNotFound::class),
                static fn (): bool => $app->make(ConfigRepository::class)->get(PasskeyScope::CONFIG_KEY) === true,
            ),
        );

        $this->app->singleton(
            SecondFactorLanding::class,
            static fn (Application $app): SecondFactorLanding => new SecondFactorLanding(
                $app->make(PendingSecondFactor::class),
                $app->make(SecondFactorEnrolment::class),
                $app->make(RecoveryCodes::class),
                $app->make(CredentialVersion::class),
                $app->make(CentralHosts::class),
                static fn (): bool => $app->make(ConfigRepository::class)->get(PasskeyScope::CONFIG_KEY) === true,
                static function () use ($app): string {
                    // The host this request arrived on, normalised the one way
                    // the host gate normalises it. Used only to decide whether to
                    // *offer* a passkey; the relying-party ID and the origin come
                    // from configuration alone.
                    $request = $app->make(Request::class);

                    return CentralDomain::hostFromHeader($request->getHost());
                },
            ),
        );

        // Through the contract as well, because that is the only name an
        // application may use (decision 0014 section 2) and the one the sign-in
        // controller type-hints.
        $this->app->singleton(
            ChoosesSecondFactor::class,
            static fn (Application $app): ChoosesSecondFactor => $app->make(SecondFactorLanding::class),
        );
    }

    /**
     * The last step of central sign-in (Phase 2 deliverable 5, decision 0022,
     * task T14).
     *
     * {@see SignInSession} takes no guard, no authentication factory and no
     * session: it reaches the guard through the `Auth` facade, which is the one
     * place in OTS allowed to, and a constructor parameter would have made this
     * provider name the guard to fill it (decision 0022 section 1).
     */
    private function registerSignIn(): void
    {
        $this->app->singleton(
            SignInSession::class,
            static fn (Application $app): SignInSession => new SignInSession(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(PendingSecondFactor::class),
                $app->make(SignableIdentity::class),
                $app->make(ActingIdentity::class),
                $app->make(CredentialVersion::class),
                $app->make(RecoveryCodes::class),
                $app->make(HandoffAdmission::class),
                $app->make(HandoffTokens::class),
                $app->make(SessionLifetime::class),
                $app->make(RecentFactor::class),
                $app->make(LoginGuard::class),
                $app->make(KnownBrowsers::class),
            ),
        );

        // Through the contract as well, because that is the only name an
        // application may use (decision 0014 section 2) and the one the sign-in
        // controller type-hints.
        $this->app->singleton(
            CompletesSignIn::class,
            static fn (Application $app): CompletesSignIn => $app->make(SignInSession::class),
        );

        $this->registerReAuthentication();

        $this->registerHandoff();
    }

    /**
     * Re-authentication for a sensitive action (Phase 2 deliverable 13, decision
     * 0026 section 13, task T17 PR B).
     *
     * {@see ReAuthentication} takes {@see SignInSession} rather than a guard or a
     * request: the signed-in account is read through the one class allowed to
     * reach the guard (decision 0022 section 1), and through the resolver that
     * tells a failed lookup from an empty one, so a correct code is never answered
     * with "that code is not correct" because a database was unreachable.
     *
     * It is registered after {@see registerSignIn()}'s own singleton and closes no
     * construction cycle: {@see SignInSession} names {@see RecentFactor} and
     * nothing names {@see ReAuthentication}.
     */
    private function registerReAuthentication(): void
    {
        $this->app->singleton(
            ReAuthentication::class,
            static fn (Application $app): ReAuthentication => new ReAuthentication(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(SignInSession::class),
                $app->make(RecentFactor::class),
                $app->make(SessionLifetime::class),
                $app->make(CredentialVersion::class),
                $app->make(SecondFactorEnrolment::class),
                $app->make(TotpAttempt::class),
                $app->make(PasskeyAssertion::class),
                $app->make(PasskeyCeremonies::class),
                $app->make(SecondFactorLanding::class),
                $app->make(LoginGuard::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        // Through the contract as well, because that is the only name an
        // application may use (decision 0014 section 2) and the one the
        // re-authentication controller type-hints.
        $this->app->singleton(
            ReAuthenticates::class,
            static fn (Application $app): ReAuthenticates => $app->make(ReAuthentication::class),
        );

        $this->app->singleton(
            RequireRecentFactor::class,
            static fn (Application $app): RequireRecentFactor => new RequireRecentFactor(
                $app->make(RecentFactor::class),
                $app->make(NeutralNotFound::class),
                static function () use ($app): ?string {
                    try {
                        return $app->make(UrlGenerator::class)
                            ->route(RequireRecentFactor::ROUTE, [], absolute: false);
                    } catch (RouteNotFoundException) {
                        // An application may have replaced the page. A missing
                        // route falls back to the neutral page rather than
                        // throwing out of middleware — `Access\CentralRoute`'s
                        // rule for the sign-in redirect.
                        return null;
                    }
                },
            ),
        );
    }

    /**
     * The handoff from a central host to a practice (Phase 2 deliverable 3,
     * decision 0024, task T10).
     *
     * Four classes and a contract. The dependency order is spelt out in
     * {@see TenantHandoff}'s docblock, including why none of it closes a
     * construction cycle through `WritesAudit`: nothing below names
     * {@see TenantHandoff}, {@see HandoffTokens} does not name
     * {@see SignInSession}, and {@see HandoffAdmission} does not name
     * {@see HandoffTokens}.
     *
     * The hasher is injected rather than reached through the `Hash` facade, for
     * the reason {@see registerCredentials()} gives, and it is the same hasher the
     * password and recovery-code paths use: one hasher, one habit.
     */
    private function registerHandoff(): void
    {
        $this->app->singleton(
            HandoffLifetime::class,
            static fn (Application $app): HandoffLifetime => new HandoffLifetime(
                $app->make(ConfigRepository::class),
            ),
        );

        $this->app->singleton(
            HandoffSession::class,
            static fn (Application $app): HandoffSession => new HandoffSession(
                // Illuminate\Contracts\Session\Session is aliased to
                // `session.store`, so the contract resolves the request's own
                // store without naming the concrete class — the shape
                // PendingSecondFactor is bound in.
                static fn (): Session => $app->make(Session::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
                $app->make(HandoffLifetime::class),
            ),
        );

        $this->app->singleton(
            HandoffAdmission::class,
            static fn (Application $app): HandoffAdmission => new HandoffAdmission(
                $app->make(SignableIdentity::class),
                $app->make(TenantMembership::class),
                $app->make(CredentialVersion::class),
            ),
        );

        $this->app->singleton(
            HandoffTokens::class,
            static fn (Application $app): HandoffTokens => new HandoffTokens(
                $app->make(WritesAudit::class),
                $app->make(DatabaseManager::class),
                $app->make(HashManager::class),
                // The same stand-in hash every other credential path compares
                // against when there is no credential, so that a guess at a token
                // costs what a real one costs.
                $app->make(DummyCredential::class),
                $app->make(HandoffAdmission::class),
                $app->make(CredentialVersion::class),
                $app->make(HandoffLifetime::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );

        $this->app->singleton(
            HandoffHosts::class,
            static fn (Application $app): HandoffHosts => new HandoffHosts(
                $app->make(CentralHosts::class),
                CentralDomain::fromConfigValue(
                    $app->make(ConfigRepository::class)->get(CentralDomain::CONFIG_KEY),
                ),
            ),
        );

        $this->app->singleton(
            TenantHandoff::class,
            static fn (Application $app): TenantHandoff => new TenantHandoff(
                $app->make(HandoffSession::class),
                $app->make(HandoffTokens::class),
                $app->make(HandoffAdmission::class),
                $app->make(SignInSession::class),
                $app->make(PendingSecondFactor::class),
                $app->make(HandoffHosts::class),
                CentralDomain::fromConfigValue(
                    $app->make(ConfigRepository::class)->get(CentralDomain::CONFIG_KEY),
                ),
                $app->make(SessionLifetime::class),
                $app->make(LoginGuard::class),
                static fn (): IsTenant => $app->make(IsTenant::class),
            ),
        );

        // Through the contract as well, because that is the only name an
        // application may use (decision 0014 section 2) and the one the handoff
        // controllers type-hint.
        $this->app->singleton(
            HandsOffToTenant::class,
            static fn (Application $app): HandsOffToTenant => $app->make(TenantHandoff::class),
        );

        $this->registerSessionGate();
    }

    /**
     * The gate that decides a session's life, and the page it sends a browser to
     * (Phase 2 deliverable 13, decision 0026 sections 4 and 5, task T17).
     *
     * Registered here rather than beside the access declarations in
     * {@see registerAccess()} because it is not one: `Access\RouteDeclarations`
     * counts four aliases and this is not among them, so a route carrying it
     * still declares exactly one access rule. What it is, is the last part of
     * signing in — which is why it sits with the handoff and the sign-in session.
     */
    private function registerSessionGate(): void
    {
        $this->app->singleton(
            SessionEnded::class,
            static fn (Application $app): SessionEnded => new SessionEnded(
                static function () use ($app): ?string {
                    try {
                        return $app->make(UrlGenerator::class)
                            ->route(SessionEnded::ROUTE, [], absolute: false);
                    } catch (RouteNotFoundException) {
                        // An application may have replaced the page. A missing
                        // route falls back to the neutral page rather than
                        // throwing out of middleware — `Access\CentralRoute`'s
                        // rule for the sign-in redirect.
                        return null;
                    }
                },
                $app->make(NeutralNotFound::class),
            ),
        );

        $this->app->singleton(
            EnforceSessionLifetime::class,
            static fn (Application $app): EnforceSessionLifetime => new EnforceSessionLifetime(
                $app->make(SessionLifetime::class),
                $app->make(SessionDeadlines::class),
                $app->make(SignInSession::class),
                $app->make(HandoffSession::class),
                $app->make(HandoffHosts::class),
                $app->make(SessionEnded::class),
                $app->make(NeutralNotFound::class),
                static fn (): IsTenant => $app->make(IsTenant::class),
                static fn (): int => CarbonImmutable::now()->getTimestamp(),
            ),
        );
    }

    /**
     * Refuse to boot when passkeys are on and cannot be served safely
     * (decision 0021 section 3).
     *
     * In `boot()` rather than `register()`, because it reads the central hosts,
     * and nothing should force that singleton to be built while providers are
     * still registering.
     */
    private function assertPasskeysAreUsable(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        PasskeyScope::assertUsable(
            $config->get(PasskeyScope::CONFIG_KEY),
            $this->app->make(CentralHosts::class),
            CentralDomain::fromConfigValue($config->get(CentralDomain::CONFIG_KEY)),
        );
    }

    private function registerAccess(): void
    {
        $this->app->singleton(TenantMembership::class);

        $this->app->scoped(
            TenantPermissions::class,
            static fn (Application $app): TenantPermissions => new TenantPermissions(
                $app->make(TenantMembership::class),
            ),
        );

        $this->app->singleton(
            RouteDeclarations::class,
            static fn (Application $app): RouteDeclarations => new RouteDeclarations(
                $app->make(PermissionRegistry::class),
            ),
        );

        $this->app->singleton(
            RefuseUndeclaredRoutes::class,
            static fn (Application $app): RefuseUndeclaredRoutes => new RefuseUndeclaredRoutes(
                $app->make(RouteDeclarations::class),
            ),
        );

        $this->app->singleton(PublicRoute::class);

        $this->app->singleton(
            CentralRoute::class,
            static fn (Application $app): CentralRoute => new CentralRoute(
                static fn (): IsTenant => $app->make(IsTenant::class),
                $app->make(NeutralNotFound::class),
                static function () use ($app): ?string {
                    // Relative, so the redirect stays on the central host the
                    // request arrived on; null when an application has not
                    // registered a sign-in screen, which the middleware answers
                    // with the neutral page rather than a 500.
                    try {
                        return $app->make(UrlGenerator::class)
                            ->route(CentralRoute::SIGN_IN_ROUTE, [], absolute: false);
                    } catch (RouteNotFoundException) {
                        return null;
                    }
                },
                $app->make(PendingSecondFactor::class),
            ),
        );

        $this->app->singleton(
            PracticeRoute::class,
            static fn (Application $app): PracticeRoute => new PracticeRoute(
                static fn (): IsTenant => $app->make(IsTenant::class),
                $app->make(TenantMembership::class),
                $app->make(NeutralNotFound::class),
            ),
        );

        $this->app->singleton(
            RequirePermission::class,
            static fn (Application $app): RequirePermission => new RequirePermission(
                static fn (): IsTenant => $app->make(IsTenant::class),
                $app->make(TenantPermissions::class),
                $app->make(NeutralNotFound::class),
            ),
        );
    }

    /**
     * Refuse any matched route that declares nothing (task T7).
     *
     * On the router's own event rather than in middleware, because middleware
     * cannot see this: global middleware runs before the router dispatches, and
     * group middleware is a check a later route can be registered outside of.
     * See `RefuseUndeclaredRoutes` for the argument in full.
     */
    private function refuseUndeclaredRoutes(): void
    {
        $app = $this->app;

        $this->app->make(Dispatcher::class)->listen(
            RouteMatched::class,
            static function (RouteMatched $event) use ($app): void {
                $app->make(RefuseUndeclaredRoutes::class)->handle($event);
            },
        );
    }

    /**
     * Answer `$user->can('core.roles.view')` from the tenant's own rows
     * (task T7).
     *
     * One hook, so that a Blade `@can`, a controller `authorize()` call and the
     * `ots.can` route declaration all reach the same resolver and cannot drift
     * apart.
     *
     * It returns `true` to allow and **`null` to fall through**, never `false`.
     * Falling through to Laravel's ability list — which core defines nothing in —
     * denies anyway, so deny-by-default holds either way; returning `false`
     * would instead veto every ability an application defines for its own
     * reasons, including ones that have nothing to do with OTS permissions.
     *
     * A name the registry does not offer falls through untouched, which is what
     * keeps `Gate::define('something-of-my-own', …)` working in an application
     * built on OTS.
     */
    private function answerAbilities(): void
    {
        $app = $this->app;

        $this->app->make(Gate::class)->before(
            static function (Authenticatable $user, string $ability) use ($app): ?bool {
                if (! $app->make(PermissionRegistry::class)->has($ability)) {
                    return null;
                }

                $identityId = $user->getAuthIdentifier();

                if (! is_int($identityId) && ! (is_string($identityId) && ctype_digit($identityId))) {
                    return null;
                }

                $tenants = $app->make(IsTenant::class);

                if (! $tenants::checkCurrent()) {
                    return null;
                }

                $tenantId = TenantKey::of($tenants::current());

                if ($tenantId === null) {
                    return null;
                }

                $allowed = $app->make(TenantPermissions::class)
                    ->allows((int) $identityId, $tenantId, $ability);

                // true to allow, null to fall through. Never false: see the
                // docblock.
                return $allowed ? true : null;
            },
        );
    }

    /**
     * Put the statement policy in front of every database connection.
     *
     * The protected tables are registered first, so that no connection is ever
     * guarded by a policy that does not yet know what it is guarding. The
     * landlord audit table is the only one in Phase 1; the per-tenant audit
     * table joins it in Phase 4.
     *
     * Both directions are needed. The event covers every connection resolved
     * from now on, including one re-established after a purge. The sweep covers
     * a connection another service provider resolved while the application was
     * still booting, whose event has already been dispatched. StatementGuard
     * ignores a connection it has already attached to, so the two cannot double
     * up.
     */
    private function guardStatements(): void
    {
        $this->app->make(StatementPolicy::class)->protect(
            StatementRule::appendOnly(AuditEntry::TABLE),
        );

        $guard = $this->app->make(StatementGuard::class);

        $this->app->make(Dispatcher::class)->listen(
            ConnectionEstablished::class,
            static function (ConnectionEstablished $event) use ($guard): void {
                $guard->attach($event->connection);
            },
        );

        $guard->attachToResolved($this->app->make(DatabaseManager::class));
    }

    private function registerCommands(): void
    {
        $this->commands([
            CreateTenantCommand::class,
            MigrateLandlordCommand::class,
            MigrateLandlordStatusCommand::class,
            MigrateLandlordRollbackCommand::class,
            MigrateTenantsCommand::class,
            MakeMigrationCommand::class,
            TenantOrphansCommand::class,
            TenantStatusCommand::class,
            SetTenantStateCommand::class,
            CreateIdentityCommand::class,
            AddIdentityMembershipCommand::class,
            SetIdentityPasswordCommand::class,
            ResetIdentityFactorsCommand::class,
        ]);

        // Laravel's own database commands are replaced rather than hidden, so
        // that running one explains what to run instead. The replacement wins
        // because Artisan bootstrappers run in registration order and the last
        // command registered under a name is the one Artisan keeps; this
        // provider is registered through package discovery, after the
        // framework's own console provider.
        //
        // The replacement takes over the real command's own options, so that
        // `php artisan migrate --force` reaches the explanation instead of
        // failing on an unknown option: Symfony binds the input while it
        // resolves the command, which is before the command itself can choose
        // to ignore a validation error.
        $container = $this->app;

        Artisan::starting(static function (Artisan $artisan) use ($container): void {
            foreach (BlockedLaravelDatabaseCommand::blocked() as $name => $blocked) {
                $command = new BlockedLaravelDatabaseCommand($name, $blocked['reason'], $blocked['replacement']);

                $real = $container->make($blocked['command']);

                // An app is free to rebind one of these to something of its
                // own. If it has, the replacement keeps its own bare
                // definition rather than guessing.
                if ($real instanceof Command) {
                    $command->setDefinition($real->getNativeDefinition());
                }

                $artisan->resolve($command);
            }
        });
    }
}
