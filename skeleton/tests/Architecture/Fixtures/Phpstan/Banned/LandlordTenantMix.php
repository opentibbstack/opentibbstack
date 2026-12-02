<?php

declare(strict_types=1);

/*
 * Fixture: one class holding both sides of the model API (AGENTS.md rule 6,
 * decision 0014 section 5). The layer map has to allow core internals, module
 * internals and app code to use both namespaces, so this per-class rule is where
 * the ban actually lives. Never executed.
 *
 * MixesSidesOutsideTenancy below is the twin of
 * Allowed/TenancyMixesSides.php: same body, different namespace. One is
 * reported, the other is not, which is what proves the exemption is a namespace
 * exemption and nothing wider.
 *
 * The rule reports the reference that completes the pair, so the marker sits on
 * the second of the two model references.
 */

namespace OpenTibbStack\Core\Audit\RuleFixture\Banned {
    use OpenTibbStack\Core\Models\Landlord\RuleFixture\CentralPractice;
    use OpenTibbStack\Core\Models\Tenant\RuleFixture\TenantRecord;

    final class MixesSidesOutsideTenancy
    {
        public function __construct(
            private readonly CentralPractice $practice,
            private readonly TenantRecord $record, // EXPECT: ots.landlordTenantMix
        ) {}
    }
}

namespace App\RuleFixture\Banned {
    use OpenTibbStack\Core\Models\Landlord\RuleFixture\CentralPractice;
    use OpenTibbStack\Core\Models\Tenant\RuleFixture\TenantRecord;

    final class AppMixesSides
    {
        public function record(): TenantRecord
        {
            $practice = new CentralPractice; // EXPECT: ots.landlordTenantMix

            unset($practice);

            return new TenantRecord;
        }
    }
}

namespace OpenTibbStack\Modules\Alpha\Internal\RuleFixture\Banned {
    use OpenTibbStack\Modules\Alpha\Models\Landlord\RuleFixture\AlphaCentral;
    use OpenTibbStack\Modules\Alpha\Models\Tenant\RuleFixture\AlphaRecord;

    final class ModuleMixesItsOwnSides
    {
        public function __construct(
            private readonly AlphaCentral $central,
            private readonly AlphaRecord $record, // EXPECT: ots.landlordTenantMix
        ) {}
    }
}
