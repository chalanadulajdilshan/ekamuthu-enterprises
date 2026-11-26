@echo off
REM Removes the live sync task (run as Administrator).
schtasks /Query /TN "Ekamuthu DB Live Sync" >nul 2>&1
if errorlevel 1 (
    echo Task "Ekamuthu DB Live Sync" is not installed on this PC. Nothing to remove.
    pause
    exit /b 0
)
schtasks /Delete /F /TN "Ekamuthu DB Live Sync"
if errorlevel 1 echo Failed to remove the task. Right-click this file and choose "Run as administrator".
pause
