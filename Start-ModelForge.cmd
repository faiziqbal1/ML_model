
@echo off
title ModelForge Launcher

echo =====================================
echo       Starting ModelForge
echo =====================================

:: Start React frontend on port 5174
start "ModelForge React" cmd /k "cd /d C:\wamp64\www\ML_model\apps\web && npm run dev -- --port 5174 --strictPort"

:: Start Laravel backend on port 8000
start "ModelForge Laravel" cmd /k "cd /d C:\wamp64\www\ML_model\apps\api && php artisan serve --port=8000"

:: Start Python ML service on port 8001
start "ModelForge Python ML" cmd /k "cd /d C:\wamp64\www\ML_model\services\ml && .venv\Scripts\python.exe -m uvicorn app.main:app --reload --host 127.0.0.1 --port 8001"

:: Wait for services to initialize
timeout /t 7 /nobreak >nul

:: Open ModelForge frontend
start "" http://localhost:5174/

echo.
echo ModelForge startup commands sent.
