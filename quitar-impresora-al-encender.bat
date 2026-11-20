@echo off
rem Hace que la ventana "Impresora de Encarbox" deje de abrirse sola al entrar a Windows en esta PC, con esta cuenta.
rem Borra el acceso directo que puso instalar-impresora-al-encender.bat en la carpeta Inicio y vuelve a encender la
rem "edicion rapida" de las ventanas negras. No cierra la ventana si ya esta abierta, y se puede seguir abriendo con
rem doble clic en impresora-encarbox.bat.
chcp 65001 >nul
title Impresora de Encarbox: no abrir al encender
cd /d "%~dp0"

powershell -NoProfile -Command "$atajo = Join-Path ([Environment]::GetFolderPath('Startup')) 'Impresora de Encarbox.lnk'; if (Test-Path -LiteralPath $atajo) { Remove-Item -LiteralPath $atajo -Force }"
reg add "HKCU\Console" /v QuickEdit /t REG_DWORD /d 1 /f >nul
reg delete "HKCU\Console\%%SystemRoot%%_system32_cmd.exe" /v QuickEdit /f >nul 2>&1

echo.
echo Listo: la ventana "Impresora de Encarbox" ya no se abre sola al entrar a Windows con la cuenta "%USERNAME%".
echo.
pause
