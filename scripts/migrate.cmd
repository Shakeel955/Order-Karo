@echo off
rem Order Karo: migrate (finds XAMPP PHP, falls back to php on PATH)
setlocal
set "ROOT=%~dp0.."
set "PHP="
if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP if exist "D:\xampp\php\php.exe" set "PHP=D:\xampp\php\php.exe"
if not defined PHP set "PHP=php"
pushd "%ROOT%"
"%PHP%" "scripts\migrate.php" %*
set "CODE=%ERRORLEVEL%"
popd
exit /b %CODE%
