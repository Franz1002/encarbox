@echo off
rem Hace que la ventana "Impresora de Encarbox" deje de abrirse sola al entrar a Windows en esta PC.
rem Borra el acceso directo que puso instalar-impresora-al-encender.bat en la carpeta Inicio. No cierra la ventana si ya
rem esta abierta, y se puede seguir abriendo con doble clic en impresora-encarbox.bat.
chcp 65001 >nul
title Impresora de Encarbox: no abrir al encender
cd /d "%~dp0"

powershell -NoProfile -ExecutionPolicy Bypass -Command "$atajo = Join-Path ([Environment]::GetFolderPath('Startup')) 'Impresora de Encarbox.lnk'; if (Test-Path -LiteralPath $atajo) { Remove-Item -LiteralPath $atajo -Force; Write-Output 'quitado' } else { Write-Output 'no estaba' }"

echo.
echo Listo: la ventana "Impresora de Encarbox" ya no se abre sola al encender esta PC.
echo.
pause
