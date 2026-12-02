<?php

declare(strict_types=1);

/*
 * Fixture: what a module is allowed to do. One module may use another module's
 * published surface, and its own internals without limit, and either side of the
 * model API as long as one class stays on one side.
 *
 * Nothing in this file may be reported. Never executed.
 */

namespace OpenTibbStack\Modules\Alpha\Internal\RuleFixture\Allowed;

use OpenTibbStack\Core\Casts\RuleFixture\EncryptedCast;
use OpenTibbStack\Core\Models\Landlord\RuleFixture\CentralPractice;
use OpenTibbStack\Core\Models\Tenant\RuleFixture\TenantRecord;
use OpenTibbStack\Modules\Alpha\Internal\RuleFixture\AlphaInternalService;
use OpenTibbStack\Modules\Alpha\Models\Landlord\RuleFixture\AlphaCentral;
use OpenTibbStack\Modules\Alpha\Models\Tenant\RuleFixture\AlphaRecord;
use OpenTibbStack\Modules\Beta\Casts\RuleFixture\BetaCast;
use OpenTibbStack\Modules\Beta\Contracts\RuleFixture\BetaContract;
use OpenTibbStack\Modules\Beta\Events\RuleFixture\BetaHappened;
use OpenTibbStack\Modules\Beta\Models\Concerns\RuleFixture\BetaConcern;
use OpenTibbStack\Modules\Beta\Models\Tenant\RuleFixture\BetaRecord;

final class UsesOtherModulePublicSurface implements BetaContract
{
    use BetaConcern;

    public function __construct(
        private readonly BetaCast $cast,
        private readonly BetaRecord $otherRecord,
        private readonly AlphaRecord $ownRecord,
    ) {}

    public function announce(): BetaHappened
    {
        return new BetaHappened;
    }
}

final class UsesOwnInternals
{
    public function __construct(
        private readonly AlphaInternalService $service,
    ) {}
}

final class UsesLandlordSideOnly
{
    public function __construct(
        private readonly AlphaCentral $central,
        private readonly CentralPractice $practice,
    ) {}
}

final class UsesTenantSideOnly
{
    public function __construct(
        private readonly TenantRecord $record,
        private readonly EncryptedCast $cast,
    ) {}
}
