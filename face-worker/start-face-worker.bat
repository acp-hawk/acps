@echo off
setlocal
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0run-face-worker-supervisor.ps1"
exit /b %ERRORLEVEL%
