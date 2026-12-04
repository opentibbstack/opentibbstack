<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Landlord migration: the tenants table (Phase 1 deliverable 1).
 *
 * One row per medical practice. It holds what the platform needs before any
 * tenant is current: the subdomain the tenant is resolved by, the name of its
 * own database, the MySQL user that can reach only that database, and its
 * lifecycle state (decisions 0003 and 0008).
 *
 * Three columns are unique rather than one. Two tenants sharing a subdomain, a
 * database name or a MySQL user is an isolation break, not a cosmetic clash, so
 * the database refuses it instead of trusting the creation command (task T6) to
 * be the only writer.
 *
 * `state` has no default. A tenant that is half built would otherwise land as
 * `active`; the creation command and the state commands (task T11) set it
 * explicitly.
 *
 * There is no key-reference column. The key hierarchy and its versioning are
 * Phase 3, and a column named for a key design that does not exist yet would be
 * a guess. Phase 3 adds it in its own migration, because a released migration is
 * never edited (AGENTS.md rule 23).
 *
 * Column lengths come from the real limits they describe: a DNS label is at most
 * 63 characters, a MySQL identifier 64, and a MySQL account name 32.
 *
 * Column classification (AGENTS.md rule 10):
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005.
 *  - name: encrypted, not searchable — but shipped plain, and plain is what
 *    this column holds. A solo practice is often named after its practitioner
 *    and the schema cannot tell an organisation's name from a person's, so
 *    decision 0015 classifies it as encrypted and keeps it plain until Phase 3,
 *    because the platform key it will be encrypted under is Phase 3
 *    deliverable 1 and writing a local encrypter early would break AGENTS.md
 *    rule 14. Phase 3 encrypts it in a new migration, alongside the re-wrap of
 *    `db_password`; this migration is not edited (rule 23). Treat the value as
 *    encrypted data from now on: never log it, never put it in an exception
 *    message, a URL, a cache key or a queue payload, and identify a tenant by
 *    `id` or `subdomain` instead. No index on it, now or later.
 *  - subdomain: plain. The public hostname. It is in every URL already, and the
 *    tenant finder resolves it from the Host header with an exact-match lookup
 *    before any tenant, and therefore any tenant key, exists. It holds no
 *    personal name, so the unique index does not fall under rule 13.
 *  - database: plain. A MySQL database identifier. Infrastructure metadata, no
 *    personal data.
 *  - db_username: plain. A MySQL account name. Infrastructure metadata, no
 *    personal data.
 *  - db_password: encrypted, not searchable. A credential, so a stolen landlord
 *    dump must not yield tenant database logins. It is written and read only
 *    through OpenTibbStack\Core\Casts\TenantDatabasePassword and is never
 *    searched, so it gets no hashed index.
 *  - state: plain. A status flag, tier C explicitly. Indexed so that running
 *    code for every active tenant is one indexed read; the index reveals a
 *    status word and nothing else.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->string('subdomain', 63)->unique();
            $table->string('database', 64)->unique();
            $table->string('db_username', 32)->unique();
            $table->text('db_password');
            $table->string('state', 16)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
