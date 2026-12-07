<?php

declare(strict_types=1);

namespace OpenTibbStack\Modules\IsolationFixture\Models\Tenant;

// EXPECT-MISSING-ISOLATION-CASE: OpenTibbStack\Modules\IsolationFixture\Models\Tenant\UnregisteredRecord
//
// A tenant model that nobody registered an isolation case for (Phase 1 task
// T7).
//
// There are no tenant models in OTS yet — the first arrive in Phase 2 — so the
// detector in Tests\Isolation\TenantModelDiscovery would pass for a whole task
// without anybody knowing whether it can report anything at all. This file is
// what makes it report: tests/Feature/Isolation/TenantModelCoverageTest.php
// runs the detector against this directory with an empty covered list and
// expects exactly this class back.
//
// It sits under tests/Architecture/Fixtures/, which composer.json already
// excludes from the classmap, and the detector reads source rather than
// loading classes, so this file is never autoloaded and never executed. The
// namespace is a real module namespace shape (decision 0014 section 1) so the
// detector sees what it will see in production code.
//
// It deliberately extends nothing: the detector's job is to notice a class in a
// tenant models directory, not to decide whether it is an Eloquent model. A
// file there that is not a tenant model is itself a mistake.

final class UnregisteredRecord
{
    public const string TABLE = 'isolation_fixture_records';
}
