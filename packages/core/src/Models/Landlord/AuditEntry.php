<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Landlord;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use OpenTibbStack\Core\Casts\EncryptedJson;
use OpenTibbStack\Core\Casts\EncryptedText;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Exceptions\AuditIsAppendOnly;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * One entry in the central audit log (AGENTS.md rules 18 to 20, decision 0007,
 * task T-A2).
 *
 * The central log records what happens to the platform: a tenant created,
 * suspended or exited, a landlord migration run, a permission changed, an
 * impersonation, a break-glass access. Reads and writes of patient data are
 * audited per tenant, in the tenant's own database, which is Phase 4; this
 * model is the landlord half and lives on the landlord connection and nowhere
 * else (AGENTS.md rules 5 and 6).
 *
 * Entries are written through `OpenTibbStack\Core\Contracts\WritesAudit`, not
 * by hand. This model is published surface so that an audit viewer, an exit
 * archive or a platform-admin screen can read entries (decision 0014 section
 * 1); writing one correctly means resolving the actor, the key reference and
 * the encrypted columns, which is the audit log service's job.
 *
 * ## Append-only, in layers
 *
 * Rule 20: no code ever updates or deletes an audit entry. This model is the
 * first wall and it is deliberately redundant, because the ways Eloquent can
 * change a row are many and each of them is one autocomplete away:
 *
 *  - the model events `saving` (when the row already exists), `updating` and
 *    `deleting`, which catch anything that goes through the event pipeline,
 *    including code that calls a method this class does not override;
 *  - overrides of every public route to an update or a delete — `save()` on an
 *    existing row, `saveQuietly()`, `update()`, `updateQuietly()`,
 *    `updateOrFail()`, `push()`, `pushQuietly()`, `delete()`,
 *    `deleteQuietly()`, `deleteOrFail()`, `forceDelete()` — because the
 *    `*Quietly` variants exist precisely to skip the events above;
 *  - overrides of `performUpdate()` and `performDeleteOnModel()`, the two
 *    places where an update or a delete actually reaches the database, so a
 *    future Laravel method that reaches them by a route nobody here foresaw
 *    still fails.
 *
 * The second wall is `StatementPolicy`, registered against this table by
 * `CoreServiceProvider`: it refuses the SQL itself, so a query builder, a
 * procedural page or a hand-written statement is stopped without ever touching
 * this class. The third is a MySQL user with no `UPDATE` or `DELETE` grant on
 * the audit tables (decision 0007, configured in Phase 3).
 *
 * ## Encryption and the key reference
 *
 * `actor_label`, `reason`, `context` and `ip` are encrypted (decision 0016).
 * The key that wrote a row is named by that row's `key_ref` column: null is the
 * application key, which until Phase 3 is `APP_KEY`. Phase 3 writes new rows
 * under the platform key and keeps `APP_KEY` as a read key.
 *
 * No audit row is ever re-encrypted. That is not a decision this model enforces
 * — it is a consequence of the table being append-only, since re-wrapping a
 * column means `UPDATE`, which is refused under every bypass purpose. So the
 * table carries rows under several key references at once, and each row says
 * which one it needs.
 *
 * ## No timestamps, no foreign keys
 *
 * `occurred_at` is the only time an entry has, and it is set by the audit log
 * service from the clock in UTC with microsecond precision. Laravel's
 * `created_at` would say the same thing with less precision and `updated_at`
 * would describe something that cannot happen.
 *
 * There are no foreign keys. `tenant_id` names a tenant that may be deleted
 * one day (decision 0008, after export and a grace period), and an audit entry
 * must survive its subject: a cascade would delete history, and a restrict
 * would stop a deletion the platform admin is entitled to make.
 *
 * Not final. Published models are the public API (decision 0014 section 1) and
 * an application may extend one. A subclass inherits every refusal above; what
 * it must not do is override one.
 *
 * @property int $id
 * @property CarbonImmutable $occurred_at
 * @property string $action
 * @property ActorType $actor_type
 * @property int|null $actor_id
 * @property string|null $actor_label decrypted on read; see EncryptedText
 * @property int|null $tenant_id
 * @property string $subject_type
 * @property string|null $subject_id
 * @property string|null $reason decrypted on read; see EncryptedText
 * @property array<array-key, mixed>|null $context decrypted on read; see EncryptedJson
 * @property string|null $ip decrypted on read; see EncryptedText
 * @property string|null $key_ref
 */
class AuditEntry extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the service provider that protects it and the tests.
     */
    public const string TABLE = 'landlord_audit';

    /**
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * Nothing is mass assignable. `['*']` guards every attribute, including one
     * added by a later migration, so a new column is closed by default rather
     * than open until somebody remembers to list it (AGENTS.md rule 17).
     *
     * The audit log service fills entries with `forceFill()`, which is a
     * deliberate, greppable act in one file.
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * @var bool
     */
    public $timestamps = false;

    /**
     * Microsecond precision, to match `datetime(6)` in the migration.
     *
     * This is the model's date format rather than a format on the cast because
     * the format on the cast governs how a value is read and serialised, and
     * this one has to govern how it is written: with Laravel's default
     * `Y-m-d H:i:s` the microseconds would be dropped on the way into the
     * column, and two entries written in the same second would be
     * indistinguishable in order.
     *
     * @var string|null
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * Keep the encrypted columns out of every array and JSON representation of
     * the model.
     *
     * This is not the protection — the casts are. It stops a decrypted value
     * reaching anything that serialises a model on its way to output, a log
     * line or an exception context (AGENTS.md rule 11), which is otherwise one
     * `toArray()` away.
     *
     * @var list<string>
     */
    protected $hidden = [
        'actor_label',
        'reason',
        'context',
        'ip',
    ];

    /**
     * The event half of the append-only rule. See the class docblock for why
     * there is a method half as well.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $entry): void {
            if ($entry->exists) {
                throw AuditIsAppendOnly::cannotUpdate('saving', $entry->auditKey());
            }
        });

        static::updating(static function (self $entry): void {
            throw AuditIsAppendOnly::cannotUpdate('updating', $entry->auditKey());
        });

        static::deleting(static function (self $entry): void {
            throw AuditIsAppendOnly::cannotDelete('deleting', $entry->auditKey());
        });
    }

    /**
     * @param  array{touch?: bool|null}  $options
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw AuditIsAppendOnly::cannotUpdate('save', $this->auditKey());
        }

        return parent::save($options);
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function saveQuietly(array $options = []): bool
    {
        if ($this->exists) {
            throw AuditIsAppendOnly::cannotUpdate('saveQuietly', $this->auditKey());
        }

        return parent::saveQuietly($options);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int|string, mixed>  $options
     */
    public function update(array $attributes = [], array $options = []): never
    {
        throw AuditIsAppendOnly::cannotUpdate('update', $this->auditKey());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int|string, mixed>  $options
     */
    public function updateQuietly(array $attributes = [], array $options = []): never
    {
        throw AuditIsAppendOnly::cannotUpdate('updateQuietly', $this->auditKey());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int|string, mixed>  $options
     */
    public function updateOrFail(array $attributes = [], array $options = []): never
    {
        throw AuditIsAppendOnly::cannotUpdate('updateOrFail', $this->auditKey());
    }

    public function push(): bool
    {
        if ($this->exists) {
            throw AuditIsAppendOnly::cannotUpdate('push', $this->auditKey());
        }

        return parent::push();
    }

    public function pushQuietly(): bool
    {
        if ($this->exists) {
            throw AuditIsAppendOnly::cannotUpdate('pushQuietly', $this->auditKey());
        }

        return parent::pushQuietly();
    }

    public function delete(): never
    {
        throw AuditIsAppendOnly::cannotDelete('delete', $this->auditKey());
    }

    public function deleteQuietly(): never
    {
        throw AuditIsAppendOnly::cannotDelete('deleteQuietly', $this->auditKey());
    }

    public function deleteOrFail(): never
    {
        throw AuditIsAppendOnly::cannotDelete('deleteOrFail', $this->auditKey());
    }

    public function forceDelete(): never
    {
        throw AuditIsAppendOnly::cannotDelete('forceDelete', $this->auditKey());
    }

    /**
     * The last wall on the update side: the method Eloquent reaches just before
     * it runs the `UPDATE`.
     *
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): never
    {
        throw AuditIsAppendOnly::cannotUpdate('performUpdate', $this->auditKey());
    }

    /**
     * The last wall on the delete side.
     */
    protected function performDeleteOnModel(): never
    {
        throw AuditIsAppendOnly::cannotDelete('performDeleteOnModel', $this->auditKey());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'actor_type' => ActorType::class,
            'actor_label' => EncryptedText::class,
            'reason' => EncryptedText::class,
            'context' => EncryptedJson::class,
            'ip' => EncryptedText::class,
        ];
    }

    /**
     * The entry's key, narrowed to what an exception message can carry.
     */
    private function auditKey(): int|string|null
    {
        $key = $this->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }
}
