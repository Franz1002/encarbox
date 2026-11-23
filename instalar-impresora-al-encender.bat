@echo off
rem Hace que la ventana "Impresora de Encarbox" se abra sola, minimizada, cada vez que se entra a Windows en esta PC.
rem Se usa una sola vez, con doble clic, en la PC de la oficina (la que tiene la termica), con la cuenta de Windows
rem con la que se atiende. Pone un acceso directo a impresora-encarbox.bat en la carpeta Inicio de esa cuenta (no pide
rem permisos de administrador) y apaga la "edicion rapida" de las ventanas negras de esa cuenta: con ella, un clic
rem adentro de la ventana la pone en pausa y la impresora deja de imprimir sin avisar. Ademas, con la PC enchufada,
rem hace que no se suspenda ni hiberne sola: suspendida, la ventana deja de preguntar y nada se imprime.
rem Para que deje de abrirse sola: quitar-impresora-al-encender.bat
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

rem La carpeta va por una variable y no dentro del comando: asi una ruta con espacios o acentos no rompe nada.
rem Si alguien lo desactivo en el Administrador de tareas (Inicio), Windows lo anota aparte: esa marca se borra,
rem asi volver a correr este archivo lo arregla
set "ENCARBOX_CARPETA=%~dp0"
powershell -NoProfile -Command "$ErrorActionPreference = 'Stop'; $carpeta = $env:ENCARBOX_CARPETA.TrimEnd('\'); $inicio = [Environment]::GetFolderPath('Startup'); $atajo = (New-Object -ComObject WScript.Shell).CreateShortcut((Join-Path $inicio 'Impresora de Encarbox.lnk')); $atajo.TargetPath = (Join-Path $carpeta 'impresora-encarbox.bat'); $atajo.WorkingDirectory = $carpeta; $atajo.WindowStyle = 7; $atajo.Description = 'Imprime en la termica lo que pide el sistema de Encarbox'; $atajo.Save(); Remove-ItemProperty -Path 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\StartupFolder' -Name 'Impresora de Encarbox.lnk' -ErrorAction SilentlyContinue"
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

rem Sin la edicion rapida, un clic adentro de una ventana negra no la pone en pausa. Vale para las ventanas negras
rem (cmd) de esta cuenta que se abran desde ahora; para seleccionar texto en ellas: clic derecho en el titulo, Editar, Marcar
reg add "HKCU\Console" /v QuickEdit /t REG_DWORD /d 0 /f >nul
rem Las ventanas de cmd pueden tener su propia clave, que gana a la de arriba (en la PC de la oficina, el 20 de
rem noviembre, un clic la pauso igual): ahi tambien. Ademas, la ventana de la impresora la apaga ella misma al empezar
reg add "HKCU\Console\%%SystemRoot%%_system32_cmd.exe" /v QuickEdit /t REG_DWORD /d 0 /f >nul

rem Que la PC no se suspenda sola mientras esta enchufada. Guarda antes cuanto esperaba (storage\app\suspender-antes.txt),
rem para que quitar-impresora-al-encender.bat la deje como estaba. Si no puede, lo dice y sigue: lo demas ya quedo
echo.
powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%~dp0scripts\oficina\no-suspender.ps1" -Accion apagar -Archivo "%~dp0storage\app\suspender-antes.txt"
if errorlevel 1 (
    echo Puedes hacerlo a mano: Configuracion, Sistema, Energia, y en "Suspender" elige "Nunca" con la PC enchufada.
)

echo.
echo Listo, para la cuenta de Windows "%USERNAME%": desde ahora, al entrar a Windows con esta cuenta, la ventana
echo "Impresora de Encarbox" se abre sola, minimizada (abajo, en la barra de tareas).
echo Si en esta PC entran con otra cuenta, corre este archivo tambien con esa.
echo.
echo Si la ventana ya esta abierta, cierrala con la X y vuelve a abrirla con doble clic en impresora-encarbox.bat:
echo asi un clic adentro ya no la pone en pausa.
echo.
pause
