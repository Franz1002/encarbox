{{--
    El reporte de un mes de una vendedora, para guardar o mandar (App\Services\ReporteVendedora). Con su logo, si lo tiene,
    y el de Encarbox. Sin los celulares de sus clientes: un archivo se reenvía fácil. Es para dompdf: solo tablas y CSS
    simple; hoja carta.
--}}
@use('App\Services\CobroDomicilio')
@use('App\Services\LogoVendedor')
@use('App\Services\ReporteVendedora')
@use('App\Services\ResumenDelMes')
@php
    $imagen = fn (?string $archivo): ?string => $archivo && is_file($archivo) && function_exists('imagecreatefrompng')
        ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($archivo)) : null;
    $suLogo = $imagen(LogoVendedor::archivo($vendedor, 'icono-192'));
    $icono = $imagen(public_path('img/pwa/icono-192.png'));
    $masDejados = max(1, collect($r['semanas'])->max('dejados'));
    $paquetes = fn (int $n): string => $n === 1 ? '1 paquete' : "{$n} paquetes";
    $cuentas = array_filter([
        'Paquetes que dejó' => $r['dejados'],
        'Entregados' => $r['entregados'] . ' (' . $r['porcentaje'] . '%)',
        'Por entregar' => $r['por_entregar'],
        'Los recogen en promedio' => $r['dias'] !== null ? ReporteVendedora::enDias($r['dias']) : null,
    ], fn ($v): bool => $v !== null);
    $detalles = array_filter([
        'Recogidos en la oficina' => $r['en_oficina'],
        'Entregados a domicilio' => $r['a_domicilio'],
        'Pasaron el plazo de custodia' => $r['vencidos'],
        'Se los devolvimos' => $r['devueltos'],
        'Enviados a otro lugar' => $r['enviados'],
        'Almacenaje que pagó al dejarlos' => $r['pagado'] > 0 ? CobroDomicilio::bs($r['pagado']) . ' (' . $paquetes($r['pagados']) . ')' : null,
    ]);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte de {{ ResumenDelMes::nombreMes($r['mes']) }} · {{ $vendedor->nombre }}</title>
    <style>
        @page { margin: 36px 40px 54px 40px; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #0b1b4d; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: middle; text-align: left; }
        .cabeza td { padding-bottom: 12px; border-bottom: 2px solid #00785a; }
        .cabeza h1 { margin: 0; font-size: 19px; }
        .gris { color: #4a5885; }
        h2 { margin: 20px 0 8px; font-size: 12.5px; }
        .cuentas td { width: 25%; padding: 12px; background: #f3f6fb; border-right: 6px solid #fff; }
        .cuentas b { display: block; font-size: 17px; }
        .datos td { padding: 5px 0; border-bottom: 1px solid #dbe3f3; }
        .datos td.num, th.num { text-align: right; font-weight: bold; }
        .semanas td { padding: 4px 0; }
        .largo { height: 11px; background: #dbe3f3; }
        .hecho { height: 11px; background: #00785a; }
        .muestra { display: inline-block; width: 9px; height: 9px; background: #dbe3f3; }
        .lista { font-size: 9px; }
        .lista th { padding: 6px 6px; background: #001147; color: #fff; }
        .lista td { padding: 5px 6px; border-bottom: 1px solid #dbe3f3; vertical-align: top; }
        .lista tr { page-break-inside: avoid; }
        .lista thead { display: table-header-group; }
        .pie { position: fixed; bottom: -34px; left: 0; right: 0; font-size: 8.5px; color: #4a5885; }
    </style>
</head>
<body>
    <div class="pie">Generado el {{ \App\Services\EnlaceVendedor::fecha(now()) }} a las {{ now()->format('H:i') }} · Encarbox, {{ config('encarbox.sitio.direccion') }}, Cochabamba · encarbox.org</div>

    <table class="cabeza">
        <tr>
            @if ($suLogo)<td style="width: 62px"><img src="{{ $suLogo }}" width="50" height="50" alt=""></td>@endif
            <td>
                <h1>{{ $vendedor->nombre }}</h1>
                <span class="gris" style="font-size: 12px">Reporte de {{ ResumenDelMes::nombreMes($r['mes']) }}{{ $r['actual'] ? ', hasta hoy' : '' }}</span>
            </td>
            <td style="width: 130px; text-align: right">
                @if ($icono)<img src="{{ $icono }}" width="30" height="30" alt=""><br>@endif
                <b>ENCARBOX</b>
            </td>
        </tr>
    </table>

    <table class="cuentas" style="margin-top: 16px">
        <tr>@foreach ($cuentas as $que => $cuanto)<td><b>{{ $cuanto }}</b><span class="gris">{{ $que }}</span></td>@endforeach</tr>
    </table>
    @if ($r['comparacion'])<p class="gris">{{ $r['comparacion'] }}.</p>@endif

    @if ($detalles !== [])
        <h2>Cómo van</h2>
        <table class="datos">
            @foreach ($detalles as $que => $cuanto)<tr><td>{{ $que }}</td><td class="num">{{ $cuanto }}</td></tr>@endforeach
        </table>
    @endif

    <h2>Semana por semana</h2>
    <table class="semanas">
        @foreach ($r['semanas'] as $semana)
            @php
                $ancho = round($semana['dejados'] * 380 / $masDejados);
                $hecho = $semana['dejados'] > 0 ? round($semana['entregados'] * $ancho / $semana['dejados']) : 0;
            @endphp
            <tr>
                <td style="width: 90px">{{ $semana['texto'] }}</td>
                <td><div class="largo" style="width: {{ $ancho }}px"><div class="hecho" style="width: {{ $hecho }}px"></div></div></td>
                <td style="width: 60px; text-align: right">{{ $semana['dejados'] > 0 ? $semana['entregados'] . ' de ' . $semana['dejados'] : 'Nada' }}</td>
            </tr>
        @endforeach
    </table>
    <p class="gris"><span class="muestra" style="background: #00785a"></span> Entregados &nbsp;&nbsp; <span class="muestra"></span> Todavía no</p>

    @if ($r['clientes'] !== [])
        <h2>Sus mejores clientes</h2>
        <table class="datos">
            @foreach ($r['clientes'] as $cliente)<tr><td>{{ $cliente['nombre'] }}</td><td class="num">{{ $paquetes($cliente['paquetes']) }}</td></tr>@endforeach
        </table>
    @endif

    @if ($r['por_atender'] !== [])
        <h2>Esperan a su cliente</h2>
        <table class="datos">
            @foreach (array_slice($r['por_atender'], 0, ReporteVendedora::ESPERAN) as $espera)
                <tr><td>{{ $espera['paquete']->destinatario_nombre }} <span class="gris">· {{ $espera['paquete']->codigo }}</span></td><td class="num">{{ $espera['texto'] }}</td></tr>
            @endforeach
        </table>
        @if (count($r['por_atender']) > ReporteVendedora::ESPERAN)
            <p class="gris">Y {{ count($r['por_atender']) - ReporteVendedora::ESPERAN }} más: están en la lista.</p>
        @endif
    @endif

    {{-- En hoja nueva: si no, el título podía quedar solo al pie de la primera (dompdf no los mantiene juntos) --}}
    <h2 style="margin-top: 0; page-break-before: always">Todos los paquetes del mes ({{ $r['dejados'] }})</h2>
    <table class="lista">
        <thead><tr><th style="width: 38px">Fecha</th><th style="width: 78px">Número</th><th>Cliente</th><th>Qué es</th><th style="width: 150px">Estado</th></tr></thead>
        <tbody>
            @foreach ($r['paquetes'] as $p)
                <tr><td>{{ $p->created_at->format('d/m') }}</td><td>{{ $p->codigo }}</td><td>{{ $p->destinatario_nombre }}</td><td>{{ $p->descripcion }}</td><td>{{ ReporteVendedora::comoVa($p) }}</td></tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
