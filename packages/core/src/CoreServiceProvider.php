<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core;

use Illuminate\Support\ServiceProvider;

/**
 * Service provider for the framework core package.
 *
 * Registered through Laravel package discovery, not through the skeleton's
 * bootstrap/providers.php, so an app that pulls in the package gets the core
 * wiring without editing its own bootstrap files.
 *
 * In Phase 0 it carries no feature wiring. Tenancy, encryption, audit and the
 * developer layer bind here in later phases.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Core::class, static fn (): Core => new Core());
    }

    public function boot(): void
    {
        //
    }
}
