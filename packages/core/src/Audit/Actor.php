<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use OpenTibbStack\Core\Enums\ActorType;

/**
 * Who an audit entry is about, as the audit log stores it (task T-A2).
 *
 * Three fields and no behaviour: the kind of actor, the account id where there
 * is one, and the label. Internal on purpose — a caller of
 * `OpenTibbStack\Core\Contracts\WritesAudit` never passes an actor in, because
 * an actor a caller can choose is an actor a caller can get wrong. The audit
 * log resolves it from the server (AGENTS.md rule 17).
 *
 * The label is treated as personal data whatever it holds. It reaches the
 * database through `OpenTibbStack\Core\Casts\EncryptedText` and must not reach
 * a log line, an exception message or a queue payload (AGENTS.md rule 11);
 * `actor_id` is the handle for anything that needs to name an actor in the
 * clear. A `cli` label is an operating-system account, which is
 * `firstname.lastname` often enough that the schema cannot tell (decision
 * 0016); a `user` label is `identity:<id>` and is not personal data, and is
 * encrypted anyway because the column is one column (decision 0022 section 2).
 */
final readonly class Actor
{
    /**
     * What a signed-in account's label starts with (decision 0022 section 2).
     *
     * The id follows it, never an address. The spelling is decision 0020
     * section 4's, which already made the `otpauth://` label `identity:<id>`
     * for the same reason.
     */
    public const string USER_LABEL_PREFIX = 'identity:';

    public function __construct(
        public ActorType $type,
        public ?int $id,
        public string $label,
    ) {}

    /**
     * A human at a terminal, labelled with the operating-system account the
     * process really runs as.
     */
    public static function cli(string $label): self
    {
        return new self(ActorType::Cli, null, $label);
    }

    /**
     * The application acting on its own: a schedule, or a request with nobody
     * signed in.
     *
     * Not a queued job, despite what this said until task T14. `queue:work`
     * runs with `runningInConsole()` true, so a job's entries take the `cli`
     * branch of {@see ActorResolver} and are labelled with the operating-system
     * account the worker runs as. Attributing a job to the person who dispatched
     * it means the job carrying its actor, which is a serialisation decision and
     * belongs to the first phase that queues audited work.
     */
    public static function system(): self
    {
        return new self(ActorType::System, null, ActorType::System->value);
    }

    /**
     * An authenticated OTS account (Phase 2 task T14, decision 0022 section 2).
     *
     * The id is what queries use. The label is built here, from the id, and the
     * method takes no label on purpose: an email address is personal data that
     * an audit row would hold for ever — an audit row is never updated, never
     * re-wrapped (decision 0016 section 2) and never pruned by design — while
     * `actor_id` already answers every question the label cannot. A caller that
     * cannot pass a label cannot pass an address.
     */
    public static function user(int $id): self
    {
        return new self(ActorType::User, $id, self::USER_LABEL_PREFIX.$id);
    }
}
