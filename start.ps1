# Apex Grid — One-click local startup script (Live Bridge :8001 + PHP API :8000 + Vite UI :5173)
$root = Split-Path -Parent $MyInvocation.MyCommand.Path

$phpExe = Get-Command php -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source
if (-not $phpExe) {
  $searchRoots = @(
    (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Links'),
    (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages'),
    'C:\Program Files',
    'C:\php'
  )
  foreach ($sr in $searchRoots) {
    if (-not (Test-Path $sr)) { continue }
    $found = Get-ChildItem -Path $sr -Filter 'php.exe' -Recurse -Depth 3 -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($found) { $phpExe = $found.FullName; break }
  }
}

if (-not $phpExe) {
  Write-Error "PHP 8.4 not found. Run setup.ps1 first or install PHP and add it to PATH."
  exit 1
}

Start-Process -FilePath "node" -ArgumentList "`"$root\backend\live-bridge\server.mjs`"" -WorkingDirectory $root -WindowStyle Minimized
Start-Process -FilePath $phpExe -ArgumentList "-S", "127.0.0.1:8000", "-t", "`"$root\backend\public`"" -WorkingDirectory $root -WindowStyle Minimized
Start-Process -FilePath "npm.cmd" -ArgumentList "run", "dev", "--", "--port", "5173", "--host", "127.0.0.1" -WorkingDirectory "$root\frontend" -WindowStyle Minimized

Write-Host "Apex Grid started:"
Write-Host "  UI:          http://127.0.0.1:5173"
Write-Host "  PHP Backend: http://127.0.0.1:8000"
Write-Host "  Live Bridge: http://127.0.0.1:8001/health"
