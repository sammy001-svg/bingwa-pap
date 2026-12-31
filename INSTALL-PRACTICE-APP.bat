@echo off
title Install Pap Seller Practice
set "ADB=%LOCALAPPDATA%\Android\Sdk\platform-tools\adb.exe"
"%ADB%" start-server >nul 2>&1
"%ADB%" get-state >nul 2>&1
if errorlevel 1 (
  echo No phone found. Connect it by USB, turn on USB debugging, and tap Allow on the phone.
  pause
  exit /b 1
)
"%ADB%" install -r "%~dp0builds\PapSeller-practice-0.7.apk"
"%ADB%" reverse tcp:8000 tcp:8000
echo.
echo In the app, use this website address: http://127.0.0.1:8000
echo Keep the USB cable connected and the Bingwa Pap site running.
pause
