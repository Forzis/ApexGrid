#Requires -Version 5.1
<#
.SYNOPSIS
  Idempotent environment installer for F1 Fan App (Node.js LTS, PHP 8.4 + SQLite/cURL, frontend npm packages).
#>

$ErrorActionPreference = 'Stop'
$RootDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$FrontendDir = Join-Path $RootDir 'frontend'

function Refresh-SessionPath {
  $machinePath = [Environment]::GetEnvironmentVariable('Path', 'Machine')
  $userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
  $env:Path = ($machinePath, $userPath) -join ';'
}

function Find-PhpExe {
  $inPath = Get-Command php.exe -ErrorAction SilentlyContinue
  if ($inPath -and (Test-Path $inPath.Source)) {
    return $inPath.Source
  }

  $searchRoots = @(
    (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Links'),
    (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages'),
    'C:\Program Files',
    'C:\tools',
    'C:\php'
  )

  foreach ($root in $searchRoots) {
    if (-not (Test-Path $root)) { continue }
    $found = Get-ChildItem -Path $root -Filter 'php.exe' -Recurse -Depth 3 -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($found) { return $found.FullName }
  }
  return $null
}

Write-Host '=== F1 Fan App: проверка и установка окружения ===' -ForegroundColor Cyan

# 1. Node.js
$nodeCmd = Get-Command node.exe -ErrorAction SilentlyContinue
if (-not $nodeCmd) {
  Write-Host '[1/3] Устанавливаю Node.js LTS через winget...' -ForegroundColor Yellow
  winget install --id OpenJS.NodeJS.LTS --accept-package-agreements --accept-source-agreements --silent
  Refresh-SessionPath
  $nodeCmd = Get-Command node.exe -ErrorAction SilentlyContinue
  if (-not $nodeCmd) { throw 'Node.js не найден после установки.' }
} else {
  Write-Host "[1/3] Node.js уже установлен: $(& $nodeCmd.Source --version)" -ForegroundColor Green
}

# 2. PHP 8.4
$phpExe = Find-PhpExe
if (-not $phpExe) {
  Write-Host '[2/3] Устанавливаю PHP 8.4 через winget...' -ForegroundColor Yellow
  winget install --id PHP.PHP.8.4 --accept-package-agreements --accept-source-agreements --silent
  Refresh-SessionPath
  $phpExe = Find-PhpExe
  if (-not $phpExe) { throw 'PHP 8.4 не найден после установки через winget.' }
}
Write-Host "[2/3] PHP найден: $phpExe" -ForegroundColor Green

# Configure php.ini
$phpDir = Split-Path -Parent $phpExe
$phpIni = Join-Path $phpDir 'php.ini'
$phpIniDev = Join-Path $phpDir 'php.ini-development'
$phpIniProd = Join-Path $phpDir 'php.ini-production'

if (-not (Test-Path $phpIni)) {
  if (Test-Path $phpIniDev) {
    Copy-Item $phpIniDev $phpIni -Force
  } elseif (Test-Path $phpIniProd) {
    Copy-Item $phpIniProd $phpIni -Force
  } else {
    New-Item -ItemType File -Path $phpIni -Force | Out-Null
  }
}

$iniContent = Get-Content $phpIni -Raw
if ($iniContent -notmatch '(?m)^\s*extension_dir\s*=\s*"ext"') {
  if ($iniContent -match '(?m)^;\s*extension_dir\s*=\s*"ext"') {
    $iniContent = $iniContent -replace '(?m)^;\s*extension_dir\s*=\s*"ext"', 'extension_dir = "ext"'
  } else {
    $iniContent += "`nextension_dir = `"ext`"`n"
  }
}

$requiredExtensions = @('pdo_sqlite', 'sqlite3', 'curl', 'openssl', 'mbstring')
foreach ($ext in $requiredExtensions) {
  if ($iniContent -match "(?m)^;\s*extension\s*=\s*$ext\b") {
    $iniContent = $iniContent -replace "(?m)^;\s*extension\s*=\s*$ext\b", "extension=$ext"
  } elseif ($iniContent -notmatch "(?m)^\s*extension\s*=\s*$ext\b") {
    $iniContent += "`nextension=$ext`n"
  }
}
Set-Content -Path $phpIni -Value $iniContent -Encoding ASCII

# Add PHP directory to User PATH if missing
$userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
if ($userPath -notlike "*$phpDir*") {
  $newUserPath = if ([string]::IsNullOrWhiteSpace($userPath)) { $phpDir } else { "$userPath;$phpDir" }
  [Environment]::SetEnvironmentVariable('Path', $newUserPath, 'User')
  $env:Path = "$env:Path;$phpDir"
}

Write-Host 'Проверка расширений PHP:' -ForegroundColor Gray
$modules = & $phpExe -m
foreach ($ext in $requiredExtensions) {
  if ($modules -contains $ext) {
    Write-Host "  + $ext OK" -ForegroundColor Green
  } else {
    Write-Warning "  ! Расширение $ext не загрузилось"
  }
}

# 3. Frontend npm dependencies
$pkgJson = Join-Path $FrontendDir 'package.json'
if (Test-Path $pkgJson) {
  Write-Host '[3/3] Устанавливаю npm-пакеты фронтенда...' -ForegroundColor Yellow
  Push-Location $FrontendDir
  try {
    & npm.cmd install
    if ($LASTEXITCODE -ne 0) { throw 'npm.cmd install завершился с ошибкой.' }
  } finally {
    Pop-Location
  }
  Write-Host '[3/3] Зависимости фронтенда установлены.' -ForegroundColor Green
} else {
  Write-Host '[3/3] frontend/package.json ещё не создан — шаг npm install пропущен.' -ForegroundColor Gray
}

Write-Host '=== Установка завершена успешно ===' -ForegroundColor Cyan
