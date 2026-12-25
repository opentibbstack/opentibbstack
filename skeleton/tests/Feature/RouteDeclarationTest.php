<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RouteDeclarationInvalid;
use Tests\Fixtures\Controllers\DeclaringController;
use Tests\Fixtures\Controllers\UndeclaredController;

/*
 * Deny by default, over real requests (Phase 2 deliverable 10, acceptance check
 * "a route with no declared permission is refused", task T7).
 *
 * `RouteDeclarationsTest` in the core package proves what the parser decides.
 * This file proves the half a parser cannot: that an undeclared route really is
 * refused by a request, before its handler runs, whatever middleware group it is
 * in and whether its declaration is on the route or on its controller.
 *
 * Every probe records whether its handler was entered, because "refused" means
 * the handler never ran — a 404 from a handler that already read a row is not a
 * refusal.
 *
 * No database and no tenant: the refusal happens on the router's own
 * RouteMatched event, before the pipeline is built, so nothing here needs
 * either. The requests go to the central host, which is what phpunit.xml's
 * APP_URL resolves a relative URI to.
 */

beforeEach(function (): void {
    $GLOBALS['ots_t7_handler_reached'] = false;
});

/**
 * A probe that records being entered, so a test can tell a refusal from a 404
 * produced by a handler.
 */
function t7Handler(): Closure
{
    return static function (): string {
        $GLOBALS['ots_t7_handler_reached'] = true;

        return 'handler';
    };
}

function t7HandlerReached(): bool
{
    return $GLOBALS['ots_t7_handler_reached'] === true;
}

it('serves a route that declares exactly one rule', function (): void {
    Route::middleware(PublicRoute::ALIAS)->get('/t7/public', t7Handler());

    $this->get('/t7/public')->assertOk()->assertSee('handler');

    expect(t7HandlerReached())->toBeTrue();
});

it('refuses a route that declares nothing, with the neutral page', function (): void {
    Route::get('/t7/undeclared', t7Handler());

    $response = $this->get('/t7/undeclared');

    // Byte-identical to every other neutral answer: a misconfigured route tells
    // a stranger nothing about itself, not even that it is misconfigured.
    $response->assertNotFound()
        ->assertSee('This address does not exist', escape: false)
        ->assertDontSee('ots.public')
        ->assertDontSee('declare', escape: false);

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses an undeclared route in no middleware group at all', function (): void {
    // The case a group middleware could never catch, and the reason the check is
    // on RouteMatched: a route registered outside every group still meets it.
    Route::withoutMiddleware('web')->get('/t7/groupless', t7Handler());

    $this->get('/t7/groupless')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses an undeclared route under the api prefix as JSON', function (): void {
    Route::get('/api/t7/undeclared', t7Handler());

    $this->getJson('/api/t7/undeclared')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses a route that declares two rules', function (): void {
    Route::middleware([PublicRoute::ALIAS, RequirePermission::ALIAS.':core.roles.view'])
        ->get('/t7/two', t7Handler());

    $this->get('/t7/two')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses a route whose permission the installed code does not offer', function (): void {
    Route::middleware(RequirePermission::ALIAS.':core.roles.veiw')->get('/t7/typo', t7Handler());

    $this->get('/t7/typo')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses ots.can with no permission name and with a list', function (string $declaration): void {
    Route::middleware($declaration)->get('/t7/arity', t7Handler());

    $this->get('/t7/arity')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
})->with([
    'no name' => [RequirePermission::ALIAS.':'],
    'two names' => [RequirePermission::ALIAS.':core.roles.view,core.roles.manage'],
]);

it('treats a declaration the route excludes as no declaration', function (): void {
    // Excluding the check must not be a way to pass it.
    Route::middleware(RequirePermission::ALIAS.':core.roles.view')
        ->withoutMiddleware(RequirePermission::ALIAS)
        ->get('/t7/excluded', t7Handler());

    $this->get('/t7/excluded')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses an ots.can route however its exclusion is spelt', function (string $excluded): void {
    // Over a real request, for each spelling. The last case excludes a different
    // permission from the one declared: the subtraction is on the alias and
    // discards the arguments, which is stricter than Laravel's own exclusion
    // matching, fails closed, and is intended.
    Route::middleware(RequirePermission::ALIAS.':core.roles.view')
        ->withoutMiddleware($excluded)
        ->get('/t7/excluded-spelling', t7Handler());

    $this->get('/t7/excluded-spelling')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
})->with([
    'the middleware class' => [RequirePermission::class],
    'the alias with its own permission' => [RequirePermission::ALIAS.':core.roles.view'],
    'the alias with another permission' => [RequirePermission::ALIAS.':core.roles.other'],
]);

it('reads a declaration that only the controller carries', function (): void {
    // "Routes and controllers" is one mechanism: gatherMiddleware() merges the
    // controller's own middleware, so a controller that declares for all its
    // actions is read exactly as a route that declares for itself.
    Route::get('/t7/controller', [DeclaringController::class, 'show']);

    $this->get('/t7/controller')->assertOk()->assertSee('declared');
});

it('refuses a controller action that declares nothing', function (): void {
    Route::get('/t7/controller-undeclared', [UndeclaredController::class, 'show']);

    $this->get('/t7/controller-undeclared')->assertNotFound();
});

it('serves the health endpoint, which declares nothing', function (): void {
    // The one exemption, by exact URI. It is Laravel's own route, registered by
    // withRouting() rather than by anything that could declare an alias.
    $this->get('/up')->assertOk();
});

it('refuses a path that only looks like the health endpoint', function (string $uri): void {
    Route::get($uri, t7Handler());

    $this->get($uri)->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
})->with([
    'a path under it' => ['/up/x'],
    'a path that starts with it' => ['/upload'],
]);

it('reports the defect for an operator, naming the route and nothing else', function (): void {
    Route::get('/t7/reported', t7Handler());

    // The one refusal in OTS that an operator must see: the same defect is in
    // every deployment of that release. The message names the method, the URI
    // and what is wrong — no identity, no tenant, no role.
    $this->withoutExceptionHandling();

    try {
        $this->get('/t7/reported');

        $thrown = null;
    } catch (RouteDeclarationInvalid $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RouteDeclarationInvalid::class)
        ->and($thrown?->getMessage())->toContain('t7/reported')
        ->and($thrown?->getMessage())->toContain('declares no access rule');
});

it('declares the welcome page rather than leaving it out', function (): void {
    // The one route the application ships. "Open to everyone" is something
    // somebody wrote, not a declaration somebody forgot.
    $welcome = collect(Route::getRoutes()->getRoutes())
        ->first(static fn (Illuminate\Routing\Route $registered): bool => $registered->uri() === '/');

    expect($welcome)->not->toBeNull()
        ->and($welcome?->gatherMiddleware())->toContain(PublicRoute::ALIAS);

    $this->get('/')->assertOk();
});

it('sends a central route with no identity to the sign-in screen', function (): void {
    // Until task T9 this answered the neutral page, because there was no
    // sign-in route to send anybody to. There is one now, and this is the one
    // refusal of the five that is a redirect: the request is on a central host,
    // where the sign-in screen is reachable anyway, so a redirect tells a
    // stranger nothing they could not learn by asking for /sign-in.
    Route::middleware(CentralRoute::ALIAS)->get('/t7/central', t7Handler());

    $this->get('/t7/central')->assertRedirect('/sign-in');

    expect(t7HandlerReached())->toBeFalse();
});

it('answers a central route with no identity with the neutral page for JSON', function (): void {
    // A redirect to an HTML form is not an answer an API client can use, and a
    // second shape of refusal is a second thing to keep identical.
    Route::middleware(CentralRoute::ALIAS)->get('/api/t7/central', t7Handler());

    $this->getJson('/api/t7/central')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);

    expect(t7HandlerReached())->toBeFalse();
});

it('refuses a central route whose mode it does not offer', function (string $declaration): void {
    // ots.central takes no argument, or one of guest and pending. A misspelling
    // must not be read as any of them: as a bare ots.central it would lock a
    // sign-in screen nobody could then reach, and as guest it would unlock a
    // screen that wanted an identity or a pending second factor.
    Route::middleware($declaration)->get('/t7/mode', t7Handler());

    $this->get('/t7/mode')->assertNotFound();

    expect(t7HandlerReached())->toBeFalse();
})->with([
    'a misspelling' => [CentralRoute::ALIAS.':gust'],
    'a misspelt pending' => [CentralRoute::ALIAS.':pendng'],
    'an empty mode' => [CentralRoute::ALIAS.':'],
    'two modes' => [CentralRoute::ALIAS.':guest,guest'],
    'guest and pending together' => [CentralRoute::ALIAS.':guest,pending'],
]);

it('serves a central route declared guest to nobody at all', function (): void {
    Route::middleware(CentralRoute::ALIAS.':'.CentralRoute::GUEST_MODE)->get('/t7/guest', t7Handler());

    $this->get('/t7/guest')->assertOk()->assertSee('handler');

    expect(t7HandlerReached())->toBeTrue();
});
