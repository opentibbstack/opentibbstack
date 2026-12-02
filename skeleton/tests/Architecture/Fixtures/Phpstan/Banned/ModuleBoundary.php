<?php

declare(strict_types=1);

/*
 * Fixture: one module reaching into another module's internals (decision 0014
 * section 5, AGENTS.md rule 24). Deptrac allows this, because both classes sit
 * in the ModuleInternal layer, so ots.moduleBoundary is the only check that sees
 * it. Never executed.
 *
 * Every line carrying an EXPECT marker must be reported with the identifier the
 * marker names, and no other line may be reported at all.
 */

namespace OpenTibbStack\Modules\Alpha\Internal\RuleFixture\Banned;

use OpenTibbStack\Modules\Beta\Internal\RuleFixture\BetaInternalService;
use OpenTibbStack\Modules\Beta\Internal\RuleFixture\BetaRepository;

final class ReachesOtherModuleInternals
{
    public function __construct(
        private readonly BetaInternalService $service, // EXPECT: ots.moduleBoundary
    ) {}

    public function repository(): BetaRepository // EXPECT: ots.moduleBoundary
    {
        return new BetaRepository; // EXPECT: ots.moduleBoundary
    }

    public function serviceName(): string
    {
        return BetaInternalService::class; // EXPECT: ots.moduleBoundary
    }
}
