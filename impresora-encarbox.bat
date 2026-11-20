@echo off
rem Impresora de Encarbox: imprime en la termica de esta PC lo que pide el sistema del hosting.
rem Se abre con doble clic, o sola al encender la PC (instalar-impresora-al-encender.bat).
rem Hay que dejar la ventana abierta mientras se atiende: puede quedar minimizada.
chcp 65001 >nul
title Impresora de Encarbox
cd /d "%~dp0"

set PHP=php
if exist "C:\xampp\php\php.exe" set PHP=C:\xampp\php\php.exe

rem Sin FFI: el 20 de noviembre, en la PC de la oficina, cargarlo en esta ventana la hizo cerrarse sola una y otra vez
rem y dejo de imprimir. La "edicion rapida" la apaga PowerShell, aparte (si falla, no frena la impresora):
rem scripts\oficina\apagar-pausa-por-clic.ps1, que corre la misma ventana al empezar

:inicio
"%PHP%" artisan impresion:atender
rem 3: ya hay otra ventana atendiendo la impresora (ImpresionAtender::YA_HAY_OTRA). Esta no hace falta
if "%ERRORLEVEL%"=="3" goto otra
echo.
echo La impresora se detuvo. Vuelve a empezar en 15 segundos.
echo Para terminar, cierra esta ventana.
timeout /t 15 /nobreak >nul
goto inicio

:otra
echo.
echo Esta ventana se cierra sola en 10 segundos.
timeout /t 10 >nul
exit
