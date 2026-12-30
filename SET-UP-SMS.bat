@echo off
title Connect the SMS account
cd /d "%~dp0platform"
C:\php84\php.exe artisan bingwa:sms-setup
pause
