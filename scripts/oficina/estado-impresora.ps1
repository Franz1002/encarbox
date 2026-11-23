# Como esta la impresora de los tickets en Windows, para que el panel avise si esta apagada o trabada aunque Windows
# acepte los tickets (Windows los guarda en su cola aunque la termica este apagada o sin papel, y la ventana cree que
# salieron).
#
# Lo corre la ventana "Impresora de Encarbox" (php artisan impresion:atender, en ImpresionAtender::mirarWindows) una vez
# por minuto, como otro programa: si falla o tarda, la ventana sigue imprimiendo igual. Solo lee: no cambia nada.
#
# -Nombre es el de IMPRESORA_TICKETS: el nombre con que se comparte la impresora (TICKET) o el suyo en Windows.
#
# Contesta una linea por dato, "clave=valor":
#   existe=0|1        si Windows tiene esa impresora (en esta PC)
#   sinconexion=0|1   si Windows la tiene "sin conexion" o "usar sin conexion"
#   problema=...      lo que Windows sabe que le pasa: papel, tapa, atascada, o vacio
#   trabajos=N        cuantos tickets esperan en su cola de Windows
#   espera=S          cuantos segundos lleva esperando el mas viejo de ellos (0 sin ninguno)
# o "error=..." si no pudo mirar, con el mensaje de PowerShell. Termina con 0 si pudo mirar y con 1 si no.
# Con una termica por USB, Windows no siempre se entera de que esta apagada o sin papel: lo que si se nota es que los
# tickets se quedan en su cola. Por eso el panel mira sobre todo "espera".
#
# Va sin acentos: Windows PowerShell lee este archivo con la pagina de codigos de la PC.

param(
    [Parameter(Mandatory = $true)][string]$Nombre
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

try {
    $impresora = Get-CimInstance -ClassName Win32_Printer |
        Where-Object { $_.ShareName -eq $Nombre -or $_.Name -eq $Nombre } |
        Select-Object -First 1

    if ($null -eq $impresora) {
        Write-Output 'existe=0'
        exit 0
    }

    # 7 es "sin conexion" en PrinterStatus y en ExtendedPrinterStatus; 9, en DetectedErrorState
    $sinConexion = [bool]$impresora.WorkOffline -or [int]$impresora.PrinterStatus -eq 7 `
        -or [int]$impresora.ExtendedPrinterStatus -eq 7 -or [int]$impresora.DetectedErrorState -eq 9

    $problema = switch ([int]$impresora.DetectedErrorState) {
        4 { 'papel' }
        7 { 'tapa' }
        8 { 'atascada' }
        default { '' }
    }

    # El nombre de cada trabajo es "nombre de la impresora, numero": se compara lo que va antes de la ultima coma
    $trabajos = @(Get-CimInstance -ClassName Win32_PrintJob | Where-Object {
        $n = [string]$_.Name
        $coma = $n.LastIndexOf(',')
        $coma -gt 0 -and $n.Substring(0, $coma).Trim() -eq $impresora.Name
    })

    $espera = 0
    $ahora = Get-Date
    foreach ($t in $trabajos) {
        if ($null -ne $t.TimeSubmitted) {
            $segundos = [int][Math]::Max(0, ($ahora - $t.TimeSubmitted).TotalSeconds)
            if ($segundos -gt $espera) { $espera = $segundos }
        }
    }

    Write-Output 'existe=1'
    Write-Output ('sinconexion=' + [int]$sinConexion)
    Write-Output ('problema=' + $problema)
    Write-Output ('trabajos=' + $trabajos.Count)
    Write-Output ('espera=' + $espera)
    exit 0
} catch {
    Write-Output ('error=' + ($_.Exception.Message -replace '\s+', ' '))
    exit 1
}
