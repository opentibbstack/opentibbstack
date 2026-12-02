<?php

declare(strict_types=1);

/*
 * Deptrac fixtures for the app layers (decision 0014). See Core.php for how
 * these fixtures are read and run.
 *
 * Plain App may use both sides of the model API, so AppUsesLandlordModels and
 * AppUsesTenantModels are both allowed. What is not allowed is one class holding
 * both sides, and that is the PHPStan rule ots.landlordTenantMix, not a layer
 * rule. App\Landlord and App\Tenant are an optional convention, and each of them
 * is held to one side.
 */

namespace App\Fixture {
    use App\Landlord\Fixture\AppLandlordTarget;
    use App\Tenant\Fixture\AppTenantTarget;
    use OpenTibbStack\Core\Models\Landlord\Fixture\CoreLandlordTarget;
    use OpenTibbStack\Core\Models\Tenant\Fixture\CoreTenantTarget;
    use OpenTibbStack\Core\Tenancy\Fixture\CoreInternalTarget;
    use OpenTibbStack\Modules\Alpha\Models\Landlord\Fixture\AlphaLandlordTarget;
    use OpenTibbStack\Modules\Alpha\Models\Tenant\Fixture\AlphaTenantTarget;

    final class AppUsesLandlordModels
    {
        public function __construct(
            private readonly CoreLandlordTarget $central,
            private readonly AlphaLandlordTarget $moduleCentral,
        ) {}
    }

    final class AppUsesTenantModels
    {
        public function __construct(
            private readonly CoreTenantTarget $record,
            private readonly AlphaTenantTarget $moduleRecord,
        ) {}
    }

    final class AppUsesSideNamespaces
    {
        public function __construct(
            private readonly AppLandlordTarget $central,
            private readonly AppTenantTarget $tenant,
        ) {}
    }

    final class AppReachesCoreInternal
    {
        // EXPECT-VIOLATION: App on CoreInternal
        public function __construct(
            private readonly CoreInternalTarget $internal,
        ) {}
    }
}

namespace App\Landlord\Fixture {
    use OpenTibbStack\Core\Models\Landlord\Fixture\CoreLandlordTarget;
    use OpenTibbStack\Core\Models\Tenant\Fixture\CoreTenantTarget;

    final class AppLandlordTarget {}

    final class AppLandlordUsesLandlordModels
    {
        public function __construct(
            private readonly CoreLandlordTarget $central,
        ) {}
    }

    final class AppLandlordReachesTenantModel
    {
        // EXPECT-VIOLATION: AppLandlord on CoreTenantModels
        public function __construct(
            private readonly CoreTenantTarget $record,
        ) {}
    }
}

namespace App\Tenant\Fixture {
    use OpenTibbStack\Core\Models\Landlord\Fixture\CoreLandlordTarget;
    use OpenTibbStack\Core\Models\Tenant\Fixture\CoreTenantTarget;

    final class AppTenantTarget {}

    final class AppTenantUsesTenantModels
    {
        public function __construct(
            private readonly CoreTenantTarget $record,
        ) {}
    }

    final class AppTenantReachesLandlordModel
    {
        // EXPECT-VIOLATION: AppTenant on CoreLandlordModels
        public function __construct(
            private readonly CoreLandlordTarget $central,
        ) {}
    }
}
