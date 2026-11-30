@echo off
setlocal EnableExtensions DisableDelayedExpansion
for /f "tokens=2 delims=:" %%C in ('chcp') do set "ORIGINAL_CODEPAGE=%%C"
chcp 65001 >nul

set "ROOT=%~dp0"
set "PHP_EXE="
set "NO_PAUSE=0"

call :parse_args %*
goto locate_php

:parse_args
if "%~1"=="" exit /b 0
set "ARG=%~1"
if /I "%ARG%"=="--no-pause" set "NO_PAUSE=1"
if /I "%ARG:~0,6%"=="--php=" set "PHP_EXE=%ARG:~6%"
if /I "%ARG:~0,8%"=="--xampp=" set "XAMPP_DIR=%ARG:~8%"
shift
goto parse_args

:locate_php
if defined PHP_EXE goto verify_php

if defined XAMPP_DIR (
    if exist "%XAMPP_DIR%\php\php.exe" set "PHP_EXE=%XAMPP_DIR%\php\php.exe"
)

if not defined PHP_EXE (
    if exist "%ROOT%..\..\php\php.exe" set "PHP_EXE=%ROOT%..\..\php\php.exe"
)

if not defined PHP_EXE (
    for %%P in (php.exe) do set "PHP_EXE=%%~$PATH:P"
)

if not defined PHP_EXE (
    if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"
)

if not defined PHP_EXE (
    if exist "D:\xampp\php\php.exe" set "PHP_EXE=D:\xampp\php\php.exe"
)

:verify_php
if not exist "%PHP_EXE%" (
    echo [失败] 未找到 php.exe。
    echo 请使用以下形式指定实际路径：
    echo deploy.bat "--php=C:\xampp\php\php.exe"
    set "DEPLOY_EXIT=1"
    goto finish
)

"%PHP_EXE%" "%ROOT%scripts\deploy.php" %*
set "DEPLOY_EXIT=%ERRORLEVEL%"

:finish
echo.
if "%DEPLOY_EXIT%"=="0" (
    echo 部署程序已正常结束。
) else (
    echo 部署程序失败，退出状态：%DEPLOY_EXIT%
)

if "%NO_PAUSE%"=="0" pause
if defined ORIGINAL_CODEPAGE chcp %ORIGINAL_CODEPAGE% >nul
endlocal & exit /b %DEPLOY_EXIT%
