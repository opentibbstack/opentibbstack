<?php

declare(strict_types=1);

use OpenTibbStack\Core\Models\Landlord\Identity;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | The default guard, and nothing else. There is no `passwords` entry here
    | and no password broker below it: see "Resetting passwords" at the foot of
    | this file.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        // The central identity (Phase 2 deliverable 1, decision 0004): one row
        // per person in the landlord database, which is what "one login for the
        // whole platform" means. The model lives on the landlord connection and
        // nowhere else, so this provider resolves the same row whichever tenant
        // a request is for.
        //
        // The class is named here rather than read from the environment. An
        // unset AUTH_MODEL would leave the provider unresolvable, and the
        // failure would surface as a broken sign-in rather than as a missing
        // setting — the same fail-closed reasoning as OTS_CENTRAL_DOMAIN in
        // config/ots.php, which is also not something a deployment gets to
        // redefine.
        //
        // Phase 2 task T1 sets this. There is still no authentication surface:
        // no sign-in screen, no route and no guard resolves this provider until
        // deliverable 3 ships the central sign-in.
        'users' => [
            'driver' => 'eloquent',
            'model' => Identity::class,
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | There is no password broker, on purpose (Phase 2 task T9).
    |
    | The stock `passwords.users` entry stood here from the Phase 0 skeleton
    | until task T9 and named a `password_reset_tokens` table that no migration
    | creates, so the first caller of `Password::broker()` would have met a
    | missing table rather than an answer. Nothing has ever resolved the broker,
    | which is why it was inert rather than broken; it is removed because a
    | configured broker with no table behind it is a trap, not a feature.
    |
    | `defaults.passwords` is gone with it. Laravel reads that key only when a
    | broker is resolved, and resolving one is exactly what OTS does not do.
    |
    | **Deleting the key is not enough, and this was measured rather than
    | assumed.** `Illuminate\Foundation\Bootstrap\LoadConfiguration` merges the
    | framework's own `config/auth.php` into this one, and `passwords` is in its
    | `mergeableOptions` list — so a missing key is refilled from the framework
    | default, which is the same `password_reset_tokens` entry, and so is
    | `'passwords' => []`, because merging the base into an empty array returns
    | the base. Naming the broker and setting it to null is what the merge cannot
    | undo: `PasswordBrokerManager::resolve()` then throws "Password resetter
    | [users] is not defined." instead of reaching a table that does not exist.
    | `defaults` is not a mergeable option, so dropping `passwords` from it is
    | enough there.
    |
    | OTS has no self-service password reset, and no Phase 2 deliverable asks
    | for one — deliverable 14 names password *rules* (task T18), not reset. An
    | operator sets a password at a terminal with `ots:set-identity-password`,
    | prompted and never passed as an argument.
    |
    | What a reset flow would need before it could exist, so the next task that
    | wants one knows what it is taking on:
    |
    |  - a configured mailer, which no environment has (MAIL_MAILER is `array`
    |    under the test runner and nothing is wired for production);
    |  - a token table, by landlord migration, with the token stored hashed;
    |  - throttling, which task T18 ships as one wait ladder per account
    |    (OpenTibbStack\Core\Identity\LoginGuard) and which must not be built
    |    twice: a reset flow charges that, it does not add its own;
    |  - its own audit actions, since a reset is a credential change and
    |    AGENTS.md rule 18 covers it;
    |  - a decision about whether a reset may bypass MFA, which is a decision
    |    file's question and not a task's. MFA is mandatory for practice users
    |    and platform admins (deliverable 5), so a reset link that signs
    |    somebody in would be a way around it.
    |
    | See "No password reset" in skeleton/README.md.
    |
    */

    'passwords' => [
        'users' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
