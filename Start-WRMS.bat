@echo off
setlocal
pushd "%~dp0" || exit /b 1

set "WRMS_PHP=php.exe"
where php.exe >nul 2>&1
if errorlevel 1 (
    if exist "C:\php\php.exe" (
        set "WRMS_PHP=C:\php\php.exe"
    ) else (
        echo PHP was not found. Add PHP to PATH and run this file again.
        goto :failed
    )
)

if not exist "vendor\autoload.php" (
    echo Laravel dependencies are missing. Run composer install in this folder first.
    goto :failed
)

if not exist "database\database.sqlite" (
    echo The station database is missing. See README.md for setup instructions.
    goto :failed
)

"%WRMS_PHP%" artisan migrate --force
if errorlevel 1 goto :failed

set "WRMS_PORT="
for /f %%P in ('powershell.exe -NoProfile -Command "$listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0); $listener.Start(); try { $listener.LocalEndpoint.Port } finally { $listener.Stop() }"') do set "WRMS_PORT=%%P"
if not defined WRMS_PORT (
    echo Could not find an available local port.
    goto :failed
)

set "WRMS_URL=http://127.0.0.1:%WRMS_PORT%/"
echo Starting WRMS at %WRMS_URL%
echo Keep this window open while using WRMS. Press Ctrl+C to stop the server.

start "" /b powershell.exe -NoProfile -Command "$deadline = (Get-Date).AddSeconds(30); do { try { $response = Invoke-WebRequest -Uri $env:WRMS_URL -UseBasicParsing -TimeoutSec 2; if ($response.StatusCode -eq 200) { Start-Process $env:WRMS_URL; exit } } catch {} Start-Sleep -Milliseconds 400 } while ((Get-Date) -lt $deadline)"
"%WRMS_PHP%" artisan serve --host=127.0.0.1 --port=%WRMS_PORT% --tries=1
if errorlevel 1 goto :failed
popd
exit /b 0

:failed
pause
popd
exit /b 1
