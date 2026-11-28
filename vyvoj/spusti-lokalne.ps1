# Lokálny test administrácie jedným príkazom (z priečinka repa): powershell -ExecutionPolicy Bypass -File vyvoj\spusti-lokalne.ps1
# Spustí MySQL 8.4 (127.0.0.1:3307), ak nebeží, spustí migrácie, pri prázdnej DB importuje data/*.json
# a nakoniec lokálny server http://127.0.0.1:8080/admin/ (Ctrl+C ho zastaví; MySQL beží ďalej vo svojom okne).
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
Set-Location $repo
$t = Join-Path $env:USERPROFILE 'Documents\Claude Projects\Simulácie a kalkulácie\tools'
$php = Join-Path $t 'php\php.exe'
$mysql = Join-Path $t 'mysql\bin\mysql.exe'

if (-not (Test-Path 'config\config.php')) {
    Write-Host 'Chýba config\config.php: skopíruj config\config.example.php a vyplň ho podľa app\README.md (Lokálne prostredie).'
    exit 1
}

function Test-Port3307 {
    $c = New-Object Net.Sockets.TcpClient
    try { $c.Connect('127.0.0.1', 3307); return $true } catch { return $false } finally { $c.Close() }
}

if (-not (Test-Port3307)) {
    Write-Host 'Spúšťam MySQL v novom okne...'
    $ini = Join-Path $t 'mysql\my.ini'
    Start-Process -FilePath (Join-Path $t 'mysql\bin\mysqld.exe') -ArgumentList "`"--defaults-file=$ini`"", '--console'
    for ($i = 0; $i -lt 30 -and -not (Test-Port3307); $i++) { Start-Sleep -Seconds 1 }
    if (-not (Test-Port3307)) { Write-Host 'MySQL sa nespustila (pozri jej okno).'; exit 1 }
}

& $php app\migruj.php
if ($LASTEXITCODE -ne 0) { exit 1 }

$db = (Select-String -Path 'config\config.php' -Pattern "'nazov'\s*=>\s*'([^']+)'").Matches[0].Groups[1].Value
if ($db -notmatch '_test$') { Write-Host "DB $db nekončí na _test, lokálny test ju nepoužije."; exit 1 }
$pocet = & $mysql -h 127.0.0.1 -P 3307 -u root -N -e "SELECT COUNT(*) FROM $db.adm_obsah"
if ([int]$pocet -eq 0) {
    Write-Host 'DB je prázdna, importujem data/*.json...'
    & $php app\importuj.php
}

Write-Host ''
Write-Host 'Administrácia: http://127.0.0.1:8080/admin/   Zverejnený web: http://127.0.0.1:8080/web/'
Write-Host 'Účet: & "<tools>\php\php.exe" app\vytvor-admina.php e-mail@cergovrun.test "Meno" --vygeneruj'
& $php -S 127.0.0.1:8080 vyvoj\lokalny-server.php
