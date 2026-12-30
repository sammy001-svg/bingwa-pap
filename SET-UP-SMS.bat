@echo off
title Connect Shanfix SMS
cd /d "%~dp0platform"
C:\php84\php.exe artisan bingwa:sms-setup
pause
