@echo off
setlocal
if "%~1"=="" (
  echo Usage: init-location.bat hawksnest ^| moonshine ^| zipnslip
  exit /b 2
)
set "root=%~dp0.."
set "preset=%root%\env-presets\.env.%~1.example"
if not exist "%preset%" (
  echo Unknown location or missing preset: %~1
  exit /b 2
)
if not exist "%root%\.env" copy "%preset%" "%root%\.env" >nul
if not exist "%root%\admin\categories.txt" (
  if exist "%root%\admin\categories.example.txt" copy "%root%\admin\categories.example.txt" "%root%\admin\categories.txt" >nul
)
echo ACPS location initialized. Review %root%\.env before starting.
