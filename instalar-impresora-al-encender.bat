@echo off
rem Hace que la ventana "Impresora de Encarbox" se abra sola, minimizada, cada vez que se entra a Windows en esta PC.
rem Se usa una sola vez, con doble clic, en la PC de la oficina (la que tiene la termica).
rem Pone un acceso directo a impresora-encarbox.bat en la carpeta Inicio de Windows, la de este usuario: no pide
rem permisos de administrador. Para que deje de abrirse sola: quitar-impresora-al-encender.bat
chcp 65001 >nul
title Impresora de Encarbox: abrir al encender
cd /d "%~dp0"

if not exist "%~dp0impresora-encarbox.bat" (
    echo No encuentro impresora-encarbox.bat al lado de este archivo.
    echo Este archivo tiene que estar en la carpeta del sistema, por ejemplo C:\xampp\htdocs\encarbox
    echo.
    pause
    exit /b 1
)

rem La carpeta va por una variable y no dentro del comando: asi una ruta con espacios o acentos no rompe nada
set "ENCARBOX_CARPETA=%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -Command "$ErrorActionPreference = 'Stop'; $carpeta = $env:ENCARBOX_CARPETA.TrimEnd('\'); $inicio = [Environment]::GetFolderPath('Startup'); $atajo = (New-Object -ComObject WScript.Shell).CreateShortcut((Join-Path $inicio 'Impresora de Encarbox.lnk')); $atajo.TargetPath = (Join-Path $carpeta 'impresora-encarbox.bat'); $atajo.WorkingDirectory = $carpeta; $atajo.WindowStyle = 7; $atajo.Description = 'Imprime en la termica lo que pide el sistema de Encarbox'; $atajo.Save(); Write-Output $inicio"
if errorlevel 1 (
    echo.
    echo No se pudo crear el acceso directo. Puedes hacerlo a mano:
    echo   1. Aprieta Windows + R, escribe shell:startup y dale Enter.
    echo   2. En esa carpeta, crea un acceso directo a impresora-encarbox.bat.
    echo   3. En sus Propiedades, en "Ejecutar", elige "Minimizada".
    echo.
    pause
    exit /b 1
)

echo.
echo Listo. Desde ahora, al entrar a Windows en esta PC, la ventana "Impresora de Encarbox" se abre sola,
echo minimizada (abajo, en la barra de tareas).
echo Si ya esta abierta ahora, dejala como esta. Si no, abrela con doble clic en impresora-encarbox.bat.
echo.
pause
