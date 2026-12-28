<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use Illuminate\Routing\Route;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Tenancy\ResolveTenant;

/**
 * Reads what a route declares, and says why it may not be served (Phase 2
 * deliverable 10, task T7).
 *
 * One parser, read by both halves of the rule: {@see RefuseUndeclaredRoutes}
 * asks it on every matched request, and the check command asks it of every
 * registered route. Two readers of one answer, so a route that passes the check
 * command cannot be refused at runtime for a reason the check command did not
 * see, and the reverse.
 *
 * ## Exactly one declaration, read after exclusion
 *
 * A route's declarations are its own middleware plus its controller's
 * (`gatherMiddleware()` merges both, which is what makes "routes and
 * controllers" one mechanism rather than two), **minus** anything the route
 * excludes. `gatherMiddleware()` does not subtract the exclusions itself — that
 * happens later, in `Router::gatherRouteMiddleware()` — so this class subtracts
 * them here. It has to: a route declared `ots.can:…` and then given
 * `->withoutMiddleware('ots.can')` runs no check, and if the declaration were
 * still read from the list it would be a locked route with no lock. Excluding
 * the check must not be a way to pass it.
 *
 * The subtraction is on the **alias**, with the arguments discarded, which is
 * deliberately stricter than Laravel's own exclusion matching: excluding
 * `ots.can:core.roles.other` from a route declared `ots.can:core.roles.view`
 * leaves that route declaring nothing, and it is refused. A route whose
 * exclusions mention an access alias at all is a route somebody is arguing with,
 * and the fail-closed reading is the only one that cannot be used to reach a
 * handler. `RouteDeclarationsTest` pins all three spellings — the alias, the
 * middleware class, and the alias with arguments.
 *
 * Exactly one, never two. {@see DeclarationRefusal::Several} says why.
 *
 * ## An `ots.can` name is checked against the registry here
 *
 * The permission registry answers with no database, no tenant and no current
 * user, which is what lets a route's declared permission be resolved in a test
 * (`Contracts\PermissionRegistry`, task T3). A name the installed code does not
 * offer is refused as a declaration defect, rather than being left to deny at
 * request time: a guard nobody can satisfy and a guard that checks nothing look
 * identical from the outside until one of them is the wrong one.
 *
 * Reading the registry seals it, so nothing in this class is called while
 * service providers are registering or booting — the first read is the first
 * matched request or the first assertion in the checker, which is after every
 * module has had its chance to register (task T3).
 *
 * ## An `ots.central` or `ots.practice` mode is checked here too
 *
 * The alias takes no argument, or one of the modes {@see CentralRoute::modes()}
 * names: `guest` (task T9, the sign-in screen) or `pending` (task T12, the
 * second-factor screens). Anything else is refused by the same reader, for the
 * same reason an unregistered permission is: a declaration nobody can satisfy
 * and a declaration that checks less than it reads look identical from the
 * outside until one of them is the wrong one. The list is read from the
 * middleware rather than spelt again here, so the vocabulary the check command
 * validates and the vocabulary the middleware enforces cannot drift apart.
 *
 * `ots.practice` is read the same way, from {@see PracticeRoute::modes()}: no
 * argument, or `guest` (task T10, the handoff exchange).
 *
 * ## The one exemption: /up
 *
 * The health endpoint is Laravel's own route, registered by `withRouting()`
 * rather than by anything that could declare an alias, and it is the one path
 * `ResolveTenant` already exempts from the host rule. It is exempted by exact
 * URI and nothing else, so `up/x` and `UP` are not exempt and no prefix match
 * can be grown into a way around the rule. The path is read from
 * `ResolveTenant::HEALTH_PATH` rather than spelt again, so one constant moves
 * both exemptions.
 *
 * Internal (decision 0014 section 3).
 */
final class RouteDeclarations
{
    /**
     * The only URI that may carry no declaration.
     */
    public const string HEALTH_URI = ResolveTenant::HEALTH_PATH;

    public function __construct(private readonly PermissionRegistry $registry) {}

    /**
     * The four aliases, in the order a reader of the rule meets them.
     *
     * Three until task T10, which added `ots.practice` for a route that runs on
     * a practice host with nobody signed in; see {@see PracticeRoute} for why
     * none of the other three could carry one.
     *
     * @return list<string>
     */
    public static function aliases(): array
    {
        return [PublicRoute::ALIAS, CentralRoute::ALIAS, PracticeRoute::ALIAS, RequirePermission::ALIAS];
    }

    /**
     * Whether this route is the health endpoint, and so carries no declaration.
     */
    public static function isExempt(Route $route): bool
    {
        return $route->uri() === self::HEALTH_URI;
    }

    /**
     * Why this route may not be served, or null if it may.
     *
     * Never throws. `has()` is false for an unknown name and for a malformed
     * one, which is the property that lets this run on the request path without
     * a catch anywhere near it (task T3).
     */
    public function refusalFor(Route $route): ?DeclarationRefusal
    {
        if (self::isExempt($route)) {
            return null;
        }

        $declarations = self::declarationsOn($route);

        if ($declarations === []) {
            return DeclarationRefusal::Missing;
        }

        if (count($declarations) > 1) {
            return DeclarationRefusal::Several;
        }

        $declaration = $declarations[0];

        if ($declaration['alias'] === CentralRoute::ALIAS) {
            return self::centralModeRefusal($declaration['arguments']);
        }

        if ($declaration['alias'] === PracticeRoute::ALIAS) {
            return self::practiceModeRefusal($declaration['arguments']);
        }

        if ($declaration['alias'] !== RequirePermission::ALIAS) {
            return null;
        }

        $names = $declaration['arguments'];

        if ($names === [] || $names[0] === '') {
            return DeclarationRefusal::PermissionNameMissing;
        }

        if (count($names) > 1) {
            return DeclarationRefusal::SeveralPermissionNames;
        }

        if (! $this->registry->has($names[0])) {
            return DeclarationRefusal::UnregisteredPermission;
        }

        return null;
    }

    /**
     * Why an `ots.central` declaration's mode is wrong, or null when it is not
     * (task T9).
     *
     * The alias takes no argument, or exactly one of the modes
     * {@see CentralRoute::modes()} names. Anything else — a misspelling, two
     * modes, an empty argument after the colon — is refused rather than read as
     * one of them; see
     * {@see DeclarationRefusal::UnknownCentralMode}.
     *
     * @param  list<string>  $arguments
     */
    private static function centralModeRefusal(array $arguments): ?DeclarationRefusal
    {
        if ($arguments === []) {
            return null;
        }

        if (count($arguments) === 1 && in_array($arguments[0], CentralRoute::modes(), true)) {
            return null;
        }

        return DeclarationRefusal::UnknownCentralMode;
    }

    /**
     * Why an `ots.practice` declaration's mode is wrong, or null when it is not
     * (task T10).
     *
     * The alias takes no argument, or exactly one of the modes
     * {@see PracticeRoute::modes()} names. Anything else is refused rather than
     * read as one of them, for the reason {@see centralModeRefusal()} gives; see
     * {@see DeclarationRefusal::UnknownPracticeMode}.
     *
     * The list is read from the middleware rather than spelt again here, so the
     * vocabulary the check command validates and the vocabulary the middleware
     * enforces cannot drift apart.
     *
     * @param  list<string>  $arguments
     */
    private static function practiceModeRefusal(array $arguments): ?DeclarationRefusal
    {
        if ($arguments === []) {
            return null;
        }

        if (count($arguments) === 1 && in_array($arguments[0], PracticeRoute::modes(), true)) {
            return null;
        }

        return DeclarationRefusal::UnknownPracticeMode;
    }

    /**
     * The permission this route declares, or null if it declares none.
     *
     * Only meaningful for a route {@see refusalFor()} accepts; a caller that has
     * not asked that first is asking about a route that is already refused.
     */
    /**
     * Whether this route's declaration admits a request with no identity (Phase
     * 2 deliverable 13, decision 0026 section 5, task T17).
     *
     * Four declarations do: `ots.public`, which enforces nothing;
     * `ots.central:guest`, which is the sign-in screen; `ots.central:pending`,
     * which is a session that has passed a password and nothing further; and
     * `ots.practice:guest`, which is the handoff exchange arriving on a practice
     * host with nobody signed in yet.
     *
     * `Identity\EnforceSessionLifetime` reads this to decide what happens after
     * it has ended a dead session: a route in that list carries on as a stranger,
     * and any other route is answered with `Identity\SessionEnded`. It is
     * read from the declaration and never from a list of paths, so a route added
     * later is covered by the rule rather than by somebody remembering it.
     *
     * Fail closed: a route with no declaration, with two, or with a mode this
     * code does not know admits nobody. Such a route never reaches middleware at
     * all — `Access\RefuseUndeclaredRoutes` answers it on `RouteMatched`, before
     * the pipeline — and if one were registered after the check command last ran,
     * "needs an identity" is the reading that cannot be used to reach a handler.
     */
    public static function admitsWithoutIdentity(Route $route): bool
    {
        $declarations = self::declarationsOn($route);

        if (count($declarations) !== 1) {
            return false;
        }

        $alias = $declarations[0]['alias'];
        $arguments = $declarations[0]['arguments'];

        if ($alias === PublicRoute::ALIAS) {
            return $arguments === [];
        }

        if ($alias === CentralRoute::ALIAS) {
            return $arguments === [CentralRoute::GUEST_MODE]
                || $arguments === [CentralRoute::PENDING_MODE];
        }

        if ($alias === PracticeRoute::ALIAS) {
            return $arguments === [PracticeRoute::GUEST_MODE];
        }

        return false;
    }

    public function permissionFor(Route $route): ?string
    {
        $declarations = self::declarationsOn($route);

        if (count($declarations) !== 1 || $declarations[0]['alias'] !== RequirePermission::ALIAS) {
            return null;
        }

        return $declarations[0]['arguments'][0] ?? null;
    }

    /**
     * Every declaration this route carries, after exclusion.
     *
     * @return list<array{alias: string, arguments: list<string>}>
     */
    public static function declarationsOn(Route $route): array
    {
        $excluded = self::declarationAliasesIn($route->excludedMiddleware());

        $declarations = [];

        foreach ($route->gatherMiddleware() as $entry) {
            $parsed = self::parse($entry);

            if ($parsed === null || in_array($parsed['alias'], $excluded, true)) {
                continue;
            }

            $declarations[] = $parsed;
        }

        return $declarations;
    }

    /**
     * The declaration aliases in a flat middleware list, deduplicated.
     *
     * The checker asks this of every middleware group and of the global stack: a
     * declaration there would declare for every route at once, which is the
     * opposite of a per-route declaration and would make the whole rule pass
     * while checking nothing.
     *
     * @param  array<mixed>  $middleware  Whatever the router or the kernel holds.
     *                                    Entries that are not strings — a
     *                                    closure, an object — declare nothing
     *                                    and are skipped.
     * @return list<string>
     */
    public static function declarationAliasesIn(array $middleware): array
    {
        $found = [];

        foreach ($middleware as $entry) {
            $parsed = self::parse($entry);

            if ($parsed !== null && ! in_array($parsed['alias'], $found, true)) {
                $found[] = $parsed['alias'];
            }
        }

        return $found;
    }

    /**
     * One middleware entry, as a declaration or as nothing.
     *
     * Both spellings are read: the alias a route declares (`ots.can:core.x.y`)
     * and the class behind it, because `withoutMiddleware()` and a hand-written
     * group may name either and a rule that read only one of them could be
     * stepped around by using the other.
     *
     * @return array{alias: string, arguments: list<string>}|null
     */
    private static function parse(mixed $entry): ?array
    {
        if (! is_string($entry)) {
            return null;
        }

        $name = $entry;
        $arguments = [];

        if (str_contains($entry, ':')) {
            [$name, $rest] = explode(':', $entry, 2);

            $arguments = array_map(trim(...), explode(',', $rest));
        }

        $alias = self::aliasFor($name);

        if ($alias === null) {
            return null;
        }

        return ['alias' => $alias, 'arguments' => $arguments];
    }

    /**
     * The declaration alias a name stands for, whether it is the alias itself or
     * the middleware class.
     */
    private static function aliasFor(string $name): ?string
    {
        $byClass = [
            PublicRoute::class => PublicRoute::ALIAS,
            CentralRoute::class => CentralRoute::ALIAS,
            PracticeRoute::class => PracticeRoute::ALIAS,
            RequirePermission::class => RequirePermission::ALIAS,
        ];

        $name = ltrim($name, '\\');

        if (isset($byClass[$name])) {
            return $byClass[$name];
        }

        return in_array($name, self::aliases(), true) ? $name : null;
    }
}
