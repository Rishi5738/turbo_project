@echo off
:: ─────────────────────────────────────────────
::  Start the biometric service (Windows)
::  Double-click this file or add to Task Scheduler.
:: ─────────────────────────────────────────────
cd /d "%~dp0"
if not exist .env (
    echo ERROR: .env file not found. Copy .env.example to .env and fill in your values.
    pause
    exit /b 1
)

echo Starting Biometric Service...
python main.py
pause
