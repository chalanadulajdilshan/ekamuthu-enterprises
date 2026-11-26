@echo off
REM Run once on the client PC (as Administrator) to sync changed local rows to the live DB every 1 minute.
set PHP=C:\xampp\php\php.exe
set SCRIPT=%~dp0sync-upload.php

schtasks /Create /F /TN "Ekamuthu DB Live Sync" /SC MINUTE /MO 1 /RU SYSTEM /RL HIGHEST /TR "\"%PHP%\" \"%SCRIPT%\""
if errorlevel 1 (
    echo Failed to create the task. Right-click this file and choose "Run as administrator".
    pause
    exit /b 1
)

REM Keep running on laptops on battery, catch up missed runs, never run two at once
powershell -NoProfile -Command "$s = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew; Set-ScheduledTask -TaskName 'Ekamuthu DB Live Sync' -Settings $s | Out-Null"
if errorlevel 1 echo WARNING: could not update battery settings. In Task Scheduler, untick "Start only if on AC power".

echo Task created. Running the first sync now (first run only saves a baseline)...
"%PHP%" "%SCRIPT%"
pause
