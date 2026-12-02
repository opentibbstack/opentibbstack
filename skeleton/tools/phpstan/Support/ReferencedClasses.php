<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Analysis\Support;

use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeFinder;

/**
 * Every class name a class body mentions, in source order.
 *
 * Both rules in this directory work on a whole class at a time rather than on
 * single expressions: one needs to compare packages across references, the other
 * needs to see a landlord model and a tenant model in the same class. PHPStan
 * has already resolved names to fully-qualified ones by the time a rule runs, so
 * reading the resolved Name nodes out of the subtree is enough, and it covers
 * type hints, extends and implements, trait use, instantiation, static calls,
 * ::class constants, attributes and catch types alike.
 */
final class ReferencedClasses
{
    /**
     * @return list<array{class: string, line: int}>
     */
    public static function inside(Node $classLike): array
    {
        $names = (new NodeFinder)->find($classLike, static fn (Node $node): bool => $node instanceof FullyQualified);

        $references = [];

        foreach ($names as $name) {
            if (! $name instanceof FullyQualified) {
                continue;
            }

            $references[] = ['class' => $name->toString(), 'line' => $name->getStartLine()];
        }

        return $references;
    }
}
