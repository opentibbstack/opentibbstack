<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * What the account page is told (Phase 2 deliverables 3 and 4, decisions 0015
 * and 0024, tasks T10 and T11).
 *
 * Two controllers render `auth/account.blade.php`: {@see SignInController} for
 * the page itself, and {@see HandoffController} for the two legs that re-render
 * it with a refusal. A second copy of these lines is a second thing to keep in
 * step, and the one that drifted would be a refusal answering with different
 * bytes from the page it is supposed to be — which is exactly what decision 0024
 * section 8 forbids.
 *
 * ## Names, with the subdomain beside them
 *
 * Max decided on 2026-12-27, for this task, that every signed-in person —
 * patients included — sees the **names** of their own practices here, with the
 * subdomain as secondary text beside each name. That is the picker deliverable 4
 * asks for: a list of subdomains is a list of hostnames, and the person choosing
 * knows their practices by name. To be recorded as decision 0025.
 *
 * It supersedes one half of one bullet in decision 0024 section 8 — "Each entry
 * is named by **subdomain** and never by `tenants.name`" — and nothing else in
 * that section: the body still posts a membership id, the practices are still
 * one query, the list still carries no state, and every refusal is still one
 * sentence.
 *
 * It does not change decision 0015. `tenants.name` stays classified `encrypted`,
 * with no index and no `ORDER BY`, and stays out of logs, exception messages,
 * URLs, cache keys, queue payloads and audit entries. 0015's reason for that
 * classification is that **a solo practice is very often named after its
 * practitioner**, so the schema cannot tell an organisation's name from a
 * person's. Showing a person their own practices' names is not a disclosure to
 * anybody: the one reader is the account that holds the memberships. What 0015
 * forbids is the name reaching a machine-readable trail, and none of the places
 * it names is a page.
 *
 * ## Every membership, in one order, with no state
 *
 * Every row this identity holds, ordered by name without regard to case and then
 * by subdomain, so the list is stable between page views and two practices with
 * the same name still have one fixed order. A practice that is suspended or has
 * left the platform is **listed like any other**: the page is a list of what this
 * person's account holds, and marking one as unavailable would be a per-practice
 * state readable from a central page. Choosing it answers the one refusal
 * sentence, which is the same sentence every other cause gets, and the admission
 * check that produces it runs on the server
 * (`OpenTibbStack\Core\Identity\HandoffAdmission`).
 *
 * The memberships are one query and the practices behind them are a second —
 * eager loaded, never one query per row, whatever the number of memberships. The
 * ordering is applied afterwards, in PHP, because decision 0015 forbids an
 * `ORDER BY` on the name outright and the column will be ciphertext from Phase 3
 * on, when no SQL ordering of it could mean anything anyway.
 *
 * ## No automatic entry, not even for one membership
 *
 * A single membership still renders the list. Entering it automatically would
 * make the page a redirect, and "Leave this practice" returns to `/account`
 * (`PracticeController`) — so signing out of the only practice somebody belongs
 * to would send them straight back into it, with no way off the loop but
 * signing out centrally.
 *
 * ## `no-store`, on the page and on both refusals
 *
 * The page now carries personal data, so it is not a response a shared browser
 * cache or a back button should be able to reproduce. {@see accountResponse()}
 * is the one place that header is set, for the same reason the page data is one
 * method: the refusals must answer with the page, not with something near it.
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
     * The account page, as a response, with the header it has to carry.
     *
     * Both callers come through here — the page itself with no refusal and a
     * 200, each refusing leg with the one sentence and a 422 — so that the only
     * difference between the two is the sentence and the status.
     */
    private function accountResponse(
        Request $request,
        ?string $refusal = null,
        int $status = SymfonyResponse::HTTP_OK,
    ): Response {
        return response()
            ->view('auth.account', $this->accountPage($request, $refusal), $status)
            // Personal data: the practice names this account holds. Not a
            // credential, so this is not decision 0023 section 3's rule, but the
            // same reasoning — nothing downstream of here should be able to
            // re-render it for whoever has the browser next.
            ->header('Cache-Control', HandoffController::NO_STORE);
    }

    /**
     * The three things `auth/account.blade.php` renders.
     *
     * @return array{memberships: list<array{id: int, name: string, subdomain: string}>, refusal: string|null, field: string}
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
     * This identity's memberships, by name and then subdomain.
     *
     * @return list<array{id: int, name: string, subdomain: string}>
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

            $memberships[] = [
                'id' => $id,
                'name' => $tenant->name,
                'subdomain' => $tenant->subdomain,
            ];
        }

        usort(
            $memberships,
            // Case-insensitively by name, because "St Mary's" and "st mary's"
            // sorting apart reads as a bug to the person looking at them; then by
            // subdomain, which is unique, so two practices sharing a name still
            // come out in one fixed order rather than in whatever order the rows
            // were read in.
            static function (array $a, array $b): int {
                $byName = strcasecmp($a['name'], $b['name']);

                return $byName === 0 ? strcmp($a['subdomain'], $b['subdomain']) : $byName;
            },
        );

        return $memberships;
    }
}
