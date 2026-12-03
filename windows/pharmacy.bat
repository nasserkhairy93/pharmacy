@echo off
chcp 65001 >nul
cd /d "%~dp0.."
echo بنشغّل الصيدلية... سيب الشاشة دي مفتوحة.
echo Starting the pharmacy app... keep this window open.
start "" http://127.0.0.1:8150
php artisan pharmacy:serve
pause
