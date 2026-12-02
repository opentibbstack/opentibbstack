<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Tenant;

/**
 * Deliberately wrong code for the Phase 0 acceptance check.
 *
 * The tenant side of the pair, so the offending class below holds a tenant
 * model and a landlord model at once and trips the PHPStan rule as well as the
 * Deptrac layer rule. It is never merged.
 */
final class DeliberateTenantSibling {}
