# Que la PC de la oficina no se suspenda (ni hiberne) sola mientras esta enchufada. Suspendida, la ventana "Impresora de
# Encarbox" deja de preguntar y lo que se pide imprimir desde el sistema espera sin salir (el panel lo muestra como un
# corte: "la PC estuvo suspendida o la ventana en pausa").
#
# Lo corren instalar-impresora-al-encender.bat (-Accion apagar) y quitar-impresora-al-encender.bat (-Accion volver).
# Solo cambia lo de "enchufada" (AC): con bateria, una laptop sigue suspendiendose como antes. La pantalla se sigue
# apagando sola: eso no frena la impresora.
#
# Antes de cambiar nada, guarda cuanto esperaba la PC (en segundos) en -Archivo, para que quitar lo deje como estaba. Si
# ese archivo ya existe (se corrio el instalador otra vez), no lo pisa: guardaria el "nunca" que puso la vez anterior.
#
# Lo lee y lo cambia con powercfg, que viene con Windows y no pide permisos de administrador para el plan de energia en
# uso. Lo que dice powercfg sale en el idioma de Windows: de su respuesta se usan solo los numeros. Los dos ultimos son
# los que valen ahora: enchufada (AC) y con bateria (DC).
#
# Escribe una linea para la persona y termina con 0 si quedo como se pidio, con 1 si no.
# Va sin acentos: Windows PowerShell lee este archivo con la pagina de codigos de la PC.

param(
    [Parameter(Mandatory = $true)][ValidateSet('apagar', 'volver')][string]$Accion,
    [Parameter(Mandatory = $true)][string]$Archivo
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

# Suspender y, si la PC lo tiene, hibernar: con la suspension en "nunca", una PC que hiberna sola igual se apaga
$ajustes = @('STANDBYIDLE', 'HIBERNATEIDLE')

# Cuantos segundos espera ahora, enchufada, antes de hacerlo. Null si Windows no tiene ese ajuste (una PC sin hibernar)
function Leer([string]$ajuste) {
    $salida = & powercfg /query SCHEME_CURRENT SUB_SLEEP $ajuste 2>$null
    if ($LASTEXITCODE -ne 0) { return $null }
    $numeros = @([regex]::Matches(($salida -join "`n"), '0x[0-9a-fA-F]+') | ForEach-Object { $_.Value })
    if ($numeros.Count -lt 2) { return $null }
    return [Convert]::ToInt64($numeros[$numeros.Count - 2].Substring(2), 16)
}

function Poner([string]$ajuste, [long]$segundos) {
    & powercfg /setacvalueindex SCHEME_CURRENT SUB_SLEEP $ajuste $segundos 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "powercfg no cambio $ajuste" }
}

try {
    if ($Accion -eq 'apagar') {
        $antes = @{}
        foreach ($a in $ajustes) {
            $valor = Leer $a
            if ($null -ne $valor) { $antes[$a] = $valor }
        }
        if (-not $antes.ContainsKey('STANDBYIDLE')) { throw 'no se pudo leer cuando se suspende' }

        if (-not (Test-Path -LiteralPath $Archivo)) {
            ($antes.GetEnumerator() | ForEach-Object { "$($_.Key)=$($_.Value)" }) | Set-Content -LiteralPath $Archivo -Encoding ASCII
        }

        $yaEstaba = -not ($antes.Values | Where-Object { $_ -ne 0 })
        foreach ($a in $antes.Keys) { Poner $a 0 }
        & powercfg /setactive SCHEME_CURRENT 2>$null | Out-Null

        # Se comprueba leyendolo otra vez: powercfg puede contestar bien y que una politica de la PC lo deje como estaba
        foreach ($a in $antes.Keys) {
            if ((Leer $a) -ne 0) { throw "Windows no dejo cambiar $a" }
        }

        if ($yaEstaba) {
            Write-Output 'La PC ya estaba configurada para no suspenderse sola con la PC enchufada.'
        } else {
            Write-Output 'Con la PC enchufada, ya no se suspende sola. La pantalla se sigue apagando como antes.'
        }
        exit 0
    }

    # volver
    if (-not (Test-Path -LiteralPath $Archivo)) {
        Write-Output 'La suspension de la PC no se toco: queda como esta.'
        exit 0
    }
    $guardado = @{}
    foreach ($linea in (Get-Content -LiteralPath $Archivo)) {
        if ($linea -match '^(STANDBYIDLE|HIBERNATEIDLE)=(\d+)$') { $guardado[$Matches[1]] = [long]$Matches[2] }
    }
    foreach ($a in $guardado.Keys) { Poner $a $guardado[$a] }
    & powercfg /setactive SCHEME_CURRENT 2>$null | Out-Null
    Remove-Item -LiteralPath $Archivo -Force
    Write-Output 'Listo: la PC vuelve a suspenderse sola como antes.'
    exit 0
} catch {
    Write-Output ('No se pudo cambiar la suspension de la PC (' + $_.Exception.Message + ').')
    exit 1
}
