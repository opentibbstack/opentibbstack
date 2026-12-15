<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;

/*
 * The identity models stay landlord models (AGENTS.md rules 5 and 6,
 * decision 0014 section 1, Phase 2 task T1).
 *
 * A central identity that followed the default connection would be read out of
 * whichever tenant database happened to be current, which is the isolation break
 * this test exists to make impossible to introduce quietly. Both models take
 * their connection from the multitenancy configuration through
 * `UsesLandlordConnection`, exactly as the tenant record and the audit entry do,
 * so neither follows the default connection and neither follows a current
 * tenant.
 *
 * No database is touched: what is asserted is which connection the models name.
 * The stronger claim — that an identity read while tenant A is current is still
 * read from the landlord database — needs a real tenant database behind it and
 * belongs with the first task that puts an identity and a tenant in one request.
 */

it('names the landlord connection', function (string $model): void {
    /** @var Model $instance */
    $instance = new $model;

    expect($instance->getConnectionName())->toBe(LandlordMigrations::CONNECTION);
})->with([
    Identity::class,
    IdentityTenant::class,
]);

it('does not follow the default connection', function (string $model): void {
    // The property that matters. `UsesLandlordConnection` resolves the name from
    // the multitenancy configuration rather than from whatever the application's
    // default happens to be at the moment the model is built, so moving the
    // default moves nothing here.
    $originalDefault = config('database.default');

    config(['database.default' => 'some-other-connection']);

    try {
        /** @var Model $instance */
        $instance = new $model;

        expect($instance->getConnectionName())->toBe(LandlordMigrations::CONNECTION);
    } finally {
        config(['database.default' => $originalDefault]);
    }
})->with([
    Identity::class,
    IdentityTenant::class,
]);

it('lives in the landlord model namespace', function (string $model): void {
    // Decision 0014 section 1 fixes where a model lives, and the architecture
    // checkers read the namespace: Deptrac places the class in
    // CoreLandlordModels, and ots.landlordTenantMix reads both namespaces to
    // refuse a class that holds both sides. A landlord model in the wrong
    // namespace is invisible to both.
    expect($model)->toStartWith('OpenTibbStack\Core\Models\Landlord\\');
})->with([
    Identity::class,
    IdentityTenant::class,
]);

it('reaches no tenant model', function (): void {
    // AGENTS.md rule 6, the half no namespace can prove: a membership joins an
    // identity to a tenant *record*, which is a landlord model. There is no
    // tenant-side row for an identity at all — no shadow user — so neither of
    // these classes has anything to say to a tenant model, and the Phase 2 role
    // assignment that does live in a tenant database carries a bare identity id
    // with no foreign key back.
    expect(class_exists('OpenTibbStack\Core\Models\Tenant\Identity'))->toBeFalse()
        ->and(is_a(Tenant::class, Model::class, true))->toBeTrue()
        ->and((new Tenant)->getConnectionName())->toBe(LandlordMigrations::CONNECTION);
});

it('writes no table name by hand beyond its own', function (string $model, string $table): void {
    // AGENTS.md rule 5: a tenant database or connection is never named by hand.
    // These two name their own table through a constant, which is what the
    // migrations and the tests read as well, so the name exists once.
    /** @var Model $instance */
    $instance = new $model;

    expect($instance->getTable())->toBe($table);
})->with([
    [Identity::class, Identity::TABLE],
    [IdentityTenant::class, IdentityTenant::TABLE],
]);
