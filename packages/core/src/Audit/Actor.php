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
 * The label is personal data. It reaches the database through
 * `OpenTibbStack\Core\Casts\EncryptedText` and must not reach a log line, an
 * exception message or a queue payload (AGENTS.md rule 11); `actor_id` is the
 * handle for anything that needs to name an actor in the clear.
 */
final readonly class Actor
{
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
     * The application acting on its own: a schedule, a queued job, a request
     * with nobody signed in.
     */
    public static function system(): self
    {
        return new self(ActorType::System, null, ActorType::System->value);
    }

    /**
     * An authenticated OTS account (Phase 2).
     *
     * The id is what queries use. The label is stored encrypted like every
     * other actor label, so a personal name here is held to the same rule as a
     * patient's name (decision 0016).
     */
    public static function user(int $id, string $label): self
    {
        return new self(ActorType::User, $id, $label);
    }
}
