@echo off
setlocal
cd /d "C:\UniServerZ\www\face-worker"

set "NODE_EXE=%LOCALAPPDATA%\Programs\node-v24.18.0\node-v24.18.0-win-x64\node.exe"
if not exist "%NODE_EXE%" set "NODE_EXE=C:\Program Files\nodejs\node.exe"
if not exist "%NODE_EXE%" (
	echo Node.js 24 executable not found at "%NODE_EXE%".
	exit /b 1
)

"%NODE_EXE%" --version
:loop
"%NODE_EXE%" worker.js
set EXITCODE=%ERRORLEVEL%
echo Face worker exited with code %EXITCODE%. Restarting in 5 seconds...
timeout /t 5 /nobreak >nul
goto loop
