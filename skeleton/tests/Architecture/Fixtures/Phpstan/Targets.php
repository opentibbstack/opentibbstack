<?php

declare(strict_types=1);

/*
 * Dependency targets for the custom-rule fixtures (decision 0014). Analysed only
 * by phpstan-architecture-fixtures.neon, from
 * tests/Architecture/ArchitectureRulesFixtureTest.php, and never executed or
 * autoloaded.
 *
 * Nothing here references anything, so no target may be reported by either
 * rule. The fixture test asserts that.
 */

namespace OpenTibbStack\Core\Models\Landlord\RuleFixture {
    class CentralPractice {}
}

namespace OpenTibbStack\Core\Models\Tenant\RuleFixture {
    class TenantRecord {}
}

namespace OpenTibbStack\Core\Casts\RuleFixture {
    final class EncryptedCast {}
}

namespace OpenTibbStack\Modules\Alpha\Models\Landlord\RuleFixture {
    final class AlphaCentral {}
}

namespace OpenTibbStack\Modules\Alpha\Models\Tenant\RuleFixture {
    final class AlphaRecord {}
}

namespace OpenTibbStack\Modules\Alpha\Internal\RuleFixture {
    final class AlphaInternalService {}
}

namespace OpenTibbStack\Modules\Beta\Contracts\RuleFixture {
    interface BetaContract {}
}

namespace OpenTibbStack\Modules\Beta\Events\RuleFixture {
    final class BetaHappened {}
}

namespace OpenTibbStack\Modules\Beta\Casts\RuleFixture {
    final class BetaCast {}
}

namespace OpenTibbStack\Modules\Beta\Models\Concerns\RuleFixture {
    trait BetaConcern {}
}

namespace OpenTibbStack\Modules\Beta\Models\Tenant\RuleFixture {
    final class BetaRecord {}
}

namespace OpenTibbStack\Modules\Beta\Internal\RuleFixture {
    final class BetaInternalService {}

    final class BetaRepository {}
}
