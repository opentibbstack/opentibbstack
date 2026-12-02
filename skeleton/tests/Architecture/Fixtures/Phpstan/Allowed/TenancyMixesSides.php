<?php

declare(strict_types=1);

/*
 * Fixture: the one exemption from ots.landlordTenantMix. Code under
 * OpenTibbStack\Core\Tenancy resolves and switches tenants, so it has to hold a
 * landlord record and a tenant model in the same class.
 *
 * The body is the same as MixesSidesOutsideTenancy in
 * Banned/LandlordTenantMix.php. That one is reported and this one is not, which
 * is the proof that the exemption is tied to this namespace. Nothing in this
 * file may be reported. Never executed.
 */

namespace OpenTibbStack\Core\Tenancy\RuleFixture;

use OpenTibbStack\Core\Models\Landlord\RuleFixture\CentralPractice;
use OpenTibbStack\Core\Models\Tenant\RuleFixture\TenantRecord;

final class SwitchesTenantConnection
{
    public function __construct(
        private readonly CentralPractice $practice,
        private readonly TenantRecord $record,
    ) {}
}
