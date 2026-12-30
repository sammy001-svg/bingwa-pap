@echo off
title Connect M-Pesa prompts
cd /d "%~dp0platform"
C:\php84\php.exe artisan bingwa:mpesa-setup
pause
