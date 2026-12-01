# OTS development environment check (Windows).
# Run from the repo root:
#   powershell -ExecutionPolicy Bypass -File scripts\check-env.ps1

$script:fail = 0
function Ok($m)   { Write-Host "[OK]   $m" -ForegroundColor Green }
function Warn($m) { Write-Host "[WARN] $m" -ForegroundColor Yellow }
function Bad($m)  { Write-Host "[FAIL] $m" -ForegroundColor Red; $script:fail++ }

function Get-Ver($text, $pattern) {
    $m = [regex]::Match($text, $pattern)
    if ($m.Success) { try { return [version]$m.Groups[1].Value } catch { return $null } }
    return $null
}

# --- PHP ---
$phpCmd = Get-Command php -ErrorAction SilentlyContinue
if (-not $phpCmd) {
    Bad "php is not on PATH"
} else {
    $phpAll = @(Get-Command php -All -ErrorAction SilentlyContinue | ForEach-Object { $_.Source } | Select-Object -Unique)
    if ($phpAll.Count -gt 1) { Warn "Several php.exe on PATH; the first one wins: $($phpAll -join ' | ')" }

    $phpVerText = (& php -r "echo PHP_VERSION;") 2>$null
    $phpVer = Get-Ver $phpVerText '^(\d+\.\d+\.\d+)'
    if ($phpVer -and $phpVer -ge [version]'8.4.0') { Ok "PHP $phpVerText ($($phpCmd.Source))" }
    else { Bad "PHP $phpVerText ($($phpCmd.Source)); OTS needs PHP 8.4" }

    $mods = (& php -m) | ForEach-Object { $_.Trim().ToLower() }
    $needed = 'openssl','pdo_mysql','mbstring','sodium','intl','bcmath','curl','fileinfo','zip','tokenizer','xml','ctype','dom','gd'
    foreach ($e in $needed) {
        if ($mods -contains $e) { Ok "PHP extension: $e" } else { Bad "PHP extension missing: $e (enable it in php.ini)" }
    }
    $ini = (& php -r "echo php_ini_loaded_file();")
    if ($ini) { Ok "php.ini in use: $ini" } else { Bad "No php.ini loaded; copy php.ini-development to php.ini" }
}

# --- Composer ---
$composerCmd = Get-Command composer -ErrorAction SilentlyContinue
if (-not $composerCmd) {
    Bad "composer is not on PATH"
} else {
    $cv = (& composer -V 2>&1) -join "`n"
    $composerVer = Get-Ver $cv 'Composer version (\d+\.\d+\.\d+)'
    if ($composerVer -and $composerVer -ge [version]'2.8.0') { Ok "Composer $composerVer" }
    elseif ($composerVer) { Warn "Composer $composerVer; run 'composer self-update'" }
    else { Warn "Could not read the Composer version" }

    $composerPhp = Get-Ver $cv 'PHP version (\d+\.\d+\.\d+)'
    if ($composerPhp) {
        if ($composerPhp -ge [version]'8.4.0') { Ok "Composer runs on PHP $composerPhp" }
        else { Bad "Composer runs on PHP $composerPhp; it must use PHP 8.4 (fix PATH order)" }
    } else { Warn "Could not read which PHP Composer uses; run 'composer diagnose'" }
}

# --- MySQL client ---
$mysqlCmd = Get-Command mysql -ErrorAction SilentlyContinue
if (-not $mysqlCmd) {
    Warn "mysql client is not on PATH (fine if MySQL runs as a service; check the server version separately)"
} else {
    $mv = (& mysql --version 2>&1) -join ' '
    $mysqlVer = Get-Ver $mv '(\d+\.\d+\.\d+)'
    if ($mv -match 'MariaDB') { Bad "This is MariaDB, not MySQL: $mv" }
    elseif ($mysqlVer -and $mysqlVer.Major -eq 8 -and $mysqlVer.Minor -eq 4) { Ok "MySQL client $mysqlVer" }
    else { Bad "MySQL client $mv; OTS targets MySQL 8.4 LTS" }
}

# --- Git ---
$gitCmd = Get-Command git -ErrorAction SilentlyContinue
if (-not $gitCmd) { Bad "git is not on PATH; install Git for Windows" }
else {
    Ok ((& git --version) -join ' ')
    $bash = Join-Path (Split-Path (Split-Path $gitCmd.Source)) 'bin\bash.exe'
    if (Test-Path $bash) { Ok "Git Bash found: $bash" } else { Warn "Git Bash not found next to git; Claude Code will fall back to PowerShell" }
    $crlf = (& git config --global core.autocrlf) 2>$null
    if ($crlf -eq 'true') { Warn "git core.autocrlf=true; the repo's .gitattributes controls line endings, so 'input' or 'false' is safer" }
}

# --- Node (needed later for Vite and Tailwind) ---
$nodeCmd = Get-Command node -ErrorAction SilentlyContinue
if (-not $nodeCmd) { Warn "node is not on PATH (needed from Phase 5)" }
else {
    $nodeVer = Get-Ver ((& node -v) -join '') 'v(\d+\.\d+\.\d+)'
    if ($nodeVer -and $nodeVer.Major -ge 22) { Ok "Node $nodeVer" } else { Warn "Node $nodeVer; install the current LTS" }
}

# --- Claude Code ---
$claudeCmd = Get-Command claude -ErrorAction SilentlyContinue
if (-not $claudeCmd) { Warn "claude is not on PATH (the PhpStorm plugin needs it)" }
else { Ok ("Claude Code " + ((& claude --version) -join ' ')) }

# --- Laravel app ---
$artisan = Join-Path $PSScriptRoot '..\skeleton\artisan'
if (Test-Path $artisan) {
    Push-Location (Join-Path $PSScriptRoot '..\skeleton')
    $lv = (& php artisan --version 2>&1) -join ' '
    Pop-Location
    $laravelVer = Get-Ver $lv '(\d+\.\d+\.\d+)'
    if ($laravelVer -and $laravelVer.Major -eq 13) { Ok "Laravel $laravelVer" } else { Bad "Laravel check failed: $lv" }
} else {
    Warn "skeleton\artisan not found yet (create the Laravel app first)"
}

Write-Host ""
if ($script:fail -eq 0) { Write-Host "Environment OK." -ForegroundColor Green; exit 0 }
else { Write-Host "$($script:fail) check(s) failed." -ForegroundColor Red; exit 1 }
