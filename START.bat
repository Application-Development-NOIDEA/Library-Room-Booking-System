@echo off
setlocal EnableExtensions

set "PHP_EXE=php"

if exist "%USERPROFILE%\.config\herd\bin\php85\php.exe" (
    set "PHP_EXE=%USERPROFILE%\.config\herd\bin\php85\php.exe"
    set "PATH=%USERPROFILE%\.config\herd\bin\php85;%PATH%"
)

title Library Room Booking System - Launcher
cd /d "%~dp0"

REM Prioritize Laravel Herd PHP
if exist "%USERPROFILE%\.config\herd\bin\php85\php.exe" (
  set "PATH=%USERPROFILE%\.config\herd\bin\php85;%PATH%"
)

echo ==========================================
echo   Library Room Booking System - Launcher
echo ==========================================
echo.

if not exist "frontend\package.json" (
  echo [ERROR] frontend\package.json not found.
  goto :error
)
if not exist "backend\artisan" (
  echo [ERROR] backend\artisan not found.
  goto :error
)

where node >nul 2>&1
if errorlevel 1 (
  echo [ERROR] Node.js not found. Install Node.js and restart this launcher.
  goto :error
)
where npm >nul 2>&1
if errorlevel 1 (
  echo [ERROR] npm not found. Install Node.js and restart this launcher.
  goto :error
)
where php >nul 2>&1
if errorlevel 1 (
  echo [ERROR] PHP not found. Install PHP 8.3+ and add it to PATH.
  goto :error
)

php -r "exit(version_compare(PHP_VERSION, '8.4.1', '>=') ? 0 : 1);"
if errorlevel 1 (
  echo [ERROR] PHP version 8.4.1 or higher is required.
  php -v
  goto :error
)

echo [INFO] Using PHP:
php -v

where composer >nul 2>&1
if errorlevel 1 (
  echo [ERROR] Composer not found. Install Composer and add it to PATH.
  goto :error
)

if not exist "frontend\node_modules\" (
  echo [SETUP] Installing frontend dependencies...
  pushd "frontend"
  call npm ci
  if errorlevel 1 (
    popd
    echo [ERROR] Frontend dependency installation failed.
    goto :error
  )
  popd
)
if not exist "backend\vendor\" (
  echo [SETUP] Installing backend dependencies...
  pushd "backend"
  call composer install
  if errorlevel 1 (
    popd
    echo [ERROR] Backend dependency installation failed.
    goto :error
  )
  popd
)
if not exist "backend\.env" (
  if not exist "backend\.env.example" (
    echo [ERROR] backend\.env.example not found.
    goto :error
  )
  copy /y "backend\.env.example" "backend\.env" >nul
  echo [SETUP] Created backend\.env from .env.example.
  echo [ACTION] Configure your database and other local settings in backend\.env.
  pushd "backend"
  php artisan key:generate
  if errorlevel 1 (
    popd
    echo [ERROR] Failed to generate Laravel application key.
    goto :error
  )
  popd
)

echo.
echo [INFO] Starting Laravel API at http://127.0.0.1:8000
start "Room Booking - Laravel API" cmd /k "cd /d ""%~dp0backend"" && php artisan serve --host=127.0.0.1 --port=8000"

echo [INFO] Starting React frontend at http://127.0.0.1:5173
start "Room Booking - React Frontend" cmd /k "cd /d ""%~dp0frontend"" && npm run dev -- --host 127.0.0.1 --port 5173 --strictPort"

echo.
echo [INFO] Two terminal windows will stay open while the app runs.
echo [INFO] Database services must be running and configured separately.
echo [INFO] Opening the student page shortly...
timeout /t 6 /nobreak >nul
start "" "http://127.0.0.1:5173/"
echo [INFO] Staff page: http://127.0.0.1:5173/staff.html
echo.
echo Close the API and Frontend windows to stop the app.
exit /b 0

:error
echo.
echo Launch failed. Resolve the error above and double-click START.bat again.
pause
exit /b 1
