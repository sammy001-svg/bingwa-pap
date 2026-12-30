@echo off
title Fix temporary folder
echo This changes one setting for your Windows account only:
echo the TEMP and TMP folder becomes %USERPROFILE%\AppData\Local\Temp
echo.
echo Current TEMP: %TEMP%
echo Current TMP:  %TMP%
echo.
echo Press any key to apply, or close this window to cancel.
pause >nul
if not exist "%USERPROFILE%\AppData\Local\Temp" mkdir "%USERPROFILE%\AppData\Local\Temp"
setx TEMP "%USERPROFILE%\AppData\Local\Temp"
setx TMP "%USERPROFILE%\AppData\Local\Temp"
echo.
echo If you see SUCCESS twice above, restart the computer,
echo open VS Code again and send: continue
pause
