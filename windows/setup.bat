@echo off
chcp 65001 >nul
setlocal
cd /d "%~dp0.."
echo ============================================
echo   تجهيز برنامج الصيدلية (مرة واحدة بس)
echo   Setting up the pharmacy app (once)
echo ============================================
echo.

php -v >nul 2>&1
if errorlevel 1 (
  echo [!] PHP مش متسطب على الجهاز.
  echo     نزّل PHP 8.3 أو أحدث من: https://windows.php.net/download/
  echo     فك الضغط في C:\php وضيف C:\php لمتغير PATH، وبعدين شغّل الملف ده تاني.
  echo.
  echo [!] PHP is not installed. Download PHP 8.3+ from https://windows.php.net/download/,
  echo     unzip it to C:\php, add C:\php to PATH, then run this file again.
  pause
  exit /b 1
)
echo [1/6] PHP موجود.
if not exist composer.phar (
  echo [2/6] بننزّل Composer...
  php -r "copy('https://getcomposer.org/composer.phar','composer.phar');"
) else (
  echo [2/6] Composer موجود.
)
echo [3/6] بننزّل مكتبات البرنامج (ممكن تاخد دقيقتين)...
php composer.phar install --no-interaction
if errorlevel 1 goto :failed
if not exist .env copy .env.example .env >nul
echo [4/6] مفتاح التشفير...
php artisan key:generate --force
if not exist database\pharmacy.sqlite type nul > database\pharmacy.sqlite
echo [5/6] بنجهّز قاعدة البيانات...
php artisan migrate --force
if errorlevel 1 goto :failed
echo [6/6] بنحمّل كتالوج الأدوية وبنعمل مستخدم المدير...
php artisan pharmacy:init
if errorlevel 1 goto :failed
echo.
echo تم. افتح pharmacy.bat عشان تشغّل البرنامج.
echo Done. Open pharmacy.bat to start the app.
pause
exit /b 0

:failed
echo.
echo [!] حصل خطأ في الخطوة اللي فوق. ابعت الرسالة دي للمساعدة.
echo [!] A step failed above. Send this message for help.
pause
exit /b 1
