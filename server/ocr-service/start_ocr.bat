@echo off
setlocal
cd /d "%~dp0"

where node.exe >nul 2>nul
if errorlevel 1 (
    echo Node.js is required to run the local Tesseract.js OCR service.
    exit /b 1
)

if not exist "node_modules\tesseract.js\package.json" (
    echo Local Tesseract.js dependencies are missing.
    echo Run: npm install
    exit /b 1
)

node server.mjs
