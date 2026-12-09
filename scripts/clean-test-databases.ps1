<#
.SYNOPSIS
    Lists, and optionally drops, the empty tenant databases the OTS test suite leaves
    behind on a development machine.

.DESCRIPTION
    Since Phase 1 task T9b the test suite drops the tenant databases it creates itself, so
    a run that completes leaves none behind. This script is for the ones that escape that:
    databases from a run killed hard — Ctrl-C, a fatal error, a lost connection — and from
    any run older than T9b. No application code may drop a tenant database otherwise:
    DROP DATABASE is refused on every guarded connection under every bypass purpose but the
    harness's own teardown (task T-A1), and no code path deletes a tenant database
    (decision 0008).

    This script is for a developer machine only. It is not part of the application, it is
    never run by CI, and no application code calls it.

    Safety, in the order it matters:

      - It is a dry run by default and drops nothing. Dropping needs both the -Drop
        switch and the word YES typed at the prompt.
      - It matches exactly two patterns, `ots\_t\_%\_testing` and
        `ots\_tenant\_%\_testing`, written into the script as constants. There is no
        parameter for a pattern, so there is no pattern to get wrong.
      - Every name it is about to drop is checked a second time, in PowerShell, against a
        regular expression and against a list of databases that must never be touched
        (`ots_landlord`, `ots_testing`, `mysql`, `information_schema`, `performance_schema`,
        `sys`). A name that fails either check is reported and skipped, not dropped.
      - It never drops a MySQL account. Leftover accounts are listed for you to review by
        hand.
      - It never reads .env and never takes a password on the command line. It prompts for
        the MySQL user and lets the mysql client prompt for the password (`-p`), so no
        credential is stored, logged, echoed or left in the shell history.

.PARAMETER Drop
    Actually drop the databases that matched. Without this, nothing is dropped.

.PARAMETER MySqlHost
    The MySQL host. Defaults to 127.0.0.1.

.PARAMETER Port
    The MySQL port. Defaults to 3306.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\clean-test-databases.ps1

    Lists what would be dropped. Drops nothing.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\clean-test-databases.ps1 -Drop

    Lists what would be dropped, then asks for the word YES before dropping it.
#>

[CmdletBinding()]
param(
    [switch] $Drop,
    [string] $MySqlHost = '127.0.0.1',
    [int] $Port = 3306
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# The only two patterns this script knows. Underscores are escaped because the
# right-hand side of LIKE treats an unescaped `_` as a single-character wildcard,
# which would widen both patterns.
$databasePatterns = @(
    'ots\_t\_%\_testing',
    'ots\_tenant\_%\_testing'
)

# The second check, in PowerShell, on every name the server reported. A name that
# does not match this is never dropped, whatever the query returned.
$nameIsThrowaway = '^ots_(t|tenant)_[A-Za-z0-9_]+_testing$'

# Databases that must never be dropped, whatever any pattern says.
$neverDrop = @(
    'ots_landlord',
    'ots_testing',
    'mysql',
    'information_schema',
    'performance_schema',
    'sys'
)

# Accounts listed for manual review. `ots_t_a_testing` and `ots_t_b_testing` are
# the two the old task T5b test harness created; task T7 replaced it and nothing
# creates them any more.
$accountPatterns = @(
    'ots\_t\_%\_testing',
    'ots\_t\_a\_testing',
    'ots\_t\_b\_testing'
)

function Write-Section {
    param([string] $Text)

    Write-Host ''
    Write-Host $Text -ForegroundColor Cyan
    Write-Host ('-' * $Text.Length) -ForegroundColor Cyan
}

$mysql = Get-Command mysql -ErrorAction SilentlyContinue

if ($null -eq $mysql) {
    Write-Host '[FAIL] The mysql client is not on PATH. Add your MySQL bin directory to PATH and try again.' -ForegroundColor Red
    exit 1
}

$user = Read-Host 'MySQL user'

if ([string]::IsNullOrWhiteSpace($user)) {
    Write-Host '[FAIL] No user given.' -ForegroundColor Red
    exit 1
}

# -p with no value: the client prompts for the password itself, so nothing lands
# in this script, in the process list or in the shell history.
$connection = @('-h', $MySqlHost, '-P', "$Port", '-u', $user, '-p')

function Invoke-MySql {
    param(
        [string] $Sql,
        [switch] $AllowFailure
    )

    # -N drops the header row, -B gives tab-separated output.
    $output = & mysql @connection '-N' '-B' '-e' $Sql 2>&1
    $code = $LASTEXITCODE

    if ($code -ne 0 -and -not $AllowFailure) {
        Write-Host "[FAIL] MySQL refused the statement (exit $code):" -ForegroundColor Red
        $output | ForEach-Object { Write-Host "  $_" -ForegroundColor Red }
        exit 1
    }

    return [pscustomobject]@{
        ExitCode = $code
        Lines    = @($output | Where-Object { $_ -ne '' })
    }
}

Write-Section 'Test tenant databases'

$conditions = ($databasePatterns | ForEach-Object { "schema_name LIKE '$_'" }) -join ' OR '

$query = @"
SELECT s.schema_name,
       (SELECT COUNT(*) FROM information_schema.tables t WHERE t.table_schema = s.schema_name) AS tables
FROM information_schema.schemata s
WHERE $conditions
ORDER BY s.schema_name
"@

$result = Invoke-MySql -Sql $query

$candidates = @()
$rejected = @()

foreach ($line in $result.Lines) {
    $parts = $line -split "`t"
    $name = $parts[0]
    $tables = if ($parts.Count -gt 1) { $parts[1] } else { '?' }

    if ($name -notmatch $nameIsThrowaway -or $neverDrop -contains $name) {
        $rejected += $name
        continue
    }

    $candidates += [pscustomobject]@{ Name = $name; Tables = $tables }
}

Write-Host ("Patterns: " + ($databasePatterns -join '  ')) -ForegroundColor DarkGray
Write-Host ("Matched:  {0} database(s)" -f $candidates.Count)

foreach ($candidate in $candidates) {
    Write-Host ("  {0}  ({1} table(s))" -f $candidate.Name, $candidate.Tables)
}

if ($rejected.Count -gt 0) {
    Write-Host ''
    Write-Host ("Skipped {0} name(s) that matched the query but failed the second check:" -f $rejected.Count) -ForegroundColor Yellow
    $rejected | ForEach-Object { Write-Host "  $_" -ForegroundColor Yellow }
}

Write-Section 'Leftover MySQL accounts (listed only, never dropped)'

$accountConditions = ($accountPatterns | ForEach-Object { "user LIKE '$_'" }) -join ' OR '

$accounts = Invoke-MySql -Sql "SELECT user, host FROM mysql.user WHERE $accountConditions ORDER BY user" -AllowFailure

if ($accounts.ExitCode -ne 0) {
    Write-Host 'Could not read mysql.user with this account, which is normal: a development account holds' -ForegroundColor DarkGray
    Write-Host 'CREATE USER and nothing else on the mysql database. To see the leftovers, run as root:' -ForegroundColor DarkGray
    Write-Host ''
    Write-Host ("  SELECT user, host FROM mysql.user WHERE $accountConditions;") -ForegroundColor DarkGray
}
elseif ($accounts.Lines.Count -eq 0) {
    Write-Host 'None.'
}
else {
    Write-Host ("{0} account(s). Review and drop by hand if you are sure:" -f $accounts.Lines.Count)
    foreach ($line in $accounts.Lines) {
        $parts = $line -split "`t"
        Write-Host ("  DROP USER '{0}'@'{1}';" -f $parts[0], $parts[1])
    }
}

if (-not $Drop) {
    Write-Section 'Dry run'
    Write-Host 'Nothing was dropped. Re-run with -Drop to drop the databases listed above.'
    exit 0
}

if ($candidates.Count -eq 0) {
    Write-Section 'Nothing to drop'
    Write-Host 'No database matched both the patterns and the second check.'
    exit 0
}

Write-Section 'Confirm'
Write-Host ("About to DROP {0} database(s). This cannot be undone." -f $candidates.Count) -ForegroundColor Yellow
Write-Host 'Type YES (capitals) to continue, anything else to abort.' -ForegroundColor Yellow

$answer = Read-Host 'Confirm'

if ($answer -ne 'YES') {
    Write-Host 'Aborted. Nothing was dropped.'
    exit 0
}

$statements = @()
$confirmed = @()

foreach ($candidate in $candidates) {
    # Third and last check, immediately before the statement is built.
    if ($candidate.Name -notmatch $nameIsThrowaway -or $neverDrop -contains $candidate.Name) {
        Write-Host ("  skipped {0}: not a throwaway tenant database name" -f $candidate.Name) -ForegroundColor Yellow
        continue
    }

    $confirmed += $candidate.Name
    $statements += ("DROP DATABASE ``{0}``;" -f $candidate.Name)
}

if ($confirmed.Count -eq 0) {
    Write-Section 'Nothing to drop'
    Write-Host 'Every matched name failed the final check.'
    exit 0
}

# One mysql invocation for the whole batch, so the client prompts for the password
# once instead of once per database. The statements go into a temp file that the
# client reads with `source`, not into a single -e string: with over a thousand
# names the -e argument would pass the Windows command-line length limit. A temp
# file is used rather than stdin because the mysql client's password prompt and a
# redirected stdin do not mix reliably (and PowerShell re-encodes what it pipes to
# a native program). The file holds nothing but the DROP statements, never a
# password, and is deleted in the finally block below.
#
# No --force: the client stops at the first statement the server refuses.
$scriptPath = [System.IO.Path]::Combine(
    [System.IO.Path]::GetTempPath(),
    ('ots-drop-' + [guid]::NewGuid().ToString('N') + '.sql')
)

$batchExitCode = 0
$batchOutput = @()

try {
    [System.IO.File]::WriteAllLines($scriptPath, [string[]] $statements, [System.Text.UTF8Encoding]::new($false))

    Write-Host ''
    Write-Host ("Dropping {0} database(s) in one batch. The password is asked once." -f $confirmed.Count)

    # `source` takes the rest of the line as the file name. Forward slashes so the
    # client does not read a backslash as an escape.
    $sourceCommand = 'source ' + ($scriptPath -replace '\\', '/')

    $batchOutput = @(& mysql @connection '-N' '-B' '-e' $sourceCommand 2>&1)
    $batchExitCode = $LASTEXITCODE
}
finally {
    if (Test-Path -LiteralPath $scriptPath) {
        Remove-Item -LiteralPath $scriptPath -Force -ErrorAction SilentlyContinue
    }
}

if ($batchExitCode -ne 0) {
    Write-Host ("[FAIL] MySQL refused a statement and the batch stopped (exit {0}):" -f $batchExitCode) -ForegroundColor Red
    $batchOutput | Where-Object { $_ -ne '' } | ForEach-Object { Write-Host "  $_" -ForegroundColor Red }
}

# Measure the result rather than trusting the count we tried to drop.
$after = Invoke-MySql -Sql ("SELECT schema_name FROM information_schema.schemata WHERE $conditions ORDER BY schema_name")

$remaining = @($after.Lines | Where-Object { $confirmed -contains ($_ -split "`t")[0] })
$dropped = $confirmed.Count - $remaining.Count

Write-Host ''
Write-Host ("Dropped {0}, {1} remaining. No MySQL account was touched." -f $dropped, $remaining.Count) `
    -ForegroundColor $(if ($batchExitCode -eq 0) { 'Green' } else { 'Red' })

if ($batchExitCode -ne 0) {
    exit 1
}
