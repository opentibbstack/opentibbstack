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
      - It never reads .env and never takes a password on the command line. Without
        -Credential it prompts for the MySQL user and lets the mysql client prompt for the
        password (`-p`), so no credential reaches PowerShell at all, and none is stored,
        logged, echoed or left in the shell history. With -Credential, which is for a
        local development machine and a loopback host only, the password is held in memory
        and written into each mysql child's own environment block; see that parameter for
        what this does and does not protect.

.PARAMETER Drop
    Actually drop the databases that matched. Without this, nothing is dropped.

.PARAMETER ListOnly
    List the matched databases and nothing else: no MySQL account listing, no dry-run
    banner. The matched names also go to the success stream, so a calling script gets a
    string array and never has to parse the printed lines. Skipping the account listing
    saves the second mysql invocation, so a listing run asks for the password once rather
    than twice. Refused together with -Drop: this switch never drops anything.

.PARAMETER MySqlUser
    The MySQL user. When given, the script does not prompt for it. When omitted, it asks,
    as it always has.

.PARAMETER Credential
    A MySQL user and password, so a caller that already asked for the password can run a
    listing without a second prompt. For a local development machine only.

    With this parameter each mysql call is started through System.Diagnostics.Process with
    the password written into that one child's environment block as MYSQL_PWD. The
    password never reaches a command line, a file, the log, the screen, an error message
    or $env: in this session. What that does not cover: while each call runs, roughly a
    second, another process running as this user can read that child's environment, and a
    PowerShell string cannot be wiped from memory afterwards. Refused unless -MySqlHost is
    a loopback address, and refused outright with -Drop.

    Without this parameter nothing changes: the script prompts for the user and lets the
    mysql client prompt for the password through -p, and no password reaches PowerShell at
    all.

.PARAMETER MySqlClient
    Test seam. The client to run, 'mysql' by default. scripts\check-task.ps1 -SelfTest
    points it at a stand-in so it can prove how the password is handed over without a
    MySQL server. Leave it alone in normal use.

.PARAMETER MySqlClientPrefixArguments
    Test seam. Arguments placed before the client's own, so the stand-in above can be a
    script rather than an executable. Leave it alone in normal use.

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

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\clean-test-databases.ps1 -ListOnly

    Lists the matched databases only, and writes their names to the success stream.
    Drops nothing. Used by scripts\check-task.ps1 to count leftovers before and after a
    check run.
#>

[CmdletBinding()]
param(
    [switch] $Drop,
    [switch] $ListOnly,
    [string] $MySqlUser,
    [pscredential] $Credential,
    [string] $MySqlHost = '127.0.0.1',
    [int] $Port = 3306,
    # Test seams. They exist so scripts\check-task.ps1 -SelfTest can put a stand-in in
    # place of the mysql client and prove how the password is handed over without a MySQL
    # server. Leave them alone in normal use.
    [string] $MySqlClient = 'mysql',
    [string[]] $MySqlClientPrefixArguments = @()
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Every guard below is refused here: before the mysql client is looked for, before the
# user is prompted, and before a single statement is sent.

# -ListOnly is a reporting mode and -Drop is a destructive one.
if ($ListOnly -and $Drop) {
    Write-Host '[FAIL] -ListOnly and -Drop cannot be used together. -ListOnly never drops anything.' -ForegroundColor Red
    exit 1
}

# -Credential puts the password in the environment of each mysql child. That is for a
# local development machine and a reporting run, never for a destructive one: -Drop keeps
# the client's own password prompt.
if ($null -ne $Credential -and $Drop) {
    Write-Host '[FAIL] -Credential cannot be used with -Drop. Run the drop without it and let the mysql client ask for the password.' -ForegroundColor Red
    exit 1
}

# MYSQL_PWD travels no further than this machine, so the host must be this machine.
$loopbackHosts = @('127.0.0.1', '::1', 'localhost')

if ($null -ne $Credential -and $loopbackHosts -notcontains $MySqlHost.ToLowerInvariant()) {
    Write-Host ("[FAIL] -Credential is only accepted for a loopback host ({0}). This run names '{1}'." -f ($loopbackHosts -join ', '), $MySqlHost) -ForegroundColor Red
    exit 1
}

# Both given and disagreeing is a mistake worth refusing rather than silently resolving.
if ($null -ne $Credential -and -not [string]::IsNullOrWhiteSpace($MySqlUser) -and $Credential.UserName -ne $MySqlUser) {
    Write-Host ("[FAIL] -MySqlUser says '{0}' and -Credential carries '{1}'. Give one, or make them agree." -f $MySqlUser, $Credential.UserName) -ForegroundColor Red
    exit 1
}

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

$mysql = Get-Command $MySqlClient -ErrorAction SilentlyContinue

if ($null -eq $mysql) {
    Write-Host ("[FAIL] The mysql client '{0}' was not found. Add your MySQL bin directory to PATH and try again." -f $MySqlClient) -ForegroundColor Red
    exit 1
}

if ($null -ne $Credential) { $user = $Credential.UserName }
elseif (-not [string]::IsNullOrWhiteSpace($MySqlUser)) { $user = $MySqlUser }
else { $user = Read-Host 'MySQL user' }

if ([string]::IsNullOrWhiteSpace($user)) {
    Write-Host '[FAIL] No user given.' -ForegroundColor Red
    exit 1
}

# Without -Credential: -p with no value, so the client prompts for the password itself and
# nothing lands in this script, in the process list or in the shell history. With
# -Credential there is no -p at all; see Invoke-MySqlAsChild below.
$connection = @($MySqlClientPrefixArguments) + @('-h', $MySqlHost, '-P', "$Port", '-u', $user)

if ($null -eq $Credential) { $connection += '-p' }

function ConvertTo-CommandLineArgument {
    # Quotes one token for a Windows command line. The only values that reach it are this
    # script's own constants, a host, a port, a user name and the SQL below, none of which
    # contains a double quote or ends in a backslash.
    param([Parameter(Mandatory)] [AllowEmptyString()] [string] $Token)

    if ($Token -eq '') { return '""' }
    if ($Token -notmatch '[\s"]') { return $Token }

    return '"' + ($Token -replace '"', '\"') + '"'
}

function Invoke-MySqlAsChild {
    <#
        Runs one mysql statement with the password in the environment of that one child
        process and nowhere else.

        ProcessStartInfo.Environment starts as a copy of this process's variables; writing
        MYSQL_PWD into it changes the child's block only, so $env:MYSQL_PWD in this session
        stays untouched and the password never reaches a command line, a file or the shell
        history. What it cannot hide: while the child runs, another process running as this
        user can read that child's environment, and a PowerShell string cannot be wiped
        from memory. That is why this path is for a loopback host on a development machine
        and is refused with -Drop.
    #>
    param(
        [Parameter(Mandatory)] [AllowEmptyString()] [string] $Sql,
        [Parameter(Mandatory)] [pscredential] $ClientCredential
    )

    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = (Get-Command $MySqlClient).Source
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true

    $utf8NoBom = [System.Text.UTF8Encoding]::new($false)
    $psi.StandardOutputEncoding = $utf8NoBom
    $psi.StandardErrorEncoding = $utf8NoBom

    # -N drops the header row, -B gives tab-separated output. No -p and no password here:
    # these are the arguments any other process can read.
    $tokens = @($connection) + @('-N', '-B', '-e', $Sql)
    $psi.Arguments = (@($tokens | ForEach-Object { ConvertTo-CommandLineArgument -Token $_ }) -join ' ')

    # The one place the password exists outside the credential object. Written straight
    # into the child's environment block and dropped immediately after.
    $psi.Environment['MYSQL_PWD'] = $ClientCredential.GetNetworkCredential().Password

    $child = New-Object System.Diagnostics.Process
    $child.StartInfo = $psi

    $lines = New-Object System.Collections.Generic.List[string]

    try {
        [void] $child.Start()

        # Read both streams to the end before waiting, so neither pipe can fill and stall
        # the child. Standard error is text here and is never merged with 2>&1, which would
        # make it an error record and, under this script's Stop preference, terminating.
        $outText = $child.StandardOutput.ReadToEnd()
        $errText = $child.StandardError.ReadToEnd()

        $child.WaitForExit()

        foreach ($text in @($outText, $errText)) {
            if ([string]::IsNullOrEmpty($text)) { continue }
            foreach ($line in ($text -split "`r?`n")) { $lines.Add($line) }
        }

        return [pscustomobject]@{
            ExitCode = $child.ExitCode
            Lines    = @($lines | Where-Object { $_ -ne '' })
        }
    }
    finally {
        # Not required for correctness, but it keeps the plaintext copy out of the
        # ProcessStartInfo for the rest of the run.
        $psi.Environment['MYSQL_PWD'] = ''
        $child.Dispose()
    }
}

function Invoke-MySql {
    param(
        [string] $Sql,
        [switch] $AllowFailure
    )

    if ($null -ne $Credential) {
        $result = Invoke-MySqlAsChild -Sql $Sql -ClientCredential $Credential
        $code = $result.ExitCode
        $output = $result.Lines
    }
    else {
        # -N drops the header row, -B gives tab-separated output.
        $output = & $MySqlClient @connection '-N' '-B' '-e' $Sql 2>&1
        $code = $LASTEXITCODE
    }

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

if ($ListOnly) {
    # The matched names go to the success stream, so a caller receives a string array and
    # never parses the lines printed above. Everything below this point is skipped: the
    # account listing is a second mysql invocation, and skipping it is what keeps a
    # listing run to one password prompt.
    foreach ($candidate in $candidates) {
        Write-Output $candidate.Name
    }

    exit 0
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

    $batchOutput = @(& $MySqlClient @connection '-N' '-B' '-e' $sourceCommand 2>&1)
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
