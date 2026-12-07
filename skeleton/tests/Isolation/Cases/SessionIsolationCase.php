<?php

declare(strict_types=1);

namespace Tests\Isolation\Cases;

use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Session;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;
use Tests\Isolation\IsolationCase;
use Tests\Isolation\IsolationSurface;

/**
 * Session data (Phase 1 acceptance check "A request on tenant A's subdomain can
 * never read tenant B's session", task T8).
 *
 * Wired by `OpenTibbStack\Core\Tenancy\SwitchTenantSession`, which sets the
 * prefix on the store the session handler holds — a copy of the cache store, not
 * the cache store itself, which is why the session has a task of its own rather
 * than riding `SwitchTenantCache`.
 *
 * ## The same session id for every tenant
 *
 * Every tenant writes its payload under {@see SESSION_ID}, one fixed id with no
 * tenant anywhere in it. A real platform would not reuse a session id across
 * practices, which is exactly what makes it the right probe: if the two tenants'
 * sessions shared a key space, the second write would overwrite the first and
 * each tenant would read the other's marker. Nothing here composes a
 * tenant-specific id, so the only thing that can keep two practices apart is the
 * prefix the framework sets (AGENTS.md rule 5).
 *
 * It goes through the application's own session handler, the one a request uses,
 * so the key is composed by production code. The payload is an opaque marker,
 * never personal or clinical data (AGENTS.md rule 11), and
 * {@see forget()} destroys it by name at the end of the test — the suite never
 * flushes a Redis database and never deletes a key it did not write.
 */
final class SessionIsolationCase implements IsolationCase
{
    /**
     * The one session id every tenant writes under.
     *
     * Alphanumeric, because Laravel's session id validation accepts nothing
     * else, and the handler is reached the way the framework reaches it.
     */
    public const string SESSION_ID = 'otsisolationprobesession';

    public function surface(): IsolationSurface
    {
        return IsolationSurface::Session;
    }

    public function name(): string
    {
        return 'probe a session payload through the application session handler';
    }

    /**
     * Nothing to prepare: the handler is the application's own and its store
     * needs no schema.
     */
    public function prepare(Tenant $tenant): void {}

    public function write(Tenant $tenant, string $marker): void
    {
        $this->handler()->write(self::SESSION_ID, $marker);
    }

    public function readAll(Tenant $tenant): array
    {
        $payload = $this->handler()->read(self::SESSION_ID);

        return $payload === '' ? [] : [$payload];
    }

    /**
     * With no tenant current the handler reads under the central prefix, where
     * no tenant's payload is, so this finds nothing. A handler left on the last
     * tenant's prefix — which is what every session did before task T8 gave it a
     * task — would answer with that tenant's marker and fail the matrix here.
     */
    public function readWithoutTenant(): array
    {
        return $this->readAll(new Tenant);
    }

    /**
     * Remove this tenant's session. Called with the tenant current.
     */
    public function forget(): void
    {
        $this->handler()->destroy(self::SESSION_ID);
    }

    /**
     * The application's session handler, which must be the cache-backed one.
     *
     * A file or array handler would make this case pass or fail for reasons that
     * have nothing to do with tenancy, so it refuses rather than measure the
     * wrong thing. `SwitchTenantSession` refuses the same configuration for the
     * same reason.
     */
    private function handler(): CacheBasedSessionHandler
    {
        $handler = Session::driver()->getHandler();

        if (! $handler instanceof CacheBasedSessionHandler) {
            throw new RuntimeException(sprintf(
                'The session handler is a [%s], not the cache-backed handler, so this case would not measure the '
                .'tenant session prefix at all. Set SESSION_DRIVER=redis (Phase 1 task T8).',
                $handler::class,
            ));
        }

        return $handler;
    }
}
