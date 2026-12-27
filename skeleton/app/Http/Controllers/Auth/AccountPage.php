<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use Illuminate\Http\Request;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;

/**
 * What the account page is told (Phase 2 deliverable 3, decisions 0015 and 0024,
 * task T10).
 *
 * Two controllers render `auth/account.blade.php`: {@see SignInController} for
 * the page itself, and `App\Http\Controllers\HandoffController` for the two legs
 * that re-render it with a refusal. A second copy of these lines is a second
 * thing to keep in step, and the one that drifted would be a refusal answering
 * with different bytes from the page it is supposed to be — which is exactly what
 * decision 0024 section 8 forbids.
 *
 * ## Subdomains, never names
 *
 * The list names each practice by **subdomain** and never by `tenants.name`
 * (decision 0015: a practice name is personal data about the practice and a
 * specialist clinic's name beside somebody's account is close to a diagnosis).
 * The subdomain is what the person types to get there and what the address bar
 * will show a second later, so it is the identifier they already have.
 *
 * ## Every membership, in one order, with no state
 *
 * Every row this identity holds, ordered by subdomain so the list is stable
 * between page views. A practice that is suspended or has left the platform is
 * **listed like any other**: the page is a list of what this person's account
 * holds, and marking one as unavailable would be a per-practice state readable
 * from a central page. Choosing it answers the one refusal sentence, which is the
 * same sentence every other cause gets, and the admission check that produces it
 * runs on the server (`OpenTibbStack\Core\Identity\HandoffAdmission`).
 *
 * The memberships are one query and the practices behind them are a second —
 * eager loaded, never one query per row. The ordering is applied afterwards, in
 * PHP, because ordering by a column on the related table would mean a join and
 * this page is a handful of rows.
 *
 * ## Nothing here is access control
 *
 * A membership in this list is not permission to enter: `start()` re-reads the
 * row, refuses unless its identity is the signed-in one, and admits the pairing
 * again (AGENTS.md rules 16 and 17). The list is a convenience; the server
 * decides.
 */
trait AccountPage
{
    /**
     * The three things `auth/account.blade.php` renders.
     *
     * @return array{memberships: list<array{id: int, subdomain: string}>, refusal: string|null, field: string}
     */
    private function accountPage(Request $request, ?string $refusal = null): array
    {
        return [
            'memberships' => $this->memberships($request),
            // Named from the leg that reads it, so the form and the reader
            // cannot start disagreeing about what the field is called.
            'field' => HandoffController::MEMBERSHIP_FIELD,
            // One sentence or nothing. The page renders the same bytes for every
            // cause of a refusal, because the sentence is one constant.
            'refusal' => $refusal,
        ];
    }

    /**
     * This identity's memberships, by subdomain.
     *
     * @return list<array{id: int, subdomain: string}>
     */
    private function memberships(Request $request): array
    {
        $identityId = $request->user()?->getAuthIdentifier();

        // The route declares `ots.central`, so an identity is there — but an
        // account is keyed by an auto-incrementing id and anything else is a user
        // provider this page was not built for, which it refuses to guess at (the
        // narrowing `Access\PracticeRoute` applies for the same reason).
        if (! is_int($identityId)) {
            return [];
        }

        $rows = IdentityTenant::query()
            ->where('identity_id', $identityId)
            // One query for the practices, not one per membership.
            ->with('tenant')
            ->get();

        $memberships = [];

        foreach ($rows as $row) {
            $id = $row->getKey();
            $tenant = $row->tenant;

            // A membership whose practice row has gone is not listed. There is
            // nothing to send the browser to, and a blank entry would be a
            // question nobody can answer.
            if (! is_int($id) || ! $tenant instanceof Tenant) {
                continue;
            }

            $memberships[] = ['id' => $id, 'subdomain' => $tenant->subdomain];
        }

        usort(
            $memberships,
            static fn (array $a, array $b): int => strcmp($a['subdomain'], $b['subdomain']),
        );

        return $memberships;
    }
}
