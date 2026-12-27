<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Routing\Route;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\DeclarationRefusal;
use OpenTibbStack\Core\Access\PermissionCatalogue;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RouteDeclarations;

/*
 * What a route declares, and why it may not be served (Phase 2 deliverable 10,
 * task T7).
 *
 * The parser both halves of deny-by-default read: the listener on every matched
 * request, and the check command on every registered route. Here with no
 * application, no database and no tenant — which is the property the permission
 * registry exists to give (task T3) and the reason the whole rule can be a test.
 *
 * The registry is the real `PermissionCatalogue`, the discipline `RoleGrantsTest`
 * sets: a stub would prove this file's idea of the registry rather than the
 * registry.
 */

/**
 * A route carrying the middleware given, with a closure action so that nothing
 * here needs a controller or a container.
 *
 * @param  list<string>  $middleware
 * @param  list<string>  $excluded
 */
function t7Route(array $middleware, array $excluded = [], string $uri = 'probe'): Route
{
    $route = new Route(['GET'], $uri, ['uses' => static fn (): string => 'ok']);

    $route->middleware($middleware);

    if ($excluded !== []) {
        $route->withoutMiddleware($excluded);
    }

    return $route;
}

function t7Declarations(): RouteDeclarations
{
    return new RouteDeclarations(new PermissionCatalogue);
}

it('accepts a route that declares exactly one rule', function (array $middleware): void {
    expect(t7Declarations()->refusalFor(t7Route($middleware)))->toBeNull();
})->with([
    'public' => [[PublicRoute::ALIAS]],
    'central' => [[CentralRoute::ALIAS]],
    'central, guest' => [[CentralRoute::ALIAS.':'.CentralRoute::GUEST_MODE]],
    'central, pending' => [[CentralRoute::ALIAS.':'.CentralRoute::PENDING_MODE]],
    'a permission' => [[RequirePermission::ALIAS.':core.roles.view']],
    'a permission beside unrelated middleware' => [['web', RequirePermission::ALIAS.':core.roles.manage', 'ots.tenant']],
]);

it('refuses a route that declares nothing', function (array $middleware): void {
    expect(t7Declarations()->refusalFor(t7Route($middleware)))->toBe(DeclarationRefusal::Missing);
})->with([
    'no middleware at all' => [[]],
    'middleware that declares nothing' => [['web', 'ots.tenant', 'throttle:60,1']],
    'a near miss on the alias' => [['ots.publik']],
    // A permission name on its own is not a declaration: the alias is what the
    // router dispatches, and a bare name would be an unknown middleware.
    'a permission with no alias' => [['core.roles.view']],
]);

it('refuses a route that declares more than one rule', function (array $middleware): void {
    expect(t7Declarations()->refusalFor(t7Route($middleware)))->toBe(DeclarationRefusal::Several);
})->with([
    'public and a permission' => [[PublicRoute::ALIAS, RequirePermission::ALIAS.':core.roles.view']],
    'public and central' => [[PublicRoute::ALIAS, CentralRoute::ALIAS]],
    'two permissions as two declarations' => [[
        RequirePermission::ALIAS.':core.roles.view',
        RequirePermission::ALIAS.':core.roles.manage',
    ]],
]);

it('refuses ots.can with no permission name', function (array $middleware): void {
    expect(t7Declarations()->refusalFor(t7Route($middleware)))->toBe(DeclarationRefusal::PermissionNameMissing);
})->with([
    'a trailing colon' => [[RequirePermission::ALIAS.':']],
    'whitespace for a name' => [[RequirePermission::ALIAS.':   ']],
]);

it('refuses ots.can with more than one permission name', function (): void {
    expect(t7Declarations()->refusalFor(t7Route([RequirePermission::ALIAS.':core.roles.view,core.roles.manage'])))
        ->toBe(DeclarationRefusal::SeveralPermissionNames);
});

it('refuses a permission the installed code does not offer', function (string $name): void {
    expect(t7Declarations()->refusalFor(t7Route([RequirePermission::ALIAS.':'.$name])))
        ->toBe(DeclarationRefusal::UnregisteredPermission);
})->with([
    'a typo' => 'core.roles.veiw',
    'a permission a later task owes' => 'core.audit.view',
    'a module that is not installed' => 'patient-index.patients.export',
    'a malformed name' => 'Core.Roles.View',
    'two segments' => 'core.roles',
]);

it('reads a declaration the route excludes as no declaration at all', function (): void {
    // Excluding the check must not be a way to pass it. gatherMiddleware() does
    // not subtract exclusions itself, which is why RouteDeclarations does.
    $route = t7Route([RequirePermission::ALIAS.':core.roles.view'], [RequirePermission::ALIAS]);

    expect(RouteDeclarations::declarationsOn($route))->toBe([])
        ->and(t7Declarations()->refusalFor($route))->toBe(DeclarationRefusal::Missing);
});

it('reads an exclusion written as the middleware class', function (): void {
    $route = t7Route([PublicRoute::ALIAS], [PublicRoute::class]);

    expect(t7Declarations()->refusalFor($route))->toBe(DeclarationRefusal::Missing);
});

it('drops an ots.can declaration however the exclusion is spelt', function (string $excluded): void {
    // Three spellings of the same intent, against the same declaration. The last
    // one carries a different permission on purpose: the subtraction is on the
    // alias and discards the arguments, which is stricter than Laravel's own
    // exclusion matching and fails closed. A route whose exclusions mention an
    // access alias at all is refused.
    $route = t7Route([RequirePermission::ALIAS.':core.roles.view'], [$excluded]);

    expect(RouteDeclarations::declarationsOn($route))->toBe([])
        ->and(t7Declarations()->refusalFor($route))->toBe(DeclarationRefusal::Missing);
})->with([
    'the middleware class' => [RequirePermission::class],
    'the alias' => [RequirePermission::ALIAS],
    'the alias with its own permission' => [RequirePermission::ALIAS.':core.roles.view'],
    'the alias with another permission' => [RequirePermission::ALIAS.':core.roles.other'],
]);

it('reads a declaration written as the middleware class', function (): void {
    expect(t7Declarations()->refusalFor(t7Route([RequirePermission::class.':core.roles.view'])))->toBeNull();
});

it('names the permission a route declares', function (): void {
    expect(t7Declarations()->permissionFor(t7Route([RequirePermission::ALIAS.':core.memberships.view'])))
        ->toBe('core.memberships.view')
        ->and(t7Declarations()->permissionFor(t7Route([PublicRoute::ALIAS])))->toBeNull()
        ->and(t7Declarations()->permissionFor(t7Route([])))->toBeNull();
});

it('exempts the health endpoint and nothing that looks like it', function (string $uri, bool $exempt): void {
    expect(RouteDeclarations::isExempt(t7Route([], [], $uri)))->toBe($exempt);
})->with([
    'the health endpoint' => ['up', true],
    'a path under it' => ['up/x', false],
    'the same path in capitals' => ['UP', false],
    'a path that starts with it' => ['upload', false],
    'the root' => ['/', false],
]);

it('refuses an undeclared route that is not the health endpoint', function (): void {
    expect(t7Declarations()->refusalFor(t7Route([], [], 'up/x')))->toBe(DeclarationRefusal::Missing);
});

it('accepts the health endpoint with no declaration', function (): void {
    expect(t7Declarations()->refusalFor(t7Route([], [], 'up')))->toBeNull();
});

it('finds the declarations in a flat middleware list', function (): void {
    // What the checker asks of every middleware group and of the global stack.
    expect(RouteDeclarations::declarationAliasesIn(['web', PublicRoute::ALIAS, 'ots.tenant']))
        ->toBe([PublicRoute::ALIAS])
        ->and(RouteDeclarations::declarationAliasesIn([RequirePermission::ALIAS.':core.roles.view']))
        ->toBe([RequirePermission::ALIAS])
        ->and(RouteDeclarations::declarationAliasesIn(['web', 'ots.tenant']))->toBe([])
        // A closure or an object in a middleware list declares nothing, and must
        // not be read as a string.
        ->and(RouteDeclarations::declarationAliasesIn([static fn (): bool => true, new stdClass]))->toBe([]);
});

it('names the four aliases, and only those four', function (): void {
    // Three until task T10, which added `ots.practice` for a route that runs on
    // a practice host with nobody signed in. The order is the order a reader of
    // the rule meets them, and the list is pinned so that a fifth is a visible
    // diff rather than a silent widening of what a route may say.
    expect(RouteDeclarations::aliases())
        ->toBe(['ots.public', 'ots.central', 'ots.practice', 'ots.can']);
});

it('refuses an ots.practice mode it does not offer', function (string $declaration): void {
    // The alias takes no argument, or the one mode PracticeRoute::modes() names.
    // A misspelling must fail closed for the reason the central case gives, with
    // the consequences swapped round: read as a bare ots.practice it would ask a
    // handoff route for the identity the handoff is about to create, and read as
    // guest it would open a practice page to anybody who can reach the host.
    expect(t7Declarations()->refusalFor(t7Route([$declaration])))
        ->toBe(DeclarationRefusal::UnknownPracticeMode);
})->with([
    'a misspelling' => [PracticeRoute::ALIAS.':gust'],
    'an empty mode' => [PracticeRoute::ALIAS.':'],
    'two modes' => [PracticeRoute::ALIAS.':guest,guest'],
    'a central mode on the practice alias' => [PracticeRoute::ALIAS.':pending'],
]);

it('accepts both ots.practice modes', function (string $declaration): void {
    expect(t7Declarations()->refusalFor(t7Route([$declaration])))->toBeNull();
})->with([
    'the bare alias' => [PracticeRoute::ALIAS],
    'the guest mode' => [PracticeRoute::ALIAS.':'.PracticeRoute::GUEST_MODE],
]);

it('reads the practice alias from the middleware class too', function (): void {
    // Both spellings, because `withoutMiddleware()` and a hand-written group may
    // name either and a rule that read only one could be stepped around by using
    // the other.
    expect(RouteDeclarations::declarationAliasesIn([PracticeRoute::class]))
        ->toBe([PracticeRoute::ALIAS]);
});

it('refuses an ots.central mode it does not offer', function (string $declaration): void {
    // The alias takes no argument, or one of the modes CentralRoute::modes()
    // names: `guest` (task T9) and `pending` (task T12). A misspelling must fail
    // closed rather than being read as any of them: as a bare ots.central it
    // would lock a sign-in screen nobody could then reach, and as guest it would
    // unlock a screen that wanted an identity or a pending second factor.
    expect(t7Declarations()->refusalFor(t7Route([$declaration])))
        ->toBe(DeclarationRefusal::UnknownCentralMode);
})->with([
    'a misspelling' => [CentralRoute::ALIAS.':gust'],
    'a misspelt pending' => [CentralRoute::ALIAS.':pendng'],
    'an empty mode' => [CentralRoute::ALIAS.':'],
    'two modes' => [CentralRoute::ALIAS.':guest,guest'],
    'guest and something else' => [CentralRoute::ALIAS.':guest,admin'],
    'guest and pending together' => [CentralRoute::ALIAS.':guest,pending'],
    'a permission name on the wrong alias' => [CentralRoute::ALIAS.':core.roles.view'],
]);

it('names the central modes in one place, which both readers use', function (): void {
    // The vocabulary the check command validates and the vocabulary the
    // middleware enforces are one list, so they cannot drift apart.
    expect(CentralRoute::modes())->toBe(['guest', 'pending']);
});

it('reads an ots.central mode written on the middleware class', function (): void {
    // Both spellings are read, for the reason the alias and the class are both
    // read everywhere else here: a rule that saw only one could be stepped
    // around by using the other.
    expect(t7Declarations()->refusalFor(t7Route([CentralRoute::class.':gust'])))
        ->toBe(DeclarationRefusal::UnknownCentralMode)
        ->and(t7Declarations()->refusalFor(t7Route([CentralRoute::class.':guest'])))->toBeNull();
});
