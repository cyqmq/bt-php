@echo off
setlocal
if defined PHP_BT_PHP set "PHP_EXE=%PHP_BT_PHP%"
if not defined PHP_EXE (
  where php >nul 2>nul
  if not errorlevel 1 set "PHP_EXE=php"
)
if not defined PHP_EXE (
  if exist "%LOCALAPPDATA%\Temp\opencode\php\php.exe" set "PHP_EXE=%LOCALAPPDATA%\Temp\opencode\php\php.exe"
)
if not defined PHP_EXE (
  echo [bt] PHP CLI not found. Install PHP 8.1+ and add it to PATH, or set PHP_BT_PHP to the full path of php.exe.
  exit /b 1
)
"%PHP_EXE%" "%~dp0bin\bt.php" %*
exit /b %ERRORLEVEL%
