@echo off
setlocal
cd /d "C:\UniServerZ\www\face-worker"
set "LOG_FILE=C:\UniServerZ\www\face-worker\face-worker.log"

set "NODE_EXE=%LOCALAPPDATA%\Programs\node-v24.18.0\node-v24.18.0-win-x64\node.exe"
if not exist "%NODE_EXE%" set "NODE_EXE=C:\Program Files\nodejs\node.exe"
if not exist "%NODE_EXE%" (
	echo [%date% %time%] No supported Node.js executable found. >> "%LOG_FILE%"
	exit /b 1
)

"%NODE_EXE%" --version >> "%LOG_FILE%" 2>&1
:loop
"%NODE_EXE%" worker.js >> "%LOG_FILE%" 2>&1
set EXITCODE=%ERRORLEVEL%
echo [%date% %time%] Face worker exited with code %EXITCODE%. Restarting in 5 seconds... >> "%LOG_FILE%"
timeout /t 5 /nobreak >nul
goto loop
