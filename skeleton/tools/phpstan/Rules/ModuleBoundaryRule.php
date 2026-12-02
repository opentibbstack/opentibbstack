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
 * A module reaches another module only through its published surface.
 *
 * Deptrac cannot check this: layer names are static, so every module shares one
 * ModuleInternal layer, and Deptrac allows dependencies inside a layer. The
 * module name is read from the namespace here instead, so the rule holds for
 * modules that do not exist yet, including third-party ones.
 *
 * Decision 0014 section 5, AGENTS.md rule 24.
 *
 * Declared over Node rather than ClassLike so the instanceof check below stays a
 * real check: with the narrower generic, analysis at level max reports it as
 * always true and the rule would rely on the annotation for its own safety.
 *
 * @implements Rule<Node>
 */
final class ModuleBoundaryRule implements Rule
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

        $module = PackageSurface::module($node->namespacedName->toString());

        if ($module === null) {
            return [];
        }

        $errors = [];
        $reported = [];

        foreach (ReferencedClasses::inside($node) as $reference) {
            $otherModule = PackageSurface::module($reference['class']);

            if ($otherModule === null || $otherModule === $module) {
                continue;
            }

            if (PackageSurface::isPublicInModule($reference['class'], $otherModule)) {
                continue;
            }

            $key = $reference['class'].':'.$reference['line'];

            if (isset($reported[$key])) {
                continue;
            }

            $reported[$key] = true;

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Module %s must not use %s: it is internal to module %s. Reach another module only through its Contracts, Facades, Events, Enums, Exceptions, Casts, Models\Concerns, Models\Landlord or Models\Tenant namespaces.',
                $module,
                $reference['class'],
                $otherModule,
            ))
                ->identifier('ots.moduleBoundary')
                ->line($reference['line'])
                ->build();
        }

        return $errors;
    }
}
