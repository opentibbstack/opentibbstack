# OTS skeleton — local development guide

This directory is the thin OpenTibbStack application: a Laravel 13 app that consumes
`opentibbstack/core` and `opentibbstack/ui` from `../packages` through Composer path
repositories. Feature code belongs in the packages, not here.

Before you change anything, read [`../AGENTS.md`](../AGENTS.md), the current phase in
[`../MASTERPLAN.md`](../MASTERPLAN.md) and [`../CONTRIBUTING.md`](../CONTRIBUTING.md).

Development data is fake. Never put real patient data in this app, its databases, its
fixtures or its logs.

## Requirements

| Tool | Version | Notes |
| --- | --- | --- |
| PHP | 8.4 | CLI and the web SAPI both on 8.4 |
| Composer | 2.8 or newer | must itself run on PHP 8.4 |
| MySQL | 8.4 LTS | MySQL only, not MariaDB (decision 0001) |
| Node | 22 LTS or newer | needed from Phase 5 for Vite and Tailwind |
| Git | current | with Git Bash on Windows |

PHP extensions: `openssl`, `pdo_mysql`, `mbstring`, `sodium`, `intl`, `bcmath`, `curl`,
`fileinfo`, `zip`, `tokenizer`, `xml`, `ctype`, `dom`, `gd`.

Check all of the above with one command, from the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\check-env.ps1
```

It reports `[OK]`, `[WARN]` and `[FAIL]` per item and exits non-zero if anything failed.
Fix every `[FAIL]` before you go on.

## Databases

Create three databases and one user before the first setup. The names below are the
defaults the app falls back to — `ots_landlord` and `ots` in `config/database.php`,
`ots_testing` in `phpunit.xml` — so using them means less to configure.

| Database | Purpose |
| --- | --- |
| `ots_landlord` | the central (landlord) database |
| `ots_testing` | the test database; the guard in `tests/TestCase.php` refuses any database whose name does not end in `_testing` |
| per tenant | created by command in Phase 1, never by hand |

```sql
CREATE DATABASE ots_landlord CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE ots_testing  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'ots'@'127.0.0.1' IDENTIFIED BY 'a-local-development-password';
GRANT ALL PRIVILEGES ON ots_landlord.* TO 'ots'@'127.0.0.1';
GRANT ALL PRIVILEGES ON ots_testing.*  TO 'ots'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Tenant databases get their own restricted MySQL user, created by the tenant-creation
command in Phase 1. Each user can reach only its own tenant database. Do not create
tenant databases or users by hand, and never name a tenant database in application code.

In local development the `ots` user may hold the privilege to create databases, which the
Phase 1 command needs. In production the landlord and tenant credentials are separate and
far narrower — see decision 0002.

## First-time setup

```sh
cd skeleton
composer setup
```

`composer setup` installs dependencies, creates `.env` from `.env.example` if it is
missing, generates the application key, runs the landlord migrations, and installs and
builds the front-end assets.

Then set these keys in `skeleton/.env`:

| Key | Local value |
| --- | --- |
| `APP_URL` | `http://ots.test` |
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | `3306` |
| `DB_DATABASE` | `ots_landlord` |
| `DB_USERNAME` | `ots` |
| `DB_PASSWORD` | your local password |

Never commit `.env`, and never paste its contents into an issue, a pull request or a chat
with an AI coder. `.gitignore` already excludes it.

Confirm the install:

```sh
composer check
```

## Wildcard subdomains

Every tenant lives on its own subdomain, and the tenant is resolved from that subdomain
early in the request, never from user input (decision 0003). So local development needs
`ots.test` for the central app plus `*.ots.test` for tenants — for example
`demo.ots.test` and `clinic-two.ots.test`.

Tenant resolution itself arrives in Phase 1. Until then the only requirement is that the
hostnames resolve and reach this app, which is what the rest of this section sets up.

### Windows: hosts file or a local DNS resolver

**The Windows hosts file does not support wildcards.** A line for `*.ots.test` does
nothing. Pick one of two approaches.

**Option A — one hosts line per subdomain.** Simple, no extra software, but you add a line
for every tenant you create. Edit `C:\Windows\System32\drivers\etc\hosts` as an
administrator:

```
127.0.0.1    ots.test
127.0.0.1    demo.ots.test
127.0.0.1    clinic-two.ots.test
```

**Option B — a local DNS resolver for a real wildcard.** Install a resolver such as
[Acrylic DNS Proxy](https://mayakron.altervista.org/) and give it one wildcard entry,
which then covers every tenant subdomain without further edits:

```
127.0.0.1    ots.test
127.0.0.1    *.ots.test
```

Acrylic keeps its entries in `AcrylicHosts.txt`; add the lines, restart the Acrylic
service, then point the Windows network adapter's DNS server at `127.0.0.1`. Option B is
worth the setup once you work with more than one or two tenants.

Verify either option with `ping demo.ots.test` — it must answer from `127.0.0.1`.

### Windows: pointing Laragon at `skeleton/public`

The repository root is `C:\laragon\www\OpenTibbStack`, so Laragon's automatic site is
`opentibbstack.test` with its document root at the **repository root**. That root has no
`index.php`, so it will not serve the app. The web root must be
`C:\laragon\www\OpenTibbStack\skeleton\public`, and the hostname must be `ots.test` with a
wildcard alias.

Laragon regenerates its automatic site files, so edit the site file for this project
rather than the global config, and reload after every change
(**Menu → Apache → Reload** or **Menu → nginx → Reload**).

**Apache** — `C:\laragon\etc\apache2\sites-enabled\auto.OpenTibbStack.test.conf`:

```apache
<VirtualHost *:80>
    ServerName ots.test
    ServerAlias *.ots.test
    DocumentRoot "C:/laragon/www/OpenTibbStack/skeleton/public"
    <Directory "C:/laragon/www/OpenTibbStack/skeleton/public">
        AllowOverride All
        Require all granted
        Options Indexes FollowSymLinks
    </Directory>
</VirtualHost>
```

**nginx** — `C:\laragon\etc\nginx\sites-enabled\auto.OpenTibbStack.test.conf`:

```nginx
server {
    listen 80;
    server_name ots.test *.ots.test;
    root "C:/laragon/www/OpenTibbStack/skeleton/public";
    index index.php index.html;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass php_upstream;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

`php_upstream` is Laragon's own PHP-FPM upstream; keep whatever name Laragon generated in
the file you are editing instead of assuming this one.

Forward slashes work in both files on Windows and avoid escaping problems.

Once reloaded, `http://ots.test` serves the app and `http://demo.ots.test` reaches the
same app with a different host header — which is exactly what the Phase 1 tenant resolver
will read.

### Without a web server

`php artisan serve` binds one hostname and is fine for a quick check, but it cannot serve
wildcard subdomains, so it is not enough for tenant work from Phase 1 onward.

### Ubuntu

Use nginx plus a local resolver. The nginx server block mirrors the one above:

```nginx
server {
    listen 80;
    server_name ots.test *.ots.test;
    root /var/www/OpenTibbStack/skeleton/public;
    ...
}
```

For the wildcard, add one line to `/etc/dnsmasq.d/ots.conf` — `dnsmasq` does support
wildcards, unlike the hosts file:

```
address=/ots.test/127.0.0.1
```

Then restart `dnsmasq`. On a desktop Ubuntu running `systemd-resolved`, point
`systemd-resolved` at `dnsmasq` or disable the stub listener first, otherwise the two
compete for port 53.

In production, tenant subdomains are covered by a wildcard TLS certificate (decision
0002). Local development runs on plain HTTP.

## Daily commands

Run all of these from `skeleton/`.

| Command | What it does |
| --- | --- |
| `composer dev` | the development runtime: server, queue worker, logs and Vite |
| `composer check` | **the full check command** — style and strict types, PHPStan, Deptrac, Pest (which includes the MPL header check) |
| `composer test` | the test suite only |
| `php artisan …` | any Artisan command |

`composer check` is the gate. Run it before reporting any task as done, and paste its real
output in your report (`AGENTS.md` rules 29 and 8). Never weaken a check to make a task
pass.

## Windows and Ubuntu in one repo

Development runs on Windows, production on Ubuntu, from the same code:

- Forward slashes in paths, in PHP and in config files.
- LF line endings. `.gitattributes` enforces this; `*.ps1`, `*.bat` and `*.cmd` keep CRLF.
  If `git config --global core.autocrlf` is `true`, set it to `input` or `false`.
- No Windows-only commands in project scripts. `scripts/*.ps1` are developer helpers and
  are never called by `composer check`.

## Troubleshooting

**`composer check` fails on a missing MPL header**, reported by
`tests/Architecture/MplHeaderTest.php`, which names the files. Every PHP file under
`packages/` and `tools/` needs the MPL 2.0 header. Let Pint add it, and run this *after*
plain `pint`, never before (see `../CONTRIBUTING.md` for why):

```sh
php vendor/laravel/pint/builds/pint --config ../pint-header.json ../packages tools
```

**`composer check` fails on a missing `declare(strict_types=1);`.** Pint adds it:

```sh
php vendor/laravel/pint/builds/pint
```

**Several `php.exe` on PATH.** `check-env.ps1` warns about this. The first one wins, and
it must be 8.4 — including for Composer, which reports its PHP in `composer -V`.

**MySQL turns out to be MariaDB.** Not supported (decision 0001). `check-env.ps1` fails
it. Install MySQL 8.4 LTS.

**The test suite refuses to run** with `Refusing to run tests: database [...] does not end
in _testing.` The guard in `tests/TestCase.php` allows only a MySQL database whose name
ends in `_testing` — the last line of defence against a test run wiping a development
database. Check `DB_DATABASE` in `phpunit.xml` (`ots_testing`), that the database exists,
and that the `ots` user can reach it.

**`demo.ots.test` does not resolve.** Expected with Option A until you add that exact
line; the hosts file has no wildcard. Option B handles every subdomain at once.

**`http://ots.test` shows a directory listing or a 403/404.** The document root is still
the repository root. Point it at `skeleton/public` and reload Laragon.

**Changed `.env` but nothing happened.** `php artisan config:clear`.

## Where things live

```
packages/core/      the framework core
packages/ui/        the OTS component set and theme layer
packages/modules/   first-party modules
skeleton/           this app
skeleton/tools/     OTS static-analysis rules (PHPStan)
docs/decisions/     agreed decisions — read-only for AI coders
scripts/            developer helpers (Windows PowerShell)
```
