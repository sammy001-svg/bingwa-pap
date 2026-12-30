@echo off
title Bingwa Pap
cd /d "%~dp0platform"
if not exist "C:\php84\php.exe" (
  echo PHP 8.4 was not found in C:\php84
  pause
  exit /b 1
)
if not exist "vendor\autoload.php" (
  echo The project packages are still being installed. Try again when they have finished.
  pause
  exit /b 1
)
"C:\php84\php.exe" artisan migrate:status >nul 2>&1
if not "%errorlevel%"=="0" (
  echo The database is not answering. Start MySQL in the XAMPP Control Panel, then run this again.
  pause
  exit /b 1
)
echo Bingwa Pap is opening at http://127.0.0.1:8000
echo Keep this window open. Close it to stop the site.
start "" "http://127.0.0.1:8000"
rem The same every-minute jobs that cPanel runs on the live site. They stop when this window closes.
start "" /b "C:\php84\php.exe" artisan schedule:work >nul 2>&1
"C:\php84\php.exe" artisan serve --host=127.0.0.1 --port=8000
pause
