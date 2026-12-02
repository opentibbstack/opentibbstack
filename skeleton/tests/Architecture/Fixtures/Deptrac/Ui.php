<?php

declare(strict_types=1);

/*
 * Deptrac fixtures for the Ui layer (decision 0014). See Core.php for how these
 * fixtures are read and run.
 */

namespace OpenTibbStack\Ui\Fixture {
    use OpenTibbStack\Core\Casts\Fixture\CoreCastTarget;
    use OpenTibbStack\Core\Contracts\Fixture\CorePublicTarget;
    use OpenTibbStack\Core\Models\Tenant\Fixture\CoreTenantTarget;
    use OpenTibbStack\Core\Tenancy\Fixture\CoreInternalTarget;

    final class UiTarget {}

    /**
     * Allowed: components take the published contract, enum and cast surface.
     */
    final class UiUsesCorePublic
    {
        public function __construct(
            private readonly CorePublicTarget $contract,
            private readonly CoreCastTarget $cast,
        ) {}
    }

    final class UiReachesCoreInternal
    {
        // EXPECT-VIOLATION: Ui on CoreInternal
        public function __construct(
            private readonly CoreInternalTarget $internal,
        ) {}
    }

    /**
     * Components never take models: record data arrives as contracts, enums,
     * DTOs or arrays assembled by the caller.
     */
    final class UiReachesTenantModel
    {
        // EXPECT-VIOLATION: Ui on CoreTenantModels
        public function __construct(
            private readonly CoreTenantTarget $record,
        ) {}
    }
}
