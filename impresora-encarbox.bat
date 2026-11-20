@echo off
rem Impresora de Encarbox: imprime en la termica de esta PC lo que pide el sistema del hosting.
rem Se abre con doble clic, o sola al encender la PC (instalar-impresora-al-encender.bat).
rem Hay que dejar la ventana abierta mientras se atiende: puede quedar minimizada.
chcp 65001 >nul
title Impresora de Encarbox
cd /d "%~dp0"

set PHP=php
if exist "C:\xampp\php\php.exe" set PHP=C:\xampp\php\php.exe

rem Con FFI (viene con XAMPP, pero sin cargar) la ventana apaga ella misma la "edicion rapida": con ella, un clic
rem adentro la pone en pausa y deja de imprimir. Se carga solo para esta ventana, si esta su archivo y si php.ini no
rem lo carga ya (cargarlo dos veces da un aviso al empezar)
set "CONFFI="
if exist "C:\xampp\php\ext\php_ffi.dll" (
    "%PHP%" -m | findstr /i /x "FFI" >nul || set "CONFFI=-d extension=ffi -d ffi.enable=1"
)

:inicio
"%PHP%" %CONFFI% artisan impresion:atender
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
