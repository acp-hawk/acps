Set shell = CreateObject("WScript.Shell")
Set files = CreateObject("Scripting.FileSystemObject")
workerDir = files.GetParentFolderName(WScript.ScriptFullName)
shell.Run """" & files.BuildPath(workerDir, "start-face-worker.bat") & """", 0, False
