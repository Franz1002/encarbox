@echo off
rem Impresora de Encarbox: imprime en la termica de esta PC lo que pide el sistema del hosting.
rem Se abre con doble clic. Hay que dejar la ventana abierta mientras se atiende.
chcp 65001 >nul
title Impresora de Encarbox
cd /d "%~dp0"

set PHP=php
if exist "C:\xampp\php\php.exe" set PHP=C:\xampp\php\php.exe

:inicio
"%PHP%" artisan impresion:atender
echo.
echo La impresora se detuvo. Vuelve a empezar en 15 segundos.
echo Para terminar, cierra esta ventana.
timeout /t 15 /nobreak >nul
goto inicio
