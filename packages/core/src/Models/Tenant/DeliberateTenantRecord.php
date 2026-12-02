<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Tenant;

use OpenTibbStack\Core\Models\Landlord\DeliberateLandlordRecord;

/**
 * Deliberately wrong code for the Phase 0 acceptance check: a tenant model that
 * imports a landlord model, which AGENTS.md rule 6 and decision 0014 forbid.
 *
 * Two checks must report it:
 *   - Deptrac: CoreTenantModels has no edge to CoreLandlordModels;
 *   - PHPStan ots.landlordTenantMix: one class holding both model sides.
 *
 * It is never merged.
 */
final class DeliberateTenantRecord
{
    public function __construct(
        private readonly DeliberateLandlordRecord $practice,
        private readonly DeliberateTenantSibling $sibling,
    ) {}

    public function practice(): DeliberateLandlordRecord
    {
        return $this->practice;
    }

    public function sibling(): DeliberateTenantSibling
    {
        return $this->sibling;
    }
}
