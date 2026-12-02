# Review everything Claude changed since the last commit, before you commit it.
# Run from the repo root:
#   powershell -ExecutionPolicy Bypass -File scripts\review-task.ps1

$script:flags = 0
function Head($m) { Write-Host "`n== $m" -ForegroundColor Cyan }
function Flag($m) { Write-Host "[CHECK] $m" -ForegroundColor Yellow; $script:flags++ }
function Ok($m)   { Write-Host "[OK]    $m" -ForegroundColor Green }

$root = Split-Path $PSScriptRoot -Parent
Set-Location $root

# --- 1. What changed ---
Head "Changed files (compare with the plan Claude showed you)"
$status = @(git status --porcelain)
if ($status.Count -eq 0) { Ok "Nothing changed since the last commit"; exit 0 }
$status | ForEach-Object { Write-Host "  $_" }

$changed   = @(git diff --name-only HEAD)
$untracked = @(git ls-files --others --exclude-standard)
$all       = @($changed + $untracked | Where-Object { $_ } | Select-Object -Unique)

# --- 2. Files Claude should not touch ---
Head "Protected files"
$protected = '^(AGENTS\.md|CLAUDE\.md|MASTERPLAN\.md|docs/decisions/0.*\.md|\.claude/.*|\.github/.*|.*phpstan.*\.neon.*|.*deptrac.*\.ya?ml|.*pint\.json|.*phpunit\.xml.*|scripts/.*)$'
$hits = @($all | Where-Object { $_ -match $protected })
if ($hits.Count) { $hits | ForEach-Object { Flag "Protected file changed: $_ (was this in the approved plan?)" } }
else { Ok "No protected files changed" }

# --- 3. Dependencies ---
Head "Dependencies"
function Get-Deps($json) {
    $d = @{}
    if (-not $json) { return $d }
    try { $o = ($json -join "`n") | ConvertFrom-Json } catch { return $d }
    foreach ($sec in 'require','require-dev','dependencies','devDependencies') {
        if ($o.$sec) { $o.$sec.PSObject.Properties | ForEach-Object { $d["$($_.Name)"] = "$($_.Value) ($sec)" } }
    }
    return $d
}
$depFiles = @($all | Where-Object { $_ -match '(^|/)(composer|package)\.json$' })
$depChanges = 0
foreach ($f in $depFiles) {
    $before = Get-Deps (git show "HEAD:$f" 2>$null)
    $after  = Get-Deps (Get-Content $f -ErrorAction SilentlyContinue)
    foreach ($k in $after.Keys) {
        if (-not $before.ContainsKey($k)) { Flag "Added in ${f}: $k $($after[$k])"; $depChanges++ }
        elseif ($before[$k] -ne $after[$k]) { Flag "Changed in ${f}: $k $($before[$k]) -> $($after[$k])"; $depChanges++ }
    }
    foreach ($k in $before.Keys) {
        if (-not $after.ContainsKey($k)) { Flag "Removed from ${f}: $k"; $depChanges++ }
    }
}
$lockFiles = @($all | Where-Object { $_ -match '(^|/)composer\.lock$' })
function Get-Locked($json) {
    $d = @{}
    if (-not $json) { return $d }
    try { $o = ($json -join "`n") | ConvertFrom-Json } catch { return $d }
    foreach ($pkg in @($o.packages) + @($o.'packages-dev')) { if ($pkg) { $d["$($pkg.name)"] = "$($pkg.version)" } }
    return $d
}
foreach ($f in $lockFiles) {
    $before = Get-Locked (git show "HEAD:$f" 2>$null)
    $after  = Get-Locked (Get-Content $f -ErrorAction SilentlyContinue)
    foreach ($k in $after.Keys) {
        if (-not $before.ContainsKey($k)) { Flag "Installed (lock) ${f}: $k $($after[$k])"; $depChanges++ }
        elseif ($before[$k] -ne $after[$k]) { Flag "Version changed (lock) ${f}: $k $($before[$k]) -> $($after[$k])"; $depChanges++ }
    }
    foreach ($k in $before.Keys) {
        if (-not $after.ContainsKey($k)) { Flag "Uninstalled (lock) ${f}: $k"; $depChanges++ }
    }
}
if ($depChanges -eq 0) { Ok "No dependency changes" }

# --- 4. Deleted tests ---
Head "Tests"
$deleted = @(git diff --name-only --diff-filter=D HEAD | Where-Object { $_ -match 'tests?/|Test\.php$' })
if ($deleted.Count) { $deleted | ForEach-Object { Flag "Test file deleted: $_" } } else { Ok "No test files deleted" }

# --- 5. Risky lines added ---
Head "Risky lines added"
$patterns = @(
    @{ re = '->skip\(|markTestSkipped|->todo\(';                         why = 'Skipped test (rule 27)' },
    @{ re = '@phpstan-ignore|ignoreErrors|phpstan-baseline|baseline\.neon|skip_violations';                     why = 'Static analysis suppressed (rule 27)' },
    @{ re = 'DB::raw|whereRaw|selectRaw|orderByRaw|havingRaw|DB::statement|unprepared'; why = 'Raw SQL (rule 21)' },
    @{ re = '\{!!';                                                      why = 'Unescaped Blade output (rule 22)' },
    @{ re = '\b(dd|dump|var_dump|print_r|eval|exec|shell_exec|system|passthru)\s*\('; why = 'Debug or shell call (rule 11)' },
    @{ re = '\b(openssl_|sodium_|mcrypt_)';                              why = 'Direct crypto call (rule 14)' },
    @{ re = '\b(rand|mt_rand|uniqid|md5|sha1)\s*\(';                     why = 'Weak randomness or hash' },
    @{ re = '\.env\b';                                                   why = 'Mentions .env' },
    @{ re = 'https?://(?!mozilla\.org|github\.com/opentibbstack|getcomposer\.org/schema)'; why = 'External URL (check it)' }
)

# The review scripts contain these patterns themselves, so skip them.
# Files that contain the banned patterns on purpose: the ban configs and the
# fixtures that prove the bans. Listed here so you still see when they change.
$banFiles = '^(scripts/review-task\.ps1|skeleton/phpstan-[a-z-]+\.neon|skeleton/phpstan-stubs/.*|skeleton/tests/StaticAnalysis/Fixtures/.*)$'
$banChanged = @($all | Where-Object { $_ -match $banFiles -and $_ -ne 'scripts/review-task.ps1' })
if ($banChanged.Count) {
    Flag "Ban config or fixtures changed (not scanned for risky lines; check the rules were not weakened):"
    $banChanged | ForEach-Object { Write-Host "          $_" }
}
$skip = @(':(exclude)scripts/review-task.ps1', ':(exclude)*.lock', ':(exclude)**/*.lock', ':(exclude)**/package-lock.json', ':(exclude)package-lock.json',
          ':(exclude)skeleton/phpstan-*.neon', ':(exclude)skeleton/phpstan-stubs/**',
          ':(exclude)skeleton/tests/StaticAnalysis/Fixtures/**')
$addedLines = @()
$addedLines += @(git diff -U0 HEAD -- . @skip | Where-Object { $_ -match '^\+[^+]' } | ForEach-Object { $_.Substring(1) })
foreach ($f in $untracked) {
    if ((Test-Path $f -PathType Leaf) -and ($f -notmatch '\.(png|jpg|ico|lock)$') -and ($f -notmatch 'package-lock\.json$') -and ($f -notmatch $banFiles)) {
        $addedLines += @(Get-Content $f -ErrorAction SilentlyContinue | ForEach-Object { $_ })
    }
}
$anyRisk = $false
foreach ($p in $patterns) {
    $m = @($addedLines | Where-Object { $_ -match $p.re })
    if ($m.Count) {
        $anyRisk = $true
        Flag "$($p.why): $($m.Count) line(s)"
        $m | Select-Object -First 5 | ForEach-Object { Write-Host "          $($_.Trim())" }
    }
}
if (-not $anyRisk) { Ok "No risky patterns in added lines" }

# --- 6. Run the checks yourself ---
Head "Checks (run here, not taken from Claude's report)"
if (-not (Get-Command php -ErrorAction SilentlyContinue)) {
    Flag "php is not on PATH in this terminal; fix PATH, reopen the terminal, run this script again"
    Write-Host "`n$($script:flags) item(s) to look at before committing." -ForegroundColor Yellow
    exit 1
}
Push-Location (Join-Path $root 'skeleton')
$hasCheck = (Get-Content composer.json -Raw) -match '"check"\s*:'
if ($hasCheck) { & composer check; $code = $LASTEXITCODE }
else {
    & php artisan test; $code = $LASTEXITCODE
    if ($code -eq 0) { & vendor\bin\pint --test; $code = $LASTEXITCODE }
}
Pop-Location
if ($code -eq 0) { Ok "Checks passed" } else { Flag "Checks FAILED (exit code $code)" }

Write-Host ""
if ($script:flags -eq 0) {
    Write-Host "Nothing flagged. Skim the diff in PhpStorm, then commit." -ForegroundColor Green
} else {
    Write-Host "$($script:flags) item(s) to look at before committing." -ForegroundColor Yellow
}