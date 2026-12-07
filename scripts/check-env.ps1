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

# --- .env keys the app refuses to boot without -----------------------------
# Only the keys named here are read, and only whether they are set and what
# they are set to is reported. Nothing else from .env is printed.
$envFile = Join-Path $PSScriptRoot '..\skeleton\.env'
if (-not (Test-Path $envFile)) {
    Warn "skeleton\.env not found; run 'composer setup' in skeleton, then set the keys in skeleton/README.md"
} else {
    function Get-EnvValue($file, $key) {
        $line = Select-String -Path $file -Pattern "^\s*$key\s*=" -ErrorAction SilentlyContinue | Select-Object -Last 1
        if (-not $line) { return $null }
        $value = ($line.Line -split '=', 2)[1]
        if ($null -eq $value) { return '' }
        return $value.Trim().Trim('"').Trim("'")
    }

    # The domain the tenant subdomains sit under. It decides which hosts may
    # hold a tenant, so the app refuses to boot without it (Phase 1 task T5).
    $centralDomain = Get-EnvValue $envFile 'OTS_CENTRAL_DOMAIN'
    if ([string]::IsNullOrWhiteSpace($centralDomain)) {
        Bad "OTS_CENTRAL_DOMAIN is not set in skeleton\.env; the app refuses to boot without it (add OTS_CENTRAL_DOMAIN=ots.test)"
    } elseif ($centralDomain -eq 'ots.test') {
        Ok "OTS_CENTRAL_DOMAIN=ots.test"
    } else {
        Warn "OTS_CENTRAL_DOMAIN=$centralDomain; the rest of this script checks ots.test, so those checks will not match"
    }

    # APP_URL has to name the same host: it is what a relative URL and a
    # redirect are built against.
    $appUrl = Get-EnvValue $envFile 'APP_URL'
    if ([string]::IsNullOrWhiteSpace($appUrl)) {
        Bad "APP_URL is not set in skeleton\.env (add APP_URL=http://ots.test)"
    } elseif ($appUrl -eq 'http://ots.test') {
        Ok "APP_URL=http://ots.test"
    } else {
        Warn "APP_URL=$appUrl; locally it should be http://ots.test and name the same host as OTS_CENTRAL_DOMAIN"
    }
}

# --- Hostnames -------------------------------------------------------------
# Every tenant lives on its own subdomain and the tenant is resolved from the
# host header (decision 0003), so ots.test and at least one subdomain have to
# reach this machine before any tenant work makes sense.
function Resolves-To-Loopback($hostname) {
    try {
        $addresses = [System.Net.Dns]::GetHostAddresses($hostname) | ForEach-Object { $_.IPAddressToString }
    } catch {
        return $null
    }
    return $addresses
}

foreach ($hostname in @('ots.test', 'demo.ots.test')) {
    $addresses = Resolves-To-Loopback $hostname
    if (-not $addresses) {
        Bad "$hostname does not resolve (hosts file entry or DNS resolver missing; see skeleton/README.md)"
    } elseif ($addresses -contains '127.0.0.1' -or $addresses -contains '::1') {
        Ok "$hostname resolves to $($addresses -join ', ')"
    } else {
        Bad "$hostname resolves to $($addresses -join ', '), not to 127.0.0.1"
    }
}

# --- Web root --------------------------------------------------------------
# Laragon's automatic site points at the repository root, which has no
# index.php. The web root has to be skeleton/public.
$expectedRoot = $null
$publicDir = Join-Path $PSScriptRoot '..\skeleton\public'
if (Test-Path $publicDir) {
    $expectedRoot = ((Resolve-Path $publicDir).Path -replace '\\', '/').TrimEnd('/').ToLowerInvariant()
}

# Where Laragon lives: an explicit environment variable wins, then the folder
# php.exe was found in, then the default install path.
function Get-LaragonRoot {
    if ($env:LARAGON_ROOT -and (Test-Path $env:LARAGON_ROOT)) { return (Resolve-Path $env:LARAGON_ROOT).Path }

    $php = Get-Command php -ErrorAction SilentlyContinue
    if ($php) {
        $dir = Split-Path $php.Source
        for ($i = 0; $i -lt 6 -and $dir; $i++) {
            if ((Test-Path (Join-Path $dir 'etc')) -and (Test-Path (Join-Path $dir 'bin'))) {
                return (Resolve-Path $dir).Path
            }
            $dir = Split-Path $dir
        }
    }

    if (Test-Path 'C:\laragon') { return 'C:\laragon' }
    return $null
}

# Apache lets a vhost write both its root and its hostname as variables —
# Laragon's own site file is "define ROOT ..." plus "ServerName ${SITE}" — so
# the Define directives are collected and expanded before anything is matched.
# Apache directives are case-insensitive, and Laragon writes them lower case.
function Get-ApacheDefines($files) {
    $defines = @{}
    foreach ($file in $files) {
        foreach ($line in (Get-Content -LiteralPath $file -ErrorAction SilentlyContinue)) {
            $match = [regex]::Match($line, '(?i)^\s*Define\s+([A-Za-z_][A-Za-z0-9_]*)\s+"?([^"\r\n]+?)"?\s*$')
            if ($match.Success) { $defines[$match.Groups[1].Value] = $match.Groups[2].Value }
        }
    }
    return $defines
}

function Merge-Defines($base, $overrides) {
    $merged = @{}
    foreach ($key in $base.Keys) { $merged[$key] = $base[$key] }
    foreach ($key in $overrides.Keys) { $merged[$key] = $overrides[$key] }
    return $merged
}

function Expand-Defines($value, $defines) {
    for ($pass = 0; $pass -lt 5; $pass++) {
        $before = $value
        foreach ($name in $defines.Keys) {
            $value = $value.Replace('${' + $name + '}', $defines[$name])
        }
        if ($value -eq $before) { break }
    }
    return $value
}

function Normalise-Root($value, $defines) {
    $value = Expand-Defines $value $defines
    $value = $value.Trim().Trim(';').Trim('"').Trim("'")
    return ($value -replace '\\', '/').TrimEnd('/').ToLowerInvariant()
}

$laragonRoot = Get-LaragonRoot
if (-not $expectedRoot) {
    Warn "skeleton\public not found; skipping the web-root check"
} elseif (-not $laragonRoot) {
    Warn "Laragon not found; check by hand that the web root is $expectedRoot"
} else {
    Ok "Laragon root: $laragonRoot"

    # Whole folders are scanned rather than one expected filename, because
    # Laragon regenerates its automatic site files under names of its own.
    $siteDirs = @(
        (Join-Path $laragonRoot 'etc\apache2\sites-enabled'),
        (Join-Path $laragonRoot 'etc\nginx\sites-enabled')
    ) | Where-Object { Test-Path $_ }

    # Variables defined outside the site files, for example in httpd.conf. A
    # site file's own defines win over these.
    $globalDefineSources = @(
        (Join-Path $laragonRoot 'etc\apache2\httpd.conf')
    ) | Where-Object { Test-Path $_ }
    $globalDefines = Get-ApacheDefines $globalDefineSources

    $found = @()
    foreach ($dir in $siteDirs) {
        foreach ($file in (Get-ChildItem -LiteralPath $dir -File -ErrorAction SilentlyContinue)) {
            $text = (Get-Content -LiteralPath $file.FullName -Raw -ErrorAction SilentlyContinue)
            if (-not $text) { continue }

            $defines = Merge-Defines $globalDefines (Get-ApacheDefines @($file.FullName))

            # Expanded first, so a site that writes its hostname and its root as
            # variables is matched the same as one that spells them out.
            $text = Expand-Defines $text $defines

            # A vhost or server block that answers for ots.test, by ServerName,
            # ServerAlias or server_name.
            $names = [regex]::Matches($text, '(?im)^\s*(?:ServerName|ServerAlias|server_name)\s+([^\r\n;]+)')
            $serves = $false
            $wildcard = $false
            foreach ($name in $names) {
                $value = $name.Groups[1].Value
                if ($value -match '(^|\s)(\*\.)?ots\.test(\s|$)') { $serves = $true }
                if ($value -match '\*\.ots\.test') { $wildcard = $true }
            }
            if (-not $serves) { continue }

            $rootMatch = [regex]::Match($text, '(?im)^\s*(?:DocumentRoot|root)\s+([^\r\n;]+)')
            $root = ''
            if ($rootMatch.Success) { $root = Normalise-Root $rootMatch.Groups[1].Value $defines }

            $found += [pscustomobject]@{ File = $file.FullName; Root = $root; Wildcard = $wildcard }
        }
    }

    if ($found.Count -eq 0) {
        Warn "No Apache or nginx site defines ots.test under $laragonRoot\etc; see skeleton/README.md"
    } else {
        foreach ($site in $found) {
            if ($site.Root -eq $expectedRoot) {
                Ok "Web root for ots.test is skeleton/public ($(Split-Path $site.File -Leaf))"
            } elseif ($site.Root -eq '') {
                Bad "$($site.File) serves ots.test but declares no DocumentRoot or root"
            } else {
                Bad "$($site.File) serves ots.test from $($site.Root); it must be $expectedRoot"
            }

            if ($site.Wildcard) {
                Ok "Wildcard host *.ots.test is configured ($(Split-Path $site.File -Leaf))"
            } else {
                Warn "$($site.File) has no *.ots.test alias; tenant subdomains will not reach the app"
            }
        }
    }
}

# --- The app answers on ots.test ------------------------------------------
try {
    $response = Invoke-WebRequest -Uri 'http://ots.test/' -UseBasicParsing -TimeoutSec 10 -ErrorAction Stop
    $cookies = ($response.Headers['Set-Cookie'] -join ' ')
    if ($response.StatusCode -ne 200) {
        Bad "http://ots.test/ returned HTTP $($response.StatusCode)"
    } elseif ($cookies -match 'laravel_session|XSRF-TOKEN' -or $response.Content -match 'Laravel') {
        Ok "http://ots.test/ is served by this Laravel app"
    } else {
        Bad "http://ots.test/ answered but does not look like the app (document root still the repository root?)"
    }
} catch {
    Bad "http://ots.test/ did not answer: $($_.Exception.Message) (is Laragon running?)"
}

Write-Host ""
if ($script:fail -eq 0) { Write-Host "Environment OK." -ForegroundColor Green; exit 0 }
else { Write-Host "$($script:fail) check(s) failed." -ForegroundColor Red; exit 1 }
