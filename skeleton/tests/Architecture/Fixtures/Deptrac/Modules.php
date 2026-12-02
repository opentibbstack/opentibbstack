<?php

declare(strict_types=1);

/*
 * Deptrac fixtures for the module layers (decision 0014). See Core.php for how
 * these fixtures are read and run.
 *
 * Two modules, Alpha and Beta, because the interesting case is one module
 * reaching into another. Deptrac cannot see that case at all: both modules sit
 * in the same ModuleInternal layer, and dependencies inside one layer are
 * allowed. AlphaReachesBetaInternal below records that gap, and the PHPStan rule
 * ots.moduleBoundary is what closes it.
 */

namespace OpenTibbStack\Modules\Alpha\Contracts\Fixture {
    interface AlphaPublicTarget {}
}

namespace OpenTibbStack\Modules\Alpha\Models\Landlord\Fixture {
    final class AlphaLandlordTarget {}
}

namespace OpenTibbStack\Modules\Alpha\Models\Tenant\Fixture {
    use OpenTibbStack\Core\Models\Landlord\Fixture\CoreLandlordTarget;

    final class AlphaTenantTarget {}

    /**
     * A module's tenant models may use core tenant models, never the landlord
     * side.
     */
    final class AlphaTenantModelReachesCoreLandlordModel
    {
        // EXPECT-VIOLATION: ModuleTenantModels on CoreLandlordModels
        public function __construct(
            private readonly CoreLandlordTarget $central,
        ) {}
    }
}

namespace OpenTibbStack\Modules\Alpha\Internal\Fixture {
    use OpenTibbStack\Core\Contracts\Fixture\CorePublicTarget;
    use OpenTibbStack\Core\Tenancy\Fixture\CoreInternalTarget;
    use OpenTibbStack\Modules\Alpha\Contracts\Fixture\AlphaPublicTarget;
    use OpenTibbStack\Modules\Alpha\Models\Tenant\Fixture\AlphaTenantTarget;
    use OpenTibbStack\Modules\Beta\Internal\Fixture\BetaInternalTarget;
    use OpenTibbStack\Ui\Fixture\UiTarget;

    final class AlphaInternalTarget {}

    /**
     * Allowed: core public surface, the component set, the module's own public
     * surface and its own models.
     */
    final class AlphaUsesAllowedSurface
    {
        public function __construct(
            private readonly CorePublicTarget $contract,
            private readonly UiTarget $component,
            private readonly AlphaPublicTarget $own,
            private readonly AlphaTenantTarget $record,
        ) {}
    }

    final class AlphaReachesCoreInternal
    {
        // EXPECT-VIOLATION: ModuleInternal on CoreInternal
        public function __construct(
            private readonly CoreInternalTarget $internal,
        ) {}
    }

    /**
     * No marker on purpose: Deptrac allows this, because both classes are in
     * ModuleInternal. The same dependency is reported as ots.moduleBoundary by
     * the PHPStan fixtures in tests/Architecture/Fixtures/Phpstan.
     */
    final class AlphaReachesBetaInternal
    {
        public function __construct(
            private readonly BetaInternalTarget $other,
        ) {}
    }
}

namespace OpenTibbStack\Modules\Beta\Internal\Fixture {
    final class BetaInternalTarget {}
}
