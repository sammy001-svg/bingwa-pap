@echo off
title Connect Onfon Media SMS
cd /d "%~dp0platform"
C:\php84\php.exe artisan bingwa:sms-setup
pause
