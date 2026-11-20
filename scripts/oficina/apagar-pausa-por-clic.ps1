# Apaga la "edicion rapida" de la consola de la ventana "Impresora de Encarbox". Con ella, un clic adentro empieza a
# seleccionar texto (el titulo dice "Seleccionar") y la ventana queda en pausa, sin imprimir, hasta que alguien aprieta Esc.
#
# Lo corre la ventana al empezar (php artisan impresion:atender, en ImpresionAtender::sinEdicionRapida), como otro
# programa que comparte su consola: el modo es de la consola, asi que queda apagada mientras la ventana siga abierta.
# No se corre desde impresora-encarbox.bat: cmd puede volver a poner su modo cuando termina cada programa.
# Es PowerShell, que viene con Windows, y no PHP con FFI: el 20 de noviembre, en la PC de la oficina, FFI hacia caer a
# PHP de golpe (0xC0000005) apenas llamaba a Windows.
#
# Contesta una palabra, que la ventana pone en palabras en su registro (ImpresionAtender::comoLeFue):
#   ya          ya estaba apagada (por ejemplo, desde Propiedades de la ventana)
#   ok          estaba encendida y la apago
#   abrir 5     no pudo abrir la consola, con el numero de error de Windows (igual "leer 5" y "cambiar 5")
#   sigue       Windows la dejo encendida
#   error ...   otra cosa, con el mensaje de PowerShell
# Termina con 0 si quedo apagada y con 1 si no.
#
# Va sin acentos: Windows PowerShell lee este archivo con la pagina de codigos de la PC.

$ErrorActionPreference = 'Stop'

# Sin el aviso de "preparando modulos" que Windows PowerShell da a veces la primera vez: con la salida a un archivo,
# llega como texto raro antes de la palabra
$ProgressPreference = 'SilentlyContinue'

try {
    # Lo que llama a Windows va en C#, que PowerShell compila al momento: asi los numeros son los de Windows, sin las
    # conversiones de PowerShell (en el, 0xC0000000 es un numero negativo). Sin -IgnoreWarnings, un aviso del
    # compilador cuenta como error y no compila
    Add-Type -IgnoreWarnings -TypeDefinition @'
using System;
using System.Runtime.InteropServices;

public static class EncarboxConsola
{
    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    static extern IntPtr CreateFileW(string nombre, uint acceso, uint compartir, IntPtr seguridad, uint como, uint atributos, IntPtr plantilla);

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool GetConsoleMode(IntPtr consola, out uint modo);

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool SetConsoleMode(IntPtr consola, uint modo);

    [DllImport("kernel32.dll")]
    static extern bool CloseHandle(IntPtr objeto);

    // ENABLE_QUICK_EDIT_MODE
    const uint EDICION_RAPIDA = 0x40;

    // ENABLE_EXTENDED_FLAGS: sin esta, Windows no cambia la edicion rapida
    const uint EXTENDIDAS = 0x80;

    public static string Apagar()
    {
        // La entrada de la consola, por su nombre: la entrada de este programa es una tuberia de la ventana, no la
        // consola. Para leer y escribir (GENERIC_READ | GENERIC_WRITE), compartida (FILE_SHARE_READ | FILE_SHARE_WRITE),
        // la que ya existe (OPEN_EXISTING)
        IntPtr consola = CreateFileW("CONIN$", 0xC0000000, 3, IntPtr.Zero, 3, 0, IntPtr.Zero);

        // Si no pudo, Windows devuelve -1 (INVALID_HANDLE_VALUE)
        if (consola == new IntPtr(-1))
        {
            return "abrir " + Marshal.GetLastWin32Error();
        }

        try
        {
            uint modo;

            if (!GetConsoleMode(consola, out modo))
            {
                return "leer " + Marshal.GetLastWin32Error();
            }

            // Ya apagada (por ejemplo, desde Propiedades de la ventana): no hay nada que hacer
            if ((modo & EDICION_RAPIDA) == 0)
            {
                return "ya";
            }

            if (!SetConsoleMode(consola, (modo & ~EDICION_RAPIDA) | EXTENDIDAS))
            {
                return "cambiar " + Marshal.GetLastWin32Error();
            }

            // Lo que importa es que quede apagada
            uint ahora;

            if (!GetConsoleMode(consola, out ahora) || (ahora & EDICION_RAPIDA) != 0)
            {
                return "sigue";
            }

            return "ok";
        }
        finally
        {
            CloseHandle(consola);
        }
    }
}
'@

    $respuesta = [EncarboxConsola]::Apagar()
} catch {
    $respuesta = "error $($_.Exception.Message)"
}

$respuesta

if ($respuesta -eq 'ya' -or $respuesta -eq 'ok') {
    exit 0
}

exit 1
