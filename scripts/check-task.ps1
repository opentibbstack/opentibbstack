<#
.SYNOPSIS
    The one command to run before committing a task: the task review, and optionally a
    before-and-after count of the test tenant databases left on the development machine.

.DESCRIPTION
    Runs scripts\review-task.ps1 and shows a short version of its output on screen. The
    full output always goes to a log file outside the repository.

    With -WithDatabaseCheck it also runs scripts\clean-test-databases.ps1 -ListOnly before
    the review (N1) and again after it (N2), compares the two name sets itself and prints
    the verdict. Use it for a task that touched database code; leave it off for a task
    that did not.

    The review runs as its own process, started through System.Diagnostics.Process with
    both of its streams redirected and read line by line. Its standard error is ordinary
    text: it is read from the stream itself and never passes through PowerShell's 2>&1
    redirection, which would turn each line into an error record and, under
    $ErrorActionPreference = 'Stop', make the first one a terminating error. Composer
    echoes every script line it runs to standard error, so that mattered on the first
    line of the first check.

    What it never does:

      - It never drops anything. It passes -ListOnly, never -Drop, and the two switches
        are refused together. The -Drop flow is unchanged and stays a separate command.
      - Without -MySqlUser it handles no password at all. Each listing run lets the mysql
        client prompt for the password itself, exactly as running the script by hand does:
        two prompts for the whole task instead of the four it used to take, because
        -ListOnly skips the second mysql invocation of each run.
      - With -MySqlUser it asks for the password once, holds it as a PSCredential and
        hands it to both listing runs, so one prompt covers the whole task. The password
        goes no further than the environment block of each mysql child. For a local
        development machine only; see -MySqlUser and the listing script's -Credential for
        what that does and does not protect.
      - It never kills the review. If this script itself fails while the review is still
        running, it waits for the review to end, says so, counts the leftover databases
        anyway and reports the error last.
      - It never reads an environment file and writes no credential to the log.

    On screen:

      - the flags section of the review (every == heading, every [OK] and [CHECK] line
        and the detail lines under them),
      - the Deptrac report block,
      - the Pest tests and duration lines,
      - any failure line from the check run,
      - a "still running" line every 15 seconds, which is never written to the log and
        never replaces a line,
      - the N1/N2 verdict and the log path.

    Everything else is in the log. Each log line is written and flushed as it arrives and
    the file is shared for reading, so the log can be watched live with
    Get-Content -Wait and the 30-line tail of a failed run is never empty.

    Exit code: 0 when the checks pass, even if the review flagged items for review, since
    a normal task review carries expected flags. Non-zero only for a hard failure: the
    checks failed, php is not on PATH, N1 and N2 differ, or this script itself failed.

    This script is for a developer machine only. It is not part of the application, CI
    never runs it and no application code calls it. It is ASCII only on purpose, so it
    reads the same whatever encoding the host assumes.

.PARAMETER WithDatabaseCheck
    Also count the leftover test tenant databases before and after the review and compare
    the two. Aliased to -WithDb. Not -Db: PowerShell's own -Debug parameter already holds
    that alias.

.PARAMETER MySqlUser
    The MySQL user for the two listing runs. Given it, nothing prompts for a user, and
    with -WithDatabaseCheck the password is asked once, here, and reused for both runs, so
    it is the only prompt of the whole task. The password is held as a PSCredential and reaches
    the mysql client through the environment block of each child process, never a command
    line, a file, the log or the screen.

    This is for a local development machine. While each mysql call runs, about a second,
    another process running as this user can read that child's environment block, and a
    PowerShell string cannot be wiped from memory afterwards. The listing script refuses
    the credential for anything but a loopback host, and refuses it outright with -Drop.

    Omit it and nothing changes: each listing run prompts for the user and lets the mysql
    client prompt for the password, two prompts for the task, and no password reaches
    PowerShell at all.

.PARAMETER SelfTest
    Run this script's own checks on its line filter, its review-outcome reader, its N1/N2
    comparison and its child-process reader. Touches no database, no git repository and
    no network, and never runs the review. Prints a pass or fail line per case.

.PARAMETER MySqlHost
    The MySQL host, passed through to the listing script. Defaults to 127.0.0.1.

.PARAMETER Port
    The MySQL port, passed through to the listing script. Defaults to 3306.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1

    The review only. For a task with no database code.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1 -WithDatabaseCheck

    N1, the review, N2 and the verdict. Asks for the MySQL user and password twice, once
    per listing run.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1 -SelfTest

    This script's own checks. No database, no git, no network.
#>

[CmdletBinding()]
param(
    # Not -Db: PowerShell's own -Debug parameter, which [CmdletBinding()] adds, already
    # holds the alias `db`, and a second one is refused when the script is parsed.
    [Alias('WithDb')]
    [switch] $WithDatabaseCheck,
    [switch] $SelfTest,
    [string] $MySqlUser,
    [string] $MySqlHost = '127.0.0.1',
    [int] $Port = 3306
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$reviewScript = Join-Path $PSScriptRoot 'review-task.ps1'
$cleanScript = Join-Path $PSScriptRoot 'clean-test-databases.ps1'

# The host this script is running in, so the review runs under the same PowerShell. Max's
# documented invocation makes this C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe,
# that is Windows PowerShell 5.1. The review runs as its own process: its output is
# captured whole, its Set-Location stays in its own process, and this script's strict mode
# does not reach it.
$psExe = (Get-Process -Id $PID).Path
if ([string]::IsNullOrWhiteSpace($psExe)) { $psExe = 'powershell' }

# --------------------------------------------------------------------------------------
# The parts with logic in them. -SelfTest drives every one of these.
# --------------------------------------------------------------------------------------

function New-FilterState {
    # The filter reads the transcript a line at a time, so what it has already seen has to
    # live somewhere. InChecks turns on at the "== Checks" heading, after which the
    # review's own indented detail lines are gone and the checks' output begins.
    return [pscustomobject]@{
        InChecks  = $false
        InDeptrac = $false
    }
}

function Remove-AnsiCodes {
    <#
        Strips terminal escape sequences and stray control characters, so a pattern can be
        matched against the words of a line and not against its colouring.

        Pest colours its output through Termwind, which emits ANSI whether or not standard
        output is a terminal, so its summary lines arrive as an escape sequence followed by
        the indentation. Deptrac and PHPStan go through Symfony Console, which drops colour
        when standard output is redirected, which is why only Pest's lines were affected.
        review-task.ps1's own lines are colourless here as well: Write-Host in Windows
        PowerShell 5.1 sets console attributes rather than writing escapes, and those are
        lost through a pipe.

        The expressions are written with \x1B so this file stays ASCII.
    #>
    param([AllowEmptyString()] [string] $Text)

    # CSI: ESC [ parameters intermediates final.
    $clean = [regex]::Replace($Text, '\x1B\[[0-9;?]*[ -/]*[@-~]', '')
    # OSC: ESC ] ... BEL or ESC \.
    $clean = [regex]::Replace($clean, '\x1B\][^\x07\x1B]*(\x07|\x1B\\)', '')
    # Any other two-character escape.
    $clean = [regex]::Replace($clean, '\x1B[@-_]', '')
    # Leftover control characters, tab and the line endings excepted.
    return [regex]::Replace($clean, '[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]', '')
}

function Test-ScreenLine {
    param(
        [Parameter(Mandatory)] $State,
        [AllowEmptyString()] [string] $Line
    )

    # Matched against the line with its colouring removed. The caller keeps the original
    # for the log and the screen.
    $text = (Remove-AnsiCodes -Text $Line).TrimEnd()

    if ($text -eq '') { return $false }

    # The review's own structure: headings and verdicts, in both phases.
    if ($text -match '^\s*==\s') {
        if ($text -match '^\s*==\s+Checks\b') { $State.InChecks = $true }
        return $true
    }

    # Not ^\[: review-task.ps1 writes its own [OK] and [CHECK] at column 0, but PHPStan
    # prints its verdict as a Symfony block, " [OK] No errors", indented by a space.
    if ($text -match '^\s*\[(CHECK|OK)\]') { return $true }

    if ($text -match '^\s*(Nothing flagged\.|\d+ item\(s\) to look at)') { return $true }

    if (-not $State.InChecks) {
        # Before the checks, the indented lines are the changed files, the risky lines a
        # flag is reporting and the names the second check rejected. All wanted.
        if ($text -match '^\s{2,}\S') { return $true }
        return $false
    }

    # The Deptrac report block, from its Report header to its Errors row.
    if ($text -match '^\s*Report\s*$') {
        $State.InDeptrac = $true
        return $true
    }

    if ($State.InDeptrac) {
        if ($text -match '^\s*Errors\s+\d+') { $State.InDeptrac = $false }
        return $true
    }

    # Pest's closing lines.
    if ($text -match '^\s*(Tests|Duration):\s') { return $true }

    # Anything that reads like a failure. A check that fails must reach the screen even
    # when the rest of its output does not.
    if ($text -match '^\s*(FAIL|FAILED|ERROR)\b') { return $true }
    if ($text -match '\[ERROR\]') { return $true }
    if ($text -match 'returned with error code') { return $true }
    if ($text -match '^\s*(PHP )?(Fatal error|Parse error)') { return $true }
    if ($text -match '^\s*In\s+\S+\s+line\s+\d+:') { return $true }

    return $false
}

function Select-ScreenLines {
    param([string[]] $Lines)

    $state = New-FilterState
    $kept = @()

    foreach ($line in $Lines) {
        if (Test-ScreenLine -State $state -Line $line) { $kept += $line }
    }

    return $kept
}

function Get-ReviewOutcome {
    param([string[]] $Lines)

    # Same treatment as the filter: judge the words, not the colouring or the indentation.
    $clean = @($Lines | ForEach-Object { (Remove-AnsiCodes -Text $_).TrimEnd() })

    $flags = 0

    foreach ($line in $clean) {
        $match = [regex]::Match($line, '^\s*(\d+) item\(s\) to look at')
        if ($match.Success) { $flags = [int] $match.Groups[1].Value }
    }

    return [pscustomobject]@{
        NothingChanged = [bool] @($clean | Where-Object { $_ -match 'Nothing changed since the last commit' }).Count
        PhpMissing     = [bool] @($clean | Where-Object { $_ -match '^\s*\[CHECK\]\s+php is not on PATH' }).Count
        ChecksFailed   = [bool] @($clean | Where-Object { $_ -match '^\s*\[CHECK\]\s+Checks FAILED' }).Count
        Flags          = $flags
    }
}

function Compare-DatabaseList {
    param(
        [AllowEmptyCollection()] [string[]] $Before,
        [AllowEmptyCollection()] [string[]] $After
    )

    $n1 = @($Before | Where-Object { $_ } | Sort-Object -Unique)
    $n2 = @($After | Where-Object { $_ } | Sort-Object -Unique)

    $added = @($n2 | Where-Object { $n1 -notcontains $_ })
    $removed = @($n1 | Where-Object { $n2 -notcontains $_ })

    $equal = ($added.Count -eq 0 -and $removed.Count -eq 0)
    $lines = @()

    if ($equal) {
        $lines += ("N1 == N2  (Matched: {0} database(s))" -f $n1.Count)
    }
    else {
        $lines += ("N1 != N2  (Matched: N1 {0} database(s), N2 {1} database(s))" -f $n1.Count, $n2.Count)

        if ($added.Count -gt 0) {
            $lines += ("  +{0} left behind by this run:" -f $added.Count)
            $lines += (@($added | Select-Object -First 10) | ForEach-Object { "      $_" })
            if ($added.Count -gt 10) { $lines += ("      ... and {0} more" -f ($added.Count - 10)) }
        }

        if ($removed.Count -gt 0) {
            $lines += ("  -{0} no longer there:" -f $removed.Count)
            $lines += (@($removed | Select-Object -First 10) | ForEach-Object { "      $_" })
            if ($removed.Count -gt 10) { $lines += ("      ... and {0} more" -f ($removed.Count - 10)) }
        }
    }

    return [pscustomobject]@{
        Equal   = $equal
        Added   = $added
        Removed = $removed
        Lines   = $lines
    }
}

function Get-ChildArguments {
    # -EncodedCommand carries a script with no quoting at all, so a test case can send a
    # child any statement without fighting the command line.
    param([Parameter(Mandatory)] [string] $Script)

    $bytes = [System.Text.Encoding]::Unicode.GetBytes($Script)

    return ('-NoProfile -ExecutionPolicy Bypass -EncodedCommand ' + [Convert]::ToBase64String($bytes))
}

function Invoke-TaskSequence {
    <#
        The order of the run, in one place so it can be proven: the count before the
        review, then the review, then the count after it.

        Nothing is caught here. If the count before the review fails, whether from a wrong
        password, a server that is not running or a missing client, the exception leaves this
        function and neither the review nor the count after it runs, so a failed first
        listing costs seconds instead of the four minutes the checks take.
    #>
    param(
        [Parameter(Mandatory)] [scriptblock] $ListBefore,
        [Parameter(Mandatory)] [scriptblock] $RunReview,
        [Parameter(Mandatory)] [scriptblock] $ListAfter
    )

    $null = & $ListBefore
    $null = & $RunReview
    $null = & $ListAfter
}

function New-LogWriter {
    <#
        The log writer, as the run uses it and as -SelfTest checks it.

        UTF-8 without a byte order mark, so Get-Content -Encoding UTF8 reads back exactly
        what the child produced. FileShare::ReadWrite so the log can be watched with
        Get-Content -Wait while the run is going, and AutoFlush so the file never lags
        behind the screen.
    #>
    param([Parameter(Mandatory)] [string] $Path)

    $stream = [System.IO.FileStream]::new(
        $Path,
        [System.IO.FileMode]::Create,
        [System.IO.FileAccess]::Write,
        [System.IO.FileShare]::ReadWrite
    )

    $logWriter = [System.IO.StreamWriter]::new($stream, [System.Text.UTF8Encoding]::new($false))
    $logWriter.AutoFlush = $true

    return $logWriter
}

function Invoke-ChildLines {
    <#
        Starts a child process and hands every line of both its streams to -OnLine, in
        arrival order, as plain text.

        Standard error is read from the stream, not merged with 2>&1. That is the whole
        point: 2>&1 on a native command turns each stderr line into an ErrorRecord, and
        under $ErrorActionPreference = 'Stop' the first one becomes a terminating error.
        Composer writes the name of every script line it runs to stderr, so the review's
        first check used to end the run.

        -OnHeartbeat is called with the whole seconds elapsed, at most once per
        -HeartbeatSeconds, while the child is still producing nothing or producing a lot.
        The process object is published through -ProcessRef before the first read, so a
        caller that fails later can wait for the child rather than abandon or kill it.
    #>
    param(
        [Parameter(Mandatory)] [string] $FilePath,
        [Parameter(Mandatory)] [AllowEmptyString()] [string] $Arguments,
        [Parameter(Mandatory)] [scriptblock] $OnLine,
        [scriptblock] $OnHeartbeat,
        [double] $HeartbeatSeconds = 15,
        [Parameter(Mandatory)] [ref] $ProcessRef
    )

    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $FilePath
    $psi.Arguments = $Arguments
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true

    # Decode both streams as UTF-8. Without this, .NET decodes the child's bytes with the
    # parent's Console::OutputEncoding, which on a Windows console is an OEM code page:
    # Pest's check mark arrives as UTF-8 E2 9C 93, is read as three CP850 characters and
    # is then written to the log as those three characters, so the log itself is wrong and
    # not just its display. php, composer and the checks all emit UTF-8.
    $utf8NoBom = [System.Text.UTF8Encoding]::new($false)
    $psi.StandardOutputEncoding = $utf8NoBom
    $psi.StandardErrorEncoding = $utf8NoBom

    $child = New-Object System.Diagnostics.Process
    $child.StartInfo = $psi

    [void] $child.Start()
    $ProcessRef.Value = $child

    $clock = [System.Diagnostics.Stopwatch]::StartNew()
    $nextBeat = $HeartbeatSeconds

    $outTask = $child.StandardOutput.ReadLineAsync()
    $errTask = $child.StandardError.ReadLineAsync()

    while ($null -ne $outTask -or $null -ne $errTask) {
        if ($null -ne $OnHeartbeat -and $clock.Elapsed.TotalSeconds -ge $nextBeat) {
            $null = & $OnHeartbeat ([int] [math]::Round($clock.Elapsed.TotalSeconds))
            while ($nextBeat -le $clock.Elapsed.TotalSeconds) { $nextBeat += $HeartbeatSeconds }
        }

        $tasks = @()
        if ($null -ne $outTask) { $tasks += $outTask }
        if ($null -ne $errTask) { $tasks += $errTask }

        # A timeout rather than a blocking read, so the heartbeat above still runs while
        # the child is quiet. 200 ms costs nothing over a check that takes minutes.
        $index = [System.Threading.Tasks.Task]::WaitAny([System.Threading.Tasks.Task[]] $tasks, 200)

        if ($index -lt 0) { continue }

        $finished = $tasks[$index]
        $line = $finished.Result
        $fromStdout = ($finished -eq $outTask)

        if ($null -eq $line) {
            # End of that stream.
            if ($fromStdout) { $outTask = $null } else { $errTask = $null }
            continue
        }

        # A child PowerShell whose error stream is redirected serialises its own progress
        # and error records as CLIXML: a "#< CLIXML" marker and one long <Objs> line.
        # Starting a PowerShell emits one of these on its own ("Preparing modules for
        # first use"), which is noise in a transcript and nothing a reader wants. Text
        # written by a native child, which is what composer, php and the checks produce,
        # passes through untouched.
        if ($line.TrimStart() -eq '#< CLIXML' -or $line -match '^\s*<Objs\b') {
            if ($fromStdout) { $outTask = $child.StandardOutput.ReadLineAsync() }
            else { $errTask = $child.StandardError.ReadLineAsync() }
            continue
        }

        $null = & $OnLine $line

        if ($fromStdout) { $outTask = $child.StandardOutput.ReadLineAsync() }
        else { $errTask = $child.StandardError.ReadLineAsync() }
    }

    $child.WaitForExit()

    return $child.ExitCode
}

# --------------------------------------------------------------------------------------
# -SelfTest
# --------------------------------------------------------------------------------------

function Invoke-SelfTest {
    $script:selfTestPassed = 0
    $script:selfTestFailed = 0

    function Assert-That {
        param([string] $Name, [bool] $Condition, [string] $Detail = '')

        if ($Condition) {
            Write-Host "[PASS] $Name" -ForegroundColor Green
            $script:selfTestPassed++
        }
        else {
            Write-Host "[FAIL] $Name" -ForegroundColor Red
            if ($Detail -ne '') { Write-Host "       $Detail" -ForegroundColor Red }
            $script:selfTestFailed++
        }
    }

    Write-Host ''
    Write-Host 'N1/N2 comparison' -ForegroundColor Cyan

    $same = Compare-DatabaseList -Before @('ots_t_1_testing', 'ots_t_2_testing') -After @('ots_t_2_testing', 'ots_t_1_testing')
    Assert-That 'equal sets, order ignored, report equal' ($same.Equal -and $same.Lines.Count -eq 1)
    Assert-That 'equal sets print the matched figure' ($same.Lines[0] -eq 'N1 == N2  (Matched: 2 database(s))') $same.Lines[0]

    $grew = Compare-DatabaseList -Before @('ots_t_1_testing') -After @('ots_t_1_testing', 'ots_t_2_testing', 'ots_t_3_testing')
    Assert-That 'N2 larger is not equal' (-not $grew.Equal)
    Assert-That 'N2 larger names the two left behind' ($grew.Added.Count -eq 2 -and $grew.Removed.Count -eq 0)
    Assert-That 'N2 larger prints both figures' ($grew.Lines[0] -eq 'N1 != N2  (Matched: N1 1 database(s), N2 3 database(s))') $grew.Lines[0]
    Assert-That 'N2 larger lists the new names' (@($grew.Lines | Where-Object { $_ -match 'ots_t_3_testing' }).Count -eq 1)

    $shrank = Compare-DatabaseList -Before @('ots_t_1_testing', 'ots_t_2_testing') -After @('ots_t_2_testing')
    Assert-That 'N2 smaller is not equal' (-not $shrank.Equal)
    Assert-That 'N2 smaller names what went' ($shrank.Removed.Count -eq 1 -and $shrank.Added.Count -eq 0)

    $empty = Compare-DatabaseList -Before @() -After @()
    Assert-That 'two empty sets are equal' ($empty.Equal)
    Assert-That 'two empty sets report zero' ($empty.Lines[0] -eq 'N1 == N2  (Matched: 0 database(s))') $empty.Lines[0]

    $single = Compare-DatabaseList -Before @('ots_t_9_testing') -After @('ots_t_9_testing')
    Assert-That 'one name each side is equal' ($single.Equal -and $single.Lines[0] -eq 'N1 == N2  (Matched: 1 database(s))')

    $blanks = Compare-DatabaseList -Before @('', 'ots_t_1_testing') -After @('ots_t_1_testing', '')
    Assert-That 'blank lines are ignored' ($blanks.Equal -and $blanks.Lines[0] -eq 'N1 == N2  (Matched: 1 database(s))')

    $many = Compare-DatabaseList -Before @() -After @(1..12 | ForEach-Object { "ots_t_${_}_testing" })
    Assert-That 'a long list is capped and counted' (@($many.Lines | Where-Object { $_ -match 'and 2 more' }).Count -eq 1)

    Write-Host ''
    Write-Host 'Screen filter, passing run' -ForegroundColor Cyan

    $green = @(
        '',
        '== Changed files (compare with the plan Claude showed you)',
        '   M skeleton/app/Example.php',
        '',
        '== Protected files',
        '[OK]    No protected files changed',
        '',
        '== Risky lines added',
        '[CHECK] Raw SQL (rule 21): 1 line(s)',
        '          $rows = $connection->query($statement);',
        '',
        '== Checks (run here, not taken from Claude''s report)',
        'Laravel Pint 1.18.1',
        '  ..............................................',
        '  PASS   ................................ 412 files',
        'Note: Using configuration file phpstan.neon.',
        ' 412/412 [============================] 100%',
        '[OK] No errors',
        ' ------------------- -------',
        '  Report',
        ' ------------------- -------',
        '  Violations          0',
        '  Skipped violations  0',
        '  Uncovered           0',
        '  Allowed             1764',
        '  Warnings            0',
        '  Errors              0',
        ' ------------------- -------',
        '   PASS  Tests\Unit\ExampleTest',
        '  + it does the thing                                        0.31s',
        '  Tests:    1136 passed (3312 assertions)',
        '  Duration: 214.07s',
        '[OK]    Checks passed',
        '',
        '1 item(s) to look at before committing.'
    )

    $kept = Select-ScreenLines -Lines $green

    Assert-That 'headings survive' (@($kept | Where-Object { $_ -match '^== ' }).Count -eq 4)
    Assert-That 'the changed file survives' (@($kept | Where-Object { $_ -match 'skeleton/app/Example\.php' }).Count -eq 1)
    Assert-That 'the flag and its detail line survive' (@($kept | Where-Object { $_ -match 'Raw SQL' }).Count -eq 1 -and @($kept | Where-Object { $_ -match 'connection->query' }).Count -eq 1)
    Assert-That 'the Deptrac report block survives whole' (@($kept | Where-Object { $_ -match '^\s*(Report|Violations|Skipped violations|Uncovered|Allowed|Warnings|Errors)\b' }).Count -eq 7)
    Assert-That 'the Pest tests line survives' (@($kept | Where-Object { $_ -match '^\s*Tests:\s+1136 passed' }).Count -eq 1)
    Assert-That 'the Pest duration line survives' (@($kept | Where-Object { $_ -match '^\s*Duration:\s+214\.07s' }).Count -eq 1)
    Assert-That 'the final summary survives' (@($kept | Where-Object { $_ -match '^1 item\(s\)' }).Count -eq 1)
    Assert-That 'the Pint banner is dropped' (@($kept | Where-Object { $_ -match 'Laravel Pint' }).Count -eq 0)
    Assert-That 'the PHPStan progress bar is dropped' (@($kept | Where-Object { $_ -match '412/412' }).Count -eq 0)
    Assert-That 'the per-test line is dropped' (@($kept | Where-Object { $_ -match 'it does the thing' }).Count -eq 0)
    Assert-That 'blank lines are dropped' (@($kept | Where-Object { $_ -eq '' }).Count -eq 0)

    Write-Host ''
    Write-Host 'Screen filter, failing run' -ForegroundColor Cyan

    $red = @(
        '== Checks (run here, not taken from Claude''s report)',
        '  ..............................................',
        '  FAIL   skeleton/app/Example.php',
        '    ---- begin diff ----',
        '    -<?php',
        '    ---- end diff ----',
        ' [ERROR] Found 3 errors',
        ' ------------------- -------',
        '  Report',
        ' ------------------- -------',
        '  Violations          2',
        '  Errors              0',
        ' ------------------- -------',
        '   FAILED  Tests\Feature\ExampleTest > it refuses tenant B',
        '  Failed asserting that false is true.',
        '  Tests:    1 failed, 1135 passed (3312 assertions)',
        '  Duration: 231.80s',
        'Script @php vendor/pestphp/pest/bin/pest handling the check event returned with error code 1',
        '[CHECK] Checks FAILED (exit code 1)',
        '',
        '2 item(s) to look at before committing.'
    )

    $keptRed = Select-ScreenLines -Lines $red

    Assert-That 'the Pint FAIL line reaches the screen' (@($keptRed | Where-Object { $_ -match '^\s*FAIL\s+skeleton/app/Example\.php' }).Count -eq 1)
    Assert-That 'the PHPStan error count reaches the screen' (@($keptRed | Where-Object { $_ -match '\[ERROR\] Found 3 errors' }).Count -eq 1)
    Assert-That 'the Deptrac violation count reaches the screen' (@($keptRed | Where-Object { $_ -match '^\s*Violations\s+2' }).Count -eq 1)
    Assert-That 'the failing Pest test reaches the screen' (@($keptRed | Where-Object { $_ -match '^\s*FAILED\s+Tests\\Feature' }).Count -eq 1)
    Assert-That 'the Pest failure totals reach the screen' (@($keptRed | Where-Object { $_ -match '1 failed, 1135 passed' }).Count -eq 1)
    Assert-That 'the composer error code line reaches the screen' (@($keptRed | Where-Object { $_ -match 'returned with error code 1' }).Count -eq 1)
    Assert-That 'the Checks FAILED verdict reaches the screen' (@($keptRed | Where-Object { $_ -match '^\[CHECK\]\s+Checks FAILED' }).Count -eq 1)
    Assert-That 'the diff body is dropped' (@($keptRed | Where-Object { $_ -match 'begin diff' }).Count -eq 0)

    Write-Host ''
    Write-Host 'Real indentation and colouring' -ForegroundColor Cyan

    # The escape sequences are built from code points so this file stays ASCII. $esc + '[2m'
    # is the dim sequence Termwind puts in front of a summary line; $esc + '[0m' is reset.
    $esc = [string][char] 0x1B
    $dim = $esc + '[2m'
    $reset = $esc + '[0m'

    # Verbatim from the log of Max's run, three leading spaces each.
    $realTests = '   Tests:    2103 passed (7693 assertions)'
    $realDuration = '   Duration: 245.24s'

    $realPass = Select-ScreenLines -Lines @(
        '== Checks (run here, not taken from Claude''s report)',
        $realTests,
        $realDuration
    )

    Assert-That 'the real indented Tests line is kept' (@($realPass | Where-Object { $_ -eq $realTests }).Count -eq 1) (($realPass | ForEach-Object { "[$_]" }) -join ' ')
    Assert-That 'the real indented Duration line is kept' (@($realPass | Where-Object { $_ -eq $realDuration }).Count -eq 1) (($realPass | ForEach-Object { "[$_]" }) -join ' ')

    # The same two lines as Pest actually emits them, colouring and all. This is the shape
    # that reached the filter and was dropped.
    $colouredTests = $dim + '   Tests:    2103 passed (7693 assertions)' + $reset
    $colouredDuration = '   ' + $dim + 'Duration:' + $reset + ' 245.24s'

    $colouredPass = Select-ScreenLines -Lines @(
        '== Checks (run here, not taken from Claude''s report)',
        $colouredTests,
        $colouredDuration
    )

    Assert-That 'a coloured Tests line is kept, escape ahead of the indent' (@($colouredPass | Where-Object { $_ -eq $colouredTests }).Count -eq 1) 'dropped'
    Assert-That 'a coloured Duration line is kept, escape inside the indent' (@($colouredPass | Where-Object { $_ -eq $colouredDuration }).Count -eq 1) 'dropped'
    Assert-That 'the kept line keeps its colouring for the screen and the log' (@($colouredPass | Where-Object { $_ -match '\x1B' }).Count -eq 2) 'the escapes were stripped from the output'

    # An indented failing summary of the same shape, with and without colouring.
    $failTests = '   Tests:    1 failed, 12 passed (34 assertions)'
    $failDuration = '   Duration: 12.34s'
    $failLine = '   FAILED  Tests\Feature\ExampleTest > it refuses tenant B'

    $failPass = Select-ScreenLines -Lines @(
        '== Checks (run here, not taken from Claude''s report)',
        ($dim + $failLine + $reset),
        $failTests,
        $failDuration,
        ' [ERROR] Found 3 errors',
        ' Fatal error: Allowed memory size exhausted',
        ' In Analyser.php line 42:'
    )

    Assert-That 'an indented failing summary is kept' (@($failPass | Where-Object { $_ -eq $failTests }).Count -eq 1) 'dropped'
    Assert-That 'its duration line is kept' (@($failPass | Where-Object { $_ -eq $failDuration }).Count -eq 1) 'dropped'
    Assert-That 'a coloured indented FAILED line is kept' (@($failPass | Where-Object { $_ -match 'it refuses tenant B' }).Count -eq 1) 'dropped'
    Assert-That 'an indented [ERROR] block is kept' (@($failPass | Where-Object { $_ -match '\[ERROR\] Found 3 errors' }).Count -eq 1) 'dropped'
    Assert-That 'an indented fatal error is kept' (@($failPass | Where-Object { $_ -match 'Fatal error' }).Count -eq 1) 'dropped'
    Assert-That 'an indented Symfony "In file line" is kept' (@($failPass | Where-Object { $_ -match 'In Analyser\.php line 42' }).Count -eq 1) 'dropped'

    # PHPStan's verdict is a Symfony block, indented by one space.
    $phpstanPass = Select-ScreenLines -Lines @(
        '== Checks (run here, not taken from Claude''s report)',
        ' [OK] No errors'
    )
    Assert-That 'PHPStan''s indented [OK] is kept' (@($phpstanPass | Where-Object { $_ -match '\[OK\] No errors' }).Count -eq 1) 'dropped'

    # Deptrac's real table is indented by two spaces.
    $deptracPass = Select-ScreenLines -Lines @(
        '== Checks (run here, not taken from Claude''s report)',
        ' ------------------- -------',
        '  Report',
        ' ------------------- -------',
        '  Violations          0',
        '  Errors              0'
    )
    Assert-That 'the real indented Deptrac block is kept' (@($deptracPass | Where-Object { $_ -match '^\s*(Report|Violations|Errors)\b' }).Count -eq 3) (($deptracPass | ForEach-Object { "[$_]" }) -join ' ')

    Assert-That 'Remove-AnsiCodes leaves the words and the indent alone' ((Remove-AnsiCodes -Text $colouredTests) -eq $realTests) ("[" + (Remove-AnsiCodes -Text $colouredTests) + "]")
    Assert-That 'Remove-AnsiCodes is a no-op on a plain line' ((Remove-AnsiCodes -Text $realDuration) -eq $realDuration)

    Write-Host ''
    Write-Host 'Review outcome' -ForegroundColor Cyan

    $outGreen = Get-ReviewOutcome -Lines $green
    Assert-That 'a passing run is not a hard failure' (-not $outGreen.ChecksFailed -and -not $outGreen.PhpMissing -and -not $outGreen.NothingChanged)
    Assert-That 'a passing run still reports its flag count' ($outGreen.Flags -eq 1)

    $outRed = Get-ReviewOutcome -Lines $red
    Assert-That 'a failing check is read as a failure' ($outRed.ChecksFailed)
    Assert-That 'a failing check reports its flag count' ($outRed.Flags -eq 2)

    $nothing = Get-ReviewOutcome -Lines @(
        '== Changed files (compare with the plan Claude showed you)',
        '[OK]    Nothing changed since the last commit'
    )
    Assert-That 'the early "nothing changed" exit is recognised' ($nothing.NothingChanged -and -not $nothing.ChecksFailed -and -not $nothing.PhpMissing)
    Assert-That 'the "nothing changed" line reaches the screen' (@(Select-ScreenLines -Lines @('[OK]    Nothing changed since the last commit')).Count -eq 1)

    $noPhp = Get-ReviewOutcome -Lines @(
        '== Checks (run here, not taken from Claude''s report)',
        '[CHECK] php is not on PATH in this terminal; fix PATH, reopen the terminal, run this script again',
        '',
        '1 item(s) to look at before committing.'
    )
    Assert-That 'the php-missing exit is recognised' ($noPhp.PhpMissing -and -not $noPhp.ChecksFailed)
    Assert-That 'the php-missing line reaches the screen' (@(Select-ScreenLines -Lines @('[CHECK] php is not on PATH in this terminal; fix PATH, reopen the terminal, run this script again')).Count -eq 1)

    Write-Host ''
    Write-Host 'Child process reader' -ForegroundColor Cyan
    Write-Host ("       host that starts the review and these children: {0}" -f $psExe) -ForegroundColor DarkGray
    Write-Host ("       `$ErrorActionPreference during these cases: {0}" -f $ErrorActionPreference) -ForegroundColor DarkGray

    # (a) a line on stderr, then exit 0. This is the shape that killed the first real run:
    # composer echoes its script lines to stderr.
    $linesA = [System.Collections.Generic.List[string]]::new()
    $procA = $null
    $threwA = ''
    $codeA = -1

    try {
        $codeA = Invoke-ChildLines `
            -FilePath $psExe `
            -Arguments (Get-ChildArguments "[Console]::Error.WriteLine('> @php vendor/laravel/pint/builds/pint --test'); Write-Output 'child stdout line'; exit 0") `
            -OnLine { param($line) $linesA.Add($line) } `
            -ProcessRef ([ref] $procA)
    }
    catch {
        $threwA = $_.Exception.Message
    }

    Assert-That 'stderr from a child is not a terminating error' ($threwA -eq '') $threwA
    Assert-That 'a child that writes to stderr and exits 0 reports 0' ($codeA -eq 0) ("exit code $codeA")
    Assert-That 'the stderr line arrives as ordinary text' (@($linesA | Where-Object { $_ -eq '> @php vendor/laravel/pint/builds/pint --test' }).Count -eq 1) ($linesA -join ' | ')
    Assert-That 'the stdout line arrives too' (@($linesA | Where-Object { $_ -eq 'child stdout line' }).Count -eq 1) ($linesA -join ' | ')
    Assert-That 'both streams and nothing else' ($linesA.Count -eq 2) ("$($linesA.Count) line(s): " + ($linesA -join ' | '))
    Assert-That 'the CLIXML envelope a child PowerShell adds is dropped' (@($linesA | Where-Object { $_ -match 'CLIXML|<Objs' }).Count -eq 0) ($linesA -join ' | ')

    # (b) a line on stderr, then exit 1.
    $linesB = [System.Collections.Generic.List[string]]::new()
    $procB = $null
    $threwB = ''
    $codeB = -1

    try {
        $codeB = Invoke-ChildLines `
            -FilePath $psExe `
            -Arguments (Get-ChildArguments "[Console]::Error.WriteLine('child failed on purpose'); exit 1") `
            -OnLine { param($line) $linesB.Add($line) } `
            -ProcessRef ([ref] $procB)
    }
    catch {
        $threwB = $_.Exception.Message
    }

    Assert-That 'a failing child does not throw either' ($threwB -eq '') $threwB
    Assert-That 'a failing child reports its exit code' ($codeB -eq 1) ("exit code $codeB")
    Assert-That 'the failing child''s stderr line is captured' (@($linesB | Where-Object { $_ -eq 'child failed on purpose' }).Count -eq 1) ($linesB -join ' | ')

    # (c) nothing on stderr, exit 0.
    $linesC = [System.Collections.Generic.List[string]]::new()
    $procC = $null
    $threwC = ''
    $codeC = -1

    try {
        $codeC = Invoke-ChildLines `
            -FilePath $psExe `
            -Arguments (Get-ChildArguments "Write-Output 'child stdout only'; exit 0") `
            -OnLine { param($line) $linesC.Add($line) } `
            -ProcessRef ([ref] $procC)
    }
    catch {
        $threwC = $_.Exception.Message
    }

    Assert-That 'a quiet child does not throw' ($threwC -eq '') $threwC
    Assert-That 'a quiet child reports 0' ($codeC -eq 0) ("exit code $codeC")
    Assert-That 'a quiet child gives exactly its one line' ($linesC.Count -eq 1 -and $linesC[0] -eq 'child stdout only') ($linesC -join ' | ')

    # (d) the heartbeat, on a child that says nothing for a while. Shortened to 0.4 s here
    # so the case costs about a second instead of the real 15 s.
    $linesD = [System.Collections.Generic.List[string]]::new()
    $beats = [System.Collections.Generic.List[int]]::new()
    $procD = $null
    $codeD = -1

    $codeD = Invoke-ChildLines `
        -FilePath $psExe `
        -Arguments (Get-ChildArguments "Start-Sleep -Milliseconds 1400; Write-Output 'slow child done'; exit 0") `
        -OnLine { param($line) $linesD.Add($line) } `
        -OnHeartbeat { param($seconds) $beats.Add($seconds) } `
        -HeartbeatSeconds 0.4 `
        -ProcessRef ([ref] $procD)

    Assert-That 'a quiet child still beats' ($beats.Count -ge 2) ("$($beats.Count) beat(s)")
    Assert-That 'the beat carries elapsed whole seconds' (@($beats | Where-Object { $_ -lt 0 }).Count -eq 0) ($beats -join ',')
    Assert-That 'the beat does not eat the child''s output' ($linesD.Count -eq 1 -and $linesD[0] -eq 'slow child done' -and $codeD -eq 0) ($linesD -join ' | ')

    # (e) a child that writes UTF-8 outside ASCII, on both streams. Pest's check mark,
    # U+2713, built from its code point so this script file stays ASCII. It must survive
    # the read as one character and reach the log file as one character.
    $tick = [string][char] 0x2713
    $linesE = [System.Collections.Generic.List[string]]::new()
    $procE = $null
    $codeE = -1

    # The child sets its own output encoding for the same reason the parent has to decode
    # as UTF-8: a PowerShell writing to a redirected stream otherwise encodes with the OEM
    # code page. php and composer emit UTF-8 without being asked.
    $tickScript = @(
        "`$utf8 = [System.Text.UTF8Encoding]::new(`$false)",
        '[Console]::OutputEncoding = $utf8',
        '[Console]::InputEncoding = $utf8',
        'Write-Output ([char] 0x2713)',
        '[Console]::Error.WriteLine([char] 0x2713)',
        'exit 0'
    ) -join '; '

    $codeE = Invoke-ChildLines `
        -FilePath $psExe `
        -Arguments (Get-ChildArguments $tickScript) `
        -OnLine { param($line) $linesE.Add($line) } `
        -ProcessRef ([ref] $procE)

    Assert-That 'a child writing U+2713 exits 0' ($codeE -eq 0) ("exit code $codeE")
    Assert-That 'U+2713 arrives on stdout as one character' (@($linesE | Where-Object { $_ -eq $tick }).Count -ge 1) (($linesE | ForEach-Object { "[$_]" }) -join ' ')
    Assert-That 'U+2713 arrives on both streams, two lines in all' ($linesE.Count -eq 2 -and @($linesE | Where-Object { $_ -eq $tick }).Count -eq 2) ("$($linesE.Count) line(s)")
    Assert-That 'U+2713 is not mangled into three characters' (@($linesE | Where-Object { $_.Length -eq 1 }).Count -eq 2) (($linesE | ForEach-Object { "len=$($_.Length)" }) -join ' ')

    # The same line through the real log writer, read back as UTF-8.
    $tickLog = [System.IO.Path]::Combine(
        [System.IO.Path]::GetTempPath(),
        ('ots-check-task-selftest-' + [guid]::NewGuid().ToString('N') + '.log')
    )

    $readBack = @()

    try {
        $tickWriter = New-LogWriter -Path $tickLog
        try {
            foreach ($line in $linesE) { $tickWriter.WriteLine($line) }
        }
        finally {
            $tickWriter.Dispose()
        }

        $readBack = @(Get-Content -LiteralPath $tickLog -Encoding UTF8)
    }
    finally {
        if (Test-Path -LiteralPath $tickLog) {
            Remove-Item -LiteralPath $tickLog -Force -ErrorAction SilentlyContinue
        }
    }

    Assert-That 'the log keeps U+2713 as one character' (@($readBack | Where-Object { $_ -eq $tick }).Count -eq 2) (($readBack | ForEach-Object { "[$_] len=$($_.Length)" }) -join ' ')
    Assert-That 'the log holds no CP850 mangling of it' (@($readBack | Where-Object { $_.Length -ne 1 }).Count -eq 0) (($readBack | ForEach-Object { "len=$($_.Length)" }) -join ' ')

    # (f) the process object is published, so a caller that fails can wait rather than
    # abandon or kill the child.
    Assert-That 'the child process object is handed back' ($null -ne $procA -and $procA.HasExited) 'the reference was never set'

    # (g) nothing above changed the error preference. The fix is in how the streams are
    # read, not in turning Stop off.
    Assert-That '$ErrorActionPreference is still Stop' ($ErrorActionPreference -eq 'Stop') $ErrorActionPreference

    Write-Host ''
    Write-Host 'Listing script guards' -ForegroundColor Cyan

    # 6>&1 as well as 2>&1: the refusal is written with Write-Host, which goes to the
    # information stream and not to the success stream.
    $global:LASTEXITCODE = 0
    $refusal = @(& $cleanScript -ListOnly -Drop 6>&1 2>&1 | ForEach-Object { "$_" })
    $refusalCode = $LASTEXITCODE
    Assert-That '-ListOnly with -Drop is refused' ($refusalCode -eq 1) ("exit code $refusalCode")
    Assert-That '-ListOnly with -Drop says why' (@($refusal | Where-Object { $_ -match 'cannot be used together' }).Count -eq 1) ($refusal -join ' | ')

    Write-Host ''
    Write-Host 'Password handover' -ForegroundColor Cyan

    # A canary password, never a real one. Every assertion below looks for this string in
    # places it must never reach.
    $canary = 'CANARY-' + [guid]::NewGuid().ToString('N')
    $canaryCredential = New-Object System.Management.Automation.PSCredential (
        'ots_selftest_user',
        (ConvertTo-SecureString $canary -AsPlainText -Force)
    )

    $sha = [System.Security.Cryptography.SHA256]::Create()
    $expectedHash = [System.BitConverter]::ToString(
        $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($canary))
    ).Replace('-', '')

    $seamDir = Join-Path ([System.IO.Path]::GetTempPath()) ('ots-check-task-selftest-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $seamDir -Force | Out-Null

    try {
        $verdictPath = Join-Path $seamDir 'verdict.txt'
        $commandLinePath = Join-Path $seamDir 'commandline.txt'
        $okStubPath = Join-Path $seamDir 'mysql-stub-ok.ps1'
        $failStubPath = Join-Path $seamDir 'mysql-stub-fail.ps1'

        # The stand-in for the mysql client. No param block: it reads $args, so it swallows
        # mysql's own switches, -P and -p included, which PowerShell cannot bind as two
        # separate parameters. It compares the hash of what it was handed rather than
        # reporting the value, so the canary never enters a transcript.
        $okStub = @(
            ("`$verdict = '" + $verdictPath + "'"),
            ("`$expected = '" + $expectedHash + "'"),
            ("`$commandLineFile = '" + $commandLinePath + "'"),
            '$line = (Get-CimInstance Win32_Process -Filter "ProcessId=$PID").CommandLine',
            'Add-Content -LiteralPath $commandLineFile -Value $line',
            'Add-Content -LiteralPath $commandLineFile -Value ($args -join " ")',
            '$value = $env:MYSQL_PWD',
            'if ([string]::IsNullOrEmpty($value)) { Set-Content -LiteralPath $verdict -Value "ABSENT" }',
            'else {',
            '    $sha = [System.Security.Cryptography.SHA256]::Create()',
            '    $hash = [System.BitConverter]::ToString($sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($value))).Replace("-", "")',
            '    if ($hash -eq $expected) { Set-Content -LiteralPath $verdict -Value "MATCH" }',
            '    else { Set-Content -LiteralPath $verdict -Value "DIFFERENT" }',
            '}',
            'Write-Output ("ots_t_1_testing" + [char] 9 + "0")',
            'exit 0'
        )

        [System.IO.File]::WriteAllLines($okStubPath, [string[]] $okStub, [System.Text.UTF8Encoding]::new($false))

        $failStub = @(
            ("`$commandLineFile = '" + $commandLinePath + "'"),
            'Add-Content -LiteralPath $commandLineFile -Value ($args -join " ")',
            '[Console]::Error.WriteLine("ERROR 1045 (28000): Access denied for user")',
            'exit 1'
        )

        [System.IO.File]::WriteAllLines($failStubPath, [string[]] $failStub, [System.Text.UTF8Encoding]::new($false))

        $stubPrefix = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $okStubPath)
        $failPrefix = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $failStubPath)

        # --- the credential path, through the stand-in ---
        $global:LASTEXITCODE = 0
        $listed = @(& $cleanScript -ListOnly -Credential $canaryCredential -MySqlHost '127.0.0.1' -Port 3306 `
                -MySqlClient $psExe -MySqlClientPrefixArguments $stubPrefix 6>&1 2>&1 | ForEach-Object { "$_" })
        $listedCode = $LASTEXITCODE

        $verdict = if (Test-Path -LiteralPath $verdictPath) { (Get-Content -LiteralPath $verdictPath -Raw).Trim() } else { 'NO VERDICT FILE' }
        $childCommandLines = if (Test-Path -LiteralPath $commandLinePath) { @(Get-Content -LiteralPath $commandLinePath) } else { @() }

        Assert-That 'the listing run through the stand-in succeeds' ($listedCode -eq 0) ("exit code $listedCode")
        Assert-That 'the mysql child sees MYSQL_PWD holding the canary' ($verdict -eq 'MATCH') $verdict
        Assert-That 'this session''s $env:MYSQL_PWD stays unset' ([string]::IsNullOrEmpty($env:MYSQL_PWD)) 'it was set in this session'
        Assert-That 'the canary is not in the screen text' (@($listed | Where-Object { $_ -match [regex]::Escape($canary) }).Count -eq 0) 'the canary was printed'
        Assert-That 'the canary is not on the child''s command line' (@($childCommandLines | Where-Object { $_ -match [regex]::Escape($canary) }).Count -eq 0) 'the canary was passed as an argument'
        # -cmatch, not -match: PowerShell matches case-insensitively by default, and the
        # port argument -P 3306 is on the same line as the password switch would be.
        Assert-That 'the child was handed no -p either' (@($childCommandLines | Where-Object { $_ -cmatch '\s-p(\s|$)' }).Count -eq 0) ($childCommandLines -join ' | ')
        Assert-That 'the row the stand-in printed came back' (@($listed | Where-Object { $_ -eq 'ots_t_1_testing' }).Count -eq 1) ($listed -join ' | ')

        # The same text through the real log writer, read back.
        $canaryLog = Join-Path $seamDir 'canary.log'
        $canaryWriter = New-LogWriter -Path $canaryLog
        try { foreach ($line in $listed) { $canaryWriter.WriteLine($line) } } finally { $canaryWriter.Dispose() }
        $canaryLogLines = @(Get-Content -LiteralPath $canaryLog -Encoding UTF8)

        Assert-That 'the canary is not in the log file read back' (@($canaryLogLines | Where-Object { $_ -match [regex]::Escape($canary) }).Count -eq 0) 'the canary reached the log'

        # --- -MySqlUser with no credential keeps the client's own -p prompt ---
        Remove-Item -LiteralPath $commandLinePath -Force -ErrorAction SilentlyContinue
        $global:LASTEXITCODE = 0
        $byUser = @(& $cleanScript -ListOnly -MySqlUser 'ots_selftest_user' -MySqlHost '127.0.0.1' -Port 3306 `
                -MySqlClient $psExe -MySqlClientPrefixArguments $stubPrefix 6>&1 2>&1 | ForEach-Object { "$_" })
        $byUserCode = $LASTEXITCODE
        $byUserCommandLines = if (Test-Path -LiteralPath $commandLinePath) { @(Get-Content -LiteralPath $commandLinePath) } else { @() }

        Assert-That '-MySqlUser alone runs without prompting for a user' ($byUserCode -eq 0 -and @($byUser | Where-Object { $_ -eq 'ots_t_1_testing' }).Count -eq 1) ("exit code $byUserCode")
        Assert-That '-MySqlUser alone still hands the client -p' (@($byUserCommandLines | Where-Object { $_ -cmatch '\s-p(\s|$)' }).Count -ge 1) ($byUserCommandLines -join ' | ')

        # --- a failing client: exit non-zero, no canary in the message ---
        $global:LASTEXITCODE = 0
        $failed = @(& $cleanScript -ListOnly -Credential $canaryCredential -MySqlHost '127.0.0.1' -Port 3306 `
                -MySqlClient $psExe -MySqlClientPrefixArguments $failPrefix 6>&1 2>&1 | ForEach-Object { "$_" })
        $failedCode = $LASTEXITCODE

        Assert-That 'a refused statement exits non-zero' ($failedCode -ne 0) ("exit code $failedCode")
        Assert-That 'a refused statement says so' (@($failed | Where-Object { $_ -match 'MySQL refused the statement' }).Count -eq 1) ($failed -join ' | ')
        Assert-That 'a refused statement reports the server''s reason' (@($failed | Where-Object { $_ -match 'Access denied for user' }).Count -eq 1) ($failed -join ' | ')
        Assert-That 'a refused statement leaks no canary' (@($failed | Where-Object { $_ -match [regex]::Escape($canary) }).Count -eq 0) 'the canary was printed'

        # --- guard (a): a credential is refused for anything but loopback ---
        Remove-Item -LiteralPath $commandLinePath -Force -ErrorAction SilentlyContinue
        $global:LASTEXITCODE = 0
        $remote = @(& $cleanScript -ListOnly -Credential $canaryCredential -MySqlHost 'db.example.test' -Port 3306 `
                -MySqlClient $psExe -MySqlClientPrefixArguments $stubPrefix 6>&1 2>&1 | ForEach-Object { "$_" })
        $remoteCode = $LASTEXITCODE

        Assert-That 'a credential for a non-loopback host is refused' ($remoteCode -eq 1) ("exit code $remoteCode")
        Assert-That 'the refusal names the loopback rule' (@($remote | Where-Object { $_ -match 'only accepted for a loopback host' }).Count -eq 1) ($remote -join ' | ')
        Assert-That 'the refusal happens before any client runs' (-not (Test-Path -LiteralPath $commandLinePath)) 'a client was started'
        Assert-That 'the refusal leaks no canary' (@($remote | Where-Object { $_ -match [regex]::Escape($canary) }).Count -eq 0) 'the canary was printed'

        # --- guard (b): a credential is refused with -Drop ---
        $global:LASTEXITCODE = 0
        $dropping = @(& $cleanScript -Credential $canaryCredential -Drop -MySqlHost '127.0.0.1' -Port 3306 `
                -MySqlClient $psExe -MySqlClientPrefixArguments $stubPrefix 6>&1 2>&1 | ForEach-Object { "$_" })
        $droppingCode = $LASTEXITCODE

        Assert-That 'a credential with -Drop is refused' ($droppingCode -eq 1) ("exit code $droppingCode")
        Assert-That 'the refusal points back at the client''s own prompt' (@($dropping | Where-Object { $_ -match 'cannot be used with -Drop' }).Count -eq 1) ($dropping -join ' | ')
        Assert-That 'no client ran for the refused drop' (-not (Test-Path -LiteralPath $commandLinePath)) 'a client was started'

        # --- a user and a credential that disagree ---
        $global:LASTEXITCODE = 0
        $mismatch = @(& $cleanScript -ListOnly -MySqlUser 'someone_else' -Credential $canaryCredential -MySqlHost '127.0.0.1' `
                -MySqlClient $psExe -MySqlClientPrefixArguments $stubPrefix 6>&1 2>&1 | ForEach-Object { "$_" })
        $mismatchCode = $LASTEXITCODE

        Assert-That 'a user that disagrees with the credential is refused' ($mismatchCode -eq 1) ("exit code $mismatchCode")
        Assert-That 'the mismatch refusal names both' (@($mismatch | Where-Object { $_ -match "someone_else" -and $_ -match 'ots_selftest_user' }).Count -eq 1) ($mismatch -join ' | ')

        # --- the order of the run: a failed count never reaches the review ---
        $script:reviewRan = $false
        $script:afterRan = $false
        $sequenceError = ''

        try {
            Invoke-TaskSequence `
                -ListBefore { throw ("the listing script failed before the review (exit 1).") } `
                -RunReview { $script:reviewRan = $true } `
                -ListAfter { $script:afterRan = $true }
        }
        catch {
            $sequenceError = $_.Exception.Message
        }

        Assert-That 'a failed count before the review throws' ($sequenceError -ne '') 'nothing was thrown'
        Assert-That 'the review never starts after a failed count' (-not $script:reviewRan) 'the review ran'
        Assert-That 'the count after the review never runs either' (-not $script:afterRan) 'it ran'
        Assert-That 'the sequence error leaks no canary' ($sequenceError -notmatch [regex]::Escape($canary)) 'the canary was in the message'

        # And the order itself, when nothing fails.
        $script:order = @()
        Invoke-TaskSequence `
            -ListBefore { $script:order += 'N1' } `
            -RunReview { $script:order += 'review' } `
            -ListAfter { $script:order += 'N2' }

        Assert-That 'the order is N1, the review, N2' (($script:order -join ',') -eq 'N1,review,N2') ($script:order -join ',')
    }
    finally {
        if (Test-Path -LiteralPath $seamDir) {
            Remove-Item -LiteralPath $seamDir -Recurse -Force -ErrorAction SilentlyContinue
        }
    }

    Write-Host ''
    if ($script:selfTestFailed -eq 0) {
        Write-Host ("SelfTest: {0} passed, 0 failed." -f $script:selfTestPassed) -ForegroundColor Green
        return 0
    }

    Write-Host ("SelfTest: {0} passed, {1} FAILED." -f $script:selfTestPassed, $script:selfTestFailed) -ForegroundColor Red
    return 1
}

if ($SelfTest) {
    exit (Invoke-SelfTest)
}

# --------------------------------------------------------------------------------------
# The run
# --------------------------------------------------------------------------------------

$logRoot = $env:LOCALAPPDATA
if ([string]::IsNullOrWhiteSpace($logRoot)) { $logRoot = $env:TEMP }

$logDir = Join-Path $logRoot 'OpenTibbStack/check-task'

if (-not (Test-Path -LiteralPath $logDir)) {
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
}

$logPath = Join-Path $logDir ((Get-Date -Format 'yyyy-MM-dd_HHmmss') + '.log')
$writer = New-LogWriter -Path $logPath

# So a kept line that carries a character outside ASCII reaches the console intact. The
# child's bytes are already decoded as UTF-8 by then; this is only about re-encoding them
# on the way out. Some hosts refuse the change, which is why it is guarded, and the
# original is put back in the finally block below.
$consoleEncoding = $null

try {
    $consoleEncoding = [Console]::OutputEncoding
    [Console]::OutputEncoding = [System.Text.UTF8Encoding]::new($false)
}
catch {
    $consoleEncoding = $null
}

$failures = @()
$before = @()
$after = @()
$n1Done = $false
$n2Done = $false
$reviewProc = $null
$listingCredential = $null

function Write-Log {
    param([AllowEmptyString()] [string] $Text)

    $writer.WriteLine($Text)
    $writer.Flush()
}

function Say {
    param([AllowEmptyString()] [string] $Text, [string] $Colour = '')

    if ($Colour -eq '') { Write-Host $Text } else { Write-Host $Text -ForegroundColor $Colour }
    Write-Log $Text
}

function Get-LeftoverDatabases {
    param([Parameter(Mandatory)] [string] $Label)

    Say ''
    Say ("== Test tenant databases {0}" -f $Label) 'Cyan'

    # Only what was given is passed on. With no -MySqlUser there is no credential either,
    # and the listing script prompts exactly as it does when run by hand.
    $listingArguments = @{
        ListOnly   = $true
        MySqlHost  = $MySqlHost
        Port       = $Port
    }

    if (-not [string]::IsNullOrWhiteSpace($MySqlUser)) { $listingArguments['MySqlUser'] = $MySqlUser }
    if ($null -ne $listingCredential) { $listingArguments['Credential'] = $listingCredential }

    $global:LASTEXITCODE = 0
    $names = @(& $cleanScript @listingArguments)
    $code = $LASTEXITCODE

    if ($code -ne 0) {
        throw ("The listing script failed {0} (exit {1})." -f $Label, $code)
    }

    Write-Log ("{0}: {1} database(s)" -f $Label, $names.Count)
    $names | ForEach-Object { Write-Log "  $_" }

    return , $names
}

function Complete-DatabaseCheck {
    $script:after = Get-LeftoverDatabases -Label 'after the review (N2)'
    $script:n2Done = $true

    $comparison = Compare-DatabaseList -Before $script:before -After $script:after

    Say ''
    foreach ($line in $comparison.Lines) {
        Say $line $(if ($comparison.Equal) { 'Green' } else { 'Yellow' })
    }

    if (-not $comparison.Equal) { $script:failures += 'N1 and N2 differ' }
}

try {
    Write-Log ("OTS check-task, {0}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'))
    Write-Log ("WithDatabaseCheck: {0}" -f [bool] $WithDatabaseCheck)
    Write-Log ("PowerShell host:   {0}" -f $psExe)
    Write-Log ("PowerShell version: {0}" -f $PSVersionTable.PSVersion)
    Write-Log ''

    Say ("Log: {0}" -f $logPath) 'DarkGray'

    # The one prompt of the whole run. Only when there is a user to go with it: without
    # -MySqlUser the listing script asks for both, as it always has.
    if ($WithDatabaseCheck -and -not [string]::IsNullOrWhiteSpace($MySqlUser)) {
        Say ''
        Say ("The MySQL password for '{0}' is asked once and used for both counts." -f $MySqlUser) 'DarkGray'

        $secret = Read-Host ("Password for MySQL user '{0}'" -f $MySqlUser) -AsSecureString

        if ($secret.Length -eq 0) {
            throw 'No password given. Nothing was run.'
        }

        $listingCredential = New-Object System.Management.Automation.PSCredential ($MySqlUser, $secret)
    }

    # --- the review ---
    $state = New-FilterState
    $captured = [System.Collections.Generic.List[string]]::new()

    $onLine = {
        param([AllowEmptyString()] [string] $line)

        $captured.Add($line)
        Write-Log $line

        if (Test-ScreenLine -State $state -Line $line) {
            if ($line -match '^\s*==\s') { Write-Host '' }
            Write-Host $line
        }
    }

    # Screen only, and on its own line, so it never replaces or hides anything.
    $onHeartbeat = {
        param([int] $seconds)

        Write-Host ("still running, {0} s" -f $seconds) -ForegroundColor DarkGray
    }

    $reviewArguments = '-NoProfile -ExecutionPolicy Bypass -File "' + $reviewScript + '"'

    # N1, the review, N2, in that order and in one place. A failed N1 throws out of the
    # sequence, so the review never starts.
    Invoke-TaskSequence `
        -ListBefore {
            if ($WithDatabaseCheck) {
                $script:before = Get-LeftoverDatabases -Label 'before the review (N1)'
                $script:n1Done = $true
            }
        } `
        -RunReview {
            $reviewCode = Invoke-ChildLines `
                -FilePath $psExe `
                -Arguments $reviewArguments `
                -OnLine $onLine `
                -OnHeartbeat $onHeartbeat `
                -HeartbeatSeconds 15 `
                -ProcessRef ([ref] $reviewProc)

            $outcome = Get-ReviewOutcome -Lines $captured.ToArray()

            Write-Log ''
            Write-Log ("review-task.ps1 exit code: {0}" -f $reviewCode)

            if ($outcome.PhpMissing) { $script:failures += 'php is not on PATH, so the checks did not run' }
            if ($outcome.ChecksFailed) { $script:failures += 'the check command failed' }
        } `
        -ListAfter {
            if ($WithDatabaseCheck) { Complete-DatabaseCheck }
        }
}
catch {
    $message = $_.Exception.Message

    # Never leave the review running, and never kill it either: wait for it, say so, then
    # count the leftovers anyway. The error itself is reported last, below.
    if ($null -ne $reviewProc -and -not $reviewProc.HasExited) {
        Say ''
        Say 'Waiting for the review to finish. It is not killed.' 'Yellow'
        $reviewProc.WaitForExit()
        Say ("The review finished with exit code {0}." -f $reviewProc.ExitCode) 'Yellow'
    }

    # Count the leftovers anyway, but only if the count before the review worked. If that
    # is what failed, the same failure would follow here, and the review never ran, so
    # there is nothing to count against.
    if ($WithDatabaseCheck -and $n1Done -and -not $n2Done) {
        try {
            Complete-DatabaseCheck
        }
        catch {
            $failures += ("the database count after the review failed too: {0}" -f $_.Exception.Message)
        }
    }

    $failures += ("check-task.ps1 itself failed: {0}" -f $message)
}
finally {
    Say ''

    if ($failures.Count -gt 0) {
        # Read the tail before the failure lines below are written, so the tail shows the
        # run's own output and not this summary.
        $writer.Flush()
        $tail = @(Get-Content -LiteralPath $logPath -Tail 30 -ErrorAction SilentlyContinue)

        foreach ($failure in $failures) {
            Say ("[FAIL] {0}" -f $failure) 'Red'
        }

        Say ''
        Say 'Last 30 log lines:' 'DarkGray'

        foreach ($line in $tail) {
            Write-Host "  $line" -ForegroundColor DarkGray
        }
    }

    Say ''
    Say ("Log: {0}" -f $logPath) 'DarkGray'

    $writer.Dispose()

    if ($null -ne $consoleEncoding) {
        try { [Console]::OutputEncoding = $consoleEncoding } catch { }
    }
}

if ($failures.Count -gt 0) { exit 1 }

exit 0
