<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Analysis\Rules;

use OpenTibbStack\Analysis\Support\PackageSurface;
use OpenTibbStack\Analysis\Support\ReferencedClasses;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * One class never holds both sides of the model API.
 *
 * The layer map has to let core internals, module internals and app code use
 * both the landlord and the tenant model namespaces, so the per-class check is
 * where AGENTS.md rule 6 is actually enforced. The error is reported on the
 * reference that completes the pair.
 *
 * The only exemption is OpenTibbStack\Core\Tenancy\*, which resolves and
 * switches tenants and therefore has to hold a landlord tenant record and a
 * tenant model together. Decision 0014 section 5.
 *
 * Declared over Node rather than ClassLike so the instanceof check below stays a
 * real check: with the narrower generic, analysis at level max reports it as
 * always true and the rule would rely on the annotation for its own safety.
 *
 * @implements Rule<Node>
 */
final class LandlordTenantMixRule implements Rule
{
    public function getNodeType(): string
    {
        return ClassLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof ClassLike || $node->namespacedName === null) {
            return [];
        }

        if (PackageSurface::isTenancyCode($node->namespacedName->toString())) {
            return [];
        }

        $landlord = null;
        $tenant = null;

        foreach (ReferencedClasses::inside($node) as $reference) {
            if ($landlord === null && PackageSurface::isLandlordModel($reference['class'])) {
                $landlord = $reference;
            } elseif ($tenant === null && PackageSurface::isTenantModel($reference['class'])) {
                $tenant = $reference;
            }

            if ($landlord === null || $tenant === null) {
                continue;
            }

            return [
                RuleErrorBuilder::message(sprintf(
                    'Class %s uses the landlord model %s and the tenant model %s. Landlord and tenant models never meet in one class: split the class, or move the work into the framework tenancy code.',
                    $node->namespacedName->toString(),
                    $landlord['class'],
                    $tenant['class'],
                ))
                    ->identifier('ots.landlordTenantMix')
                    ->line(max($landlord['line'], $tenant['line']))
                    ->build(),
            ];
        }

        return [];
    }
}
