<?php

declare(strict_types=1);

/*
 * Deptrac fixtures for the core layers (decision 0014). Analysed only by
 * deptrac-fixtures.yaml, from tests/Architecture/DeptracFixtureTest.php, and
 * never executed or autoloaded.
 *
 * Each file holds one namespace block per layer, so one file covers a package
 * without needing a directory per fixture class.
 *
 * A class with a "// EXPECT-VIOLATION: <FromLayer> on <ToLayer>" marker must be
 * reported by Deptrac with that layer pair. A class without a marker must not be
 * reported at all.
 */

namespace OpenTibbStack\Core\Contracts\Fixture {
    use OpenTibbStack\Core\Models\Tenant\Fixture\CoreTenantTarget;
    use OpenTibbStack\Core\Tenancy\Fixture\CoreInternalTarget;

    interface CorePublicTarget {}

    /**
     * Published core surface may name core models, but never core internals.
     */
    final class CorePublicReachesCoreInternal
    {
        // EXPECT-VIOLATION: CorePublic on CoreInternal
        public function __construct(
            private readonly CoreInternalTarget $internal,
        ) {}
    }

    /**
     * Allowed: an event-shaped class carrying one side of the model API.
     */
    final class CorePublicUsesTenantModel
    {
        public function __construct(
            private readonly CoreTenantTarget $record,
        ) {}
    }
}

namespace OpenTibbStack\Core\Casts\Fixture {
    final class CoreCastTarget {}
}

namespace OpenTibbStack\Core\Models\Concerns\Fixture {
    trait CoreConcernTarget {}
}

namespace OpenTibbStack\Core\Models\Landlord\Fixture {
    use OpenTibbStack\Ui\Fixture\UiTarget;

    class CoreLandlordTarget {}

    /**
     * Models never reach into the component set.
     */
    final class LandlordModelReachesUi
    {
        // EXPECT-VIOLATION: CoreLandlordModels on Ui
        public function __construct(
            private readonly UiTarget $component,
        ) {}
    }
}

namespace OpenTibbStack\Core\Models\Tenant\Fixture {
    use OpenTibbStack\Core\Casts\Fixture\CoreCastTarget;
    use OpenTibbStack\Core\Models\Concerns\Fixture\CoreConcernTarget;
    use OpenTibbStack\Core\Models\Landlord\Fixture\CoreLandlordTarget;
    use OpenTibbStack\Core\Tenancy\Fixture\CoreInternalTarget;

    class CoreTenantTarget {}

    /**
     * Allowed: a tenant model using the public cast and concern surface and a
     * core internal service.
     */
    final class TenantModelUsesConcernAndInternal
    {
        use CoreConcernTarget;

        public function __construct(
            private readonly CoreCastTarget $cast,
            private readonly CoreInternalTarget $internal,
        ) {}
    }

    /**
     * The landlord and tenant model sides never meet, at layer level or in one
     * class (AGENTS.md rule 6).
     */
    final class TenantModelReachesLandlordModel
    {
        // EXPECT-VIOLATION: CoreTenantModels on CoreLandlordModels
        public function __construct(
            private readonly CoreLandlordTarget $central,
        ) {}
    }
}

namespace OpenTibbStack\Core\Tenancy\Fixture {
    final class CoreInternalTarget {}
}
