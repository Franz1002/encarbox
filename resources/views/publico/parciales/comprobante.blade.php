{{--
    El comprobante que recibe quien deja un paquete, dibujado como sale de la impresora:
    es lo que mejor explica el servicio (un código para retirar). Los datos son de ejemplo;
    la tarifa y el plazo salen de la configuración, igual que en el ticket real.
--}}
@php
    $negocio = config('encarbox.negocio');
    $costo = (float) config('encarbox.costo_por_defecto', 3);
    $tarifa = $costo == (int) $costo ? (int) $costo : number_format($costo, 2);
    $dias = (int) config('encarbox.periodo_dias', 7);
@endphp
<div class="comprobante" role="img" aria-label="Ejemplo de comprobante: código de retiro ENB-7K4M2X, almacenaje Bs {{ $tarifa }} por {{ $dias }} días.">
    <div class="comprobante__papel" aria-hidden="true">
        <p class="comprobante__negocio">{{ $negocio['nombre'] ?? 'ENCARBOX' }}</p>
        <p class="comprobante__lema">{{ $negocio['lema'] ?? 'Custodia y entrega de encomiendas' }}</p>

        <hr>

        <p class="comprobante__etiqueta">Destinatario</p>
        <p class="comprobante__par"><span>Rosa Quispe</span><span>7•• •• •42</span></p>
        <p class="comprobante__par"><span>Bultos: 1</span><span>Estado: bueno</span></p>

        <hr>

        <p class="comprobante__par"><span>Almacenaje ({{ $dias }} días)</span><span>Bs {{ $tarifa }}</span></p>
        <p class="comprobante__nota">Lo paga el destinatario al retirar.</p>

        <hr>

        <p class="comprobante__etiqueta comprobante__etiqueta--centro">Código de retiro</p>
        <p class="comprobante__codigo">ENB-7K4M2X</p>

        {{-- QR real del código de ejemplo (el ticket impreso lleva uno igual) --}}
        <svg class="comprobante__qr" viewBox="-2 -2 25 25" shape-rendering="crispEdges">
            <path fill="currentColor" d="M0 0h7v1h-7zM8 0h4v1h-4zM14 0h7v1h-7zM0 1h1v1h-1zM6 1h1v1h-1zM9 1h2v1h-2zM12 1h1v1h-1zM14 1h1v1h-1zM20 1h1v1h-1zM0 2h1v1h-1zM2 2h3v1h-3zM6 2h1v1h-1zM9 2h1v1h-1zM11 2h2v1h-2zM14 2h1v1h-1zM16 2h3v1h-3zM20 2h1v1h-1zM0 3h1v1h-1zM2 3h3v1h-3zM6 3h1v1h-1zM8 3h2v1h-2zM11 3h2v1h-2zM14 3h1v1h-1zM16 3h3v1h-3zM20 3h1v1h-1zM0 4h1v1h-1zM2 4h3v1h-3zM6 4h1v1h-1zM10 4h1v1h-1zM14 4h1v1h-1zM16 4h3v1h-3zM20 4h1v1h-1zM0 5h1v1h-1zM6 5h1v1h-1zM10 5h1v1h-1zM12 5h1v1h-1zM14 5h1v1h-1zM20 5h1v1h-1zM0 6h7v1h-7zM8 6h1v1h-1zM10 6h1v1h-1zM12 6h1v1h-1zM14 6h7v1h-7zM9 7h3v1h-3zM2 8h1v1h-1zM4 8h3v1h-3zM8 8h1v1h-1zM10 8h1v1h-1zM12 8h2v1h-2zM17 8h1v1h-1zM20 8h1v1h-1zM1 9h1v1h-1zM3 9h3v1h-3zM8 9h2v1h-2zM11 9h5v1h-5zM2 10h3v1h-3zM6 10h1v1h-1zM8 10h1v1h-1zM10 10h3v1h-3zM16 10h1v1h-1zM18 10h2v1h-2zM0 11h4v1h-4zM5 11h1v1h-1zM12 11h3v1h-3zM16 11h2v1h-2zM19 11h1v1h-1zM1 12h3v1h-3zM6 12h2v1h-2zM9 12h1v1h-1zM11 12h4v1h-4zM17 12h1v1h-1zM8 13h2v1h-2zM12 13h2v1h-2zM16 13h2v1h-2zM19 13h2v1h-2zM0 14h7v1h-7zM10 14h1v1h-1zM14 14h3v1h-3zM18 14h1v1h-1zM20 14h1v1h-1zM0 15h1v1h-1zM6 15h1v1h-1zM8 15h1v1h-1zM10 15h1v1h-1zM12 15h1v1h-1zM14 15h2v1h-2zM0 16h1v1h-1zM2 16h3v1h-3zM6 16h1v1h-1zM8 16h1v1h-1zM11 16h1v1h-1zM14 16h1v1h-1zM16 16h5v1h-5zM0 17h1v1h-1zM2 17h3v1h-3zM6 17h1v1h-1zM9 17h2v1h-2zM12 17h1v1h-1zM17 17h1v1h-1zM19 17h1v1h-1zM0 18h1v1h-1zM2 18h3v1h-3zM6 18h1v1h-1zM8 18h3v1h-3zM14 18h4v1h-4zM20 18h1v1h-1zM0 19h1v1h-1zM6 19h1v1h-1zM9 19h1v1h-1zM12 19h1v1h-1zM15 19h2v1h-2zM18 19h3v1h-3zM0 20h7v1h-7zM10 20h7v1h-7zM18 20h1v1h-1zM20 20h1v1h-1z"/>
        </svg>

        <p class="comprobante__nota comprobante__nota--centro">Se retira con este código y el celular del destinatario.</p>
    </div>
</div>
