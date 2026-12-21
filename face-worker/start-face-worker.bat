@echo off
setlocal
cd /d "C:\UniServerZ\www\face-worker"

rem where.exe node resolves to Node v24.18.0 at this explicit path on this station.
set "NODE_EXE=C:\Program Files\nodejs\node.exe"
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
