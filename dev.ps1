<#
.SYNOPSIS
  Starts the backend (Laravel API on :8000), the frontend (React/Vite on :5173), the
  Laravel scheduler (php artisan schedule:work), the queue worker (php artisan queue:work)
  and the Python ML service (ml-service on :8001, if installed) together in ONE terminal.
  Press Ctrl+C once to stop them ALL.

.EXAMPLE
  .\dev.ps1              # uses the REAL database (backend/.env)
.EXAMPLE
  .\dev.ps1 -Testing     # uses the TESTING database (sample users, password "password")

.NOTES
  You don't need to restart for code changes:
    - React files: Vite updates the browser instantly when you save (Hot Module Replacement).
    - PHP files:   Laravel reads your PHP code fresh on every request.
  Restart (Ctrl+C, then run again) only after changing .env, or to switch database.
  EXCEPTION: the queue worker keeps the PHP code it started with, so restart after
  changing a queued job (app/Jobs) too. Same for the ML service's Python code (ml-service/app).
  Full guide: docs/DEV_SERVERS_GUIDE.md
#>
param(
  [switch]$Testing,
  [int]$StopAfterSeconds = 0   # for quick automatic checks only: stop by itself after N seconds
)

$root = $PSScriptRoot
$ports = @{ backend = 8000; frontend = 5173; ml = 8001 }

# "Is something already listening on this port?" We actually try to connect,
# on both 127.0.0.1 (IPv4) and ::1 (IPv6), because Vite listens on ::1.
function Test-PortInUse([int]$port) {
  foreach ($address in '127.0.0.1', '::1') {
    $client = New-Object System.Net.Sockets.TcpClient($(if ($address -eq '::1') { 'InterNetworkV6' } else { 'InterNetwork' }))
    try {
      if ($client.ConnectAsync($address, $port).Wait(300) -and $client.Connected) { return $true }
    } catch {
      # connection refused = nothing listening there
    } finally {
      $client.Dispose()
    }
  }
  return $false
}

# Wait (up to ~5s) for a port to become free after stopping a server
function Wait-PortFree([int]$port) {
  for ($i = 0; $i -lt 20 -and (Test-PortInUse $port); $i++) { Start-Sleep -Milliseconds 250 }
  -not (Test-PortInUse $port)
}

# Stops a process AND everything it started (php artisan serve starts a second php process, npm starts node)
function Stop-ProcessTree([int]$processId) {
  & taskkill.exe /PID $processId /T /F 2>&1 | Out-Null
}

# 1) Make sure nothing else is already using our ports
# The ML service (Phase 5) runs only once its Python environment is installed (see ml-service/README.md)
$mlPython = Join-Path $root 'ml-service\.venv\Scripts\python.exe'
$withMl = Test-Path $mlPython
$servers = @('backend', 'frontend') + $(if ($withMl) { @('ml') } else { @() })

foreach ($name in $servers) {
  if (Test-PortInUse $ports[$name]) {
    Write-Host "Port $($ports[$name]) ($name) is already in use." -ForegroundColor Red
    Write-Host "Another server is still running (maybe an old 'php artisan serve' or 'npm run dev')." -ForegroundColor Red
    Write-Host "Stop it first: press Ctrl+C in its terminal, or close that terminal. Then run .\dev.ps1 again." -ForegroundColor Red
    exit 1
  }
}

$database = if ($Testing) { 'TESTING database (sample data)' } else { 'REAL database (.env)' }
Write-Host ''
Write-Host '  AI-Driven Voucher Monitoring System: dev servers' -ForegroundColor Cyan
Write-Host "  App:      http://localhost:$($ports.frontend)" -ForegroundColor Cyan
Write-Host "  API:      http://localhost:$($ports.backend)" -ForegroundColor Cyan
Write-Host "  Database: $database" -ForegroundColor $(if ($Testing) { 'Yellow' } else { 'Cyan' })
Write-Host '  Scheduler: php artisan schedule:work (runs scheduled tasks every minute)' -ForegroundColor Cyan
Write-Host '  Queue:     php artisan queue:work (runs background jobs, e.g. database backups)' -ForegroundColor Cyan
if ($withMl) {
  Write-Host "  ML:        http://127.0.0.1:$($ports.ml) (AI category suggestions)" -ForegroundColor Cyan
} else {
  Write-Host '  ML:        not installed, so no AI suggestions (see ml-service/README.md)' -ForegroundColor Yellow
}
Write-Host '  Press Ctrl+C to stop them all.' -ForegroundColor Cyan
Write-Host ''

# 2) Start each server as a background job. "2>&1" merges error output so we see everything.
$backend = Start-Job -Name backend -ArgumentList (Join-Path $root 'backend'), $Testing.IsPresent, $ports.backend -ScriptBlock {
  param($dir, $testing, $port)
  Set-Location $dir
  if ($testing) { $env:APP_ENV = 'testing' }
  php artisan serve --port=$port 2>&1 | ForEach-Object { "$_" }
}
$frontend = Start-Job -Name frontend -ArgumentList (Join-Path $root 'frontend') -ScriptBlock {
  param($dir)
  Set-Location $dir
  npm run dev 2>&1 | ForEach-Object { "$_" }   # port 5173 + strictPort are set in vite.config.js
}

# The SCHEDULER: Laravel's alarm clock. Every minute it checks routes/console.php and runs whatever
# is due (today: the health heartbeat; later: the monthly forecast and daily budget checks).
# Same database as the API, so the Super Admin's Services panel sees it as "On schedule".
$scheduler = Start-Job -Name scheduler -ArgumentList (Join-Path $root 'backend'), $Testing.IsPresent -ScriptBlock {
  param($dir, $testing)
  Set-Location $dir
  if ($testing) { $env:APP_ENV = 'testing' }
  php artisan schedule:work 2>&1 | ForEach-Object { "$_" }
}

# The QUEUE WORKER: does slow work in the background so nobody's browser waits
# (today: database backups; later: AI anomaly checks, OpenAI summaries, exports).
# --tries=1: a failed job is recorded, not repeated automatically.
$queue = Start-Job -Name queue -ArgumentList (Join-Path $root 'backend'), $Testing.IsPresent -ScriptBlock {
  param($dir, $testing)
  Set-Location $dir
  if ($testing) { $env:APP_ENV = 'testing' }
  php artisan queue:work --tries=1 2>&1 | ForEach-Object { "$_" }
}

# The ML SERVICE (Phase 5): the Python machine-learning part (FastAPI + scikit-learn). Laravel calls it over HTTP.
# It gets the same secret as Laravel (ML_SERVICE_TOKEN from backend/.env, or .env.testing with -Testing).
$jobs = @($backend, $frontend, $scheduler, $queue)
if ($withMl) {
  $envFile = Join-Path $root $(if ($Testing) { 'backend\.env.testing' } else { 'backend\.env' })
  $tokenLine = Get-Content $envFile -ErrorAction SilentlyContinue | Where-Object { $_ -match '^ML_SERVICE_TOKEN=' } | Select-Object -First 1
  $mlToken = if ($tokenLine) { ($tokenLine -replace '^ML_SERVICE_TOKEN=', '').Trim().Trim('"') } else { '' }
  $jobs += Start-Job -Name ml -ArgumentList (Join-Path $root 'ml-service'), $mlPython, $ports.ml, $mlToken -ScriptBlock {
    param($dir, $python, $port, $token)
    Set-Location $dir
    $env:ML_SERVICE_TOKEN = $token
    & $python -m uvicorn app.main:app --host 127.0.0.1 --port $port 2>&1 | ForEach-Object { "$_" }
  }
}
$colors = @{ backend = 'Magenta'; frontend = 'Green'; scheduler = 'DarkYellow'; queue = 'Blue'; ml = 'Cyan' }
$started = Get-Date

try {
  # 3) Show every process's output, each line labelled [backend], [frontend], [scheduler], [queue] or [ml]
  while ($true) {
    foreach ($job in $jobs) {
      foreach ($line in (Receive-Job $job)) {
        if ("$line".Trim() -eq '') { continue }
        Write-Host ("[{0}] " -f $job.Name.PadRight(9)) -NoNewline -ForegroundColor $colors[$job.Name]
        Write-Host $line
      }
      if ($job.State -ne 'Running') {
        Write-Host "The $($job.Name) server stopped. Its last messages are above." -ForegroundColor Red
        return
      }
    }
    if ($StopAfterSeconds -gt 0 -and ((Get-Date) - $started).TotalSeconds -ge $StopAfterSeconds) { return }
    Start-Sleep -Milliseconds 300
  }
}
finally {
  # 4) Runs on Ctrl+C too: stop them all and everything they started
  Write-Host ''
  Write-Host 'Stopping servers...' -ForegroundColor Cyan
  Get-CimInstance Win32_Process -Filter "ParentProcessId=$PID" |
    Where-Object { $_.Name -eq 'powershell.exe' } |
    ForEach-Object { Stop-ProcessTree $_.ProcessId }
  Stop-Job $jobs -ErrorAction SilentlyContinue
  Remove-Job $jobs -Force -ErrorAction SilentlyContinue

  foreach ($name in $servers) {
    $state = if (Wait-PortFree $ports[$name]) { 'stopped' } else { 'STILL RUNNING (close it manually)' }
    Write-Host "  $name (:$($ports[$name])): $state"
  }
}
