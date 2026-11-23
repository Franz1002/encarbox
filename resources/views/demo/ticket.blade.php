{{-- La demo: el ticket que habría salido en la térmica (DemoTicketController). El papel es de 80 mm: 48 letras por
     renglón, 64 con la letra chica y 24 con la grande. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Ticket de la demo · Encarbox</title>
    <link rel="icon" href="{{ asset('img/pwa/icono-192.png') }}">
    <style>
        :root { --fondo: #e7e5e4; --texto: #1c1917; --suave: #57534e; --papel: #ffffff; --borde: #d6d3d1; }
        @media (prefers-color-scheme: dark) { :root { --fondo: #1c1917; --texto: #f5f5f4; --suave: #a8a29e; --borde: #44403c; } }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--fondo); color: var(--texto); font-family: system-ui, sans-serif; padding: 16px; }
        .cabeza { max-width: 420px; margin: 0 auto 14px; }
        .cabeza h1 { font-size: 1.05rem; margin: 0 0 4px; }
        .cabeza p { margin: 0; color: var(--suave); font-size: .9rem; line-height: 1.4; }
        .papel { background: var(--papel); color: #111; width: 100%; max-width: 420px; margin: 0 auto; padding: 14px 12px 18px;
                 box-shadow: 0 1px 3px rgba(0,0,0,.18); font-family: "DejaVu Sans Mono", Consolas, "Courier New", monospace;
                 container-type: inline-size; }
        .r { white-space: pre-wrap; word-break: break-word; font-size: calc(100cqw / 48 * 1.65); line-height: 1.3; min-height: 1.3em; }
        .r.centro { text-align: center; } .r.derecha { text-align: right; }
        .r b { font-weight: 700; }
        .chica { font-size: .75em; }
        .grande { font-size: 2em; line-height: 1.15; }
        .qr, .talon { display: block; margin: 6px auto; }
        .qr { width: 42%; image-rendering: pixelated; }
        .talon { width: 100%; image-rendering: pixelated; border: 1px dashed #bbb; }
        .corte { border: 0; border-top: 2px dashed #999; margin: 14px -12px; position: relative; }
        .corte::after { content: "✂ corte"; position: absolute; right: 6px; top: -10px; background: #fff; color: #777;
                        font: 11px system-ui, sans-serif; padding: 0 4px; }
    </style>
</head>
<body>
    <div class="cabeza">
        <h1>Demo · {{ $descripcion }}</h1>
        <p>Así saldría en la impresora térmica de la oficina (papel de 80 mm). En la demo no se imprime nada.</p>
    </div>

    <div class="papel">
        @foreach ($renglones as $r)
            @if ($r['tipo'] === 'texto')
                <div class="r {{ $r['alinear'] }}">@foreach ($r['partes'] as $p)<span class="{{ $p['chica'] ? 'chica' : '' }} {{ $p['grande'] ? 'grande' : '' }}">@if ($p['negrita'])<b>{{ $p['texto'] }}</b>@else{{ $p['texto'] }}@endif</span>@endforeach</div>
            @elseif ($r['tipo'] === 'qr')
                <img class="qr" src="{{ $r['imagen'] }}" alt="QR: {{ $r['contenido'] }}">
            @elseif ($r['tipo'] === 'imagen')
                @if ($r['imagen'])
                    <img class="talon" src="{{ $r['imagen'] }}" alt="Talón del paquete">
                @else
                    <div class="r centro">[talón]</div>
                @endif
            @else
                <hr class="corte">
            @endif
        @endforeach
    </div>
</body>
</html>
