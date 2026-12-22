@extends('publico.layout')

@section('titulo', 'Términos del servicio | Encarbox')
@section('descripcion', 'Condiciones del servicio de custodia y entrega de encomiendas de Encarbox en Cochabamba.')

@section('contenido')
@php
    $s = config('encarbox.sitio');
    $costo = (float) config('encarbox.costo_por_defecto', 3);
    $tarifa = $costo == (int) $costo ? (int) $costo : number_format($costo, 2);
    $dias = (int) config('encarbox.periodo_dias', 7);
    $plazo = (int) ($s['plazo_custodia_dias'] ?? 30);
    $abandono = (int) ($s['plazo_abandono_dias'] ?? 15);
    $tope = (int) ($s['tope_sin_valor_bs'] ?? 100);
@endphp

<section class="seccion">
    <div class="contenedor texto-legal">
        <h1>Términos del servicio</h1>
        <p class="actualizado">Última actualización: 22 de diciembre de 2026</p>

        <h2>1. El servicio</h2>
        <p>
            {{ $s['nombre'] }} recibe paquetes en su oficina de {{ $s['direccion'] }}, Cochabamba,
            los guarda y los entrega al destinatario, en la oficina o a domicilio. Al dejar un paquete,
            el remitente acepta estos términos.
        </p>
        <p>
            Estos términos se aplican a la custodia de encomiendas. El almacenamiento de productos y la
            entrega de pedidos para negocios se acuerdan por escrito con cada cliente.
        </p>

        <h2>2. Registro del paquete</h2>
        <ul>
            <li>El remitente indica su nombre y celular, y el nombre y celular del destinatario.</li>
            <li>Registramos la cantidad de bultos y el estado en que recibimos el paquete.</li>
            <li>El remitente recibe un comprobante con el código de retiro.</li>
        </ul>

        <h2>3. Lo que aceptamos y lo que no</h2>
        <p>
            Podemos guardar <strong>dinero, joyas y documentos</strong> solo si vienen en un sobre o caja
            <strong>cerrada</strong> y el remitente declara su valor al registrarlos.
        </p>
        <p>No aceptamos:</p>
        <ul>
            <li>Armas, municiones, explosivos o material inflamable.</li>
            <li>Drogas o sustancias ilegales o peligrosas.</li>
            <li>Animales vivos y alimentos perecibles.</li>
            <li>Cualquier objeto cuya tenencia o envío esté prohibido por la ley.</li>
        </ul>
        <p>Podemos rechazar un paquete si sospechamos que su contenido no está permitido.</p>

        <h2>4. Contenido del paquete</h2>
        <p>
            No abrimos ni revisamos el contenido. El remitente es responsable de lo que entrega.
            No respondemos por contenido no declarado ni por daños internos cuando el paquete se
            entrega cerrado y con el empaque en el mismo estado en que lo recibimos.
        </p>

        <h2>5. Pérdida o daño</h2>
        <p>
            Si un paquete se pierde o daña mientras está bajo nuestro cuidado y por nuestra
            responsabilidad, respondemos hasta el <strong>valor declarado</strong> al registrarlo.
            Si no se declaró un valor, respondemos hasta <strong>Bs {{ $tope }}</strong>.
        </p>

        <h2>6. Aviso y entrega</h2>
        <ul>
            <li>Avisamos al destinatario que tiene un paquete y nos comunicamos con él para coordinar la entrega en la oficina o a domicilio.</li>
            <li>Para retirar, se debe presentar el <strong>código de retiro</strong> y el <strong>número de celular del destinatario</strong>.</li>
            <li>Otra persona puede retirar en nombre del destinatario si presenta ambos datos.</li>
            <li>Al entregar, registramos el nombre y la firma de quien recibe.</li>
        </ul>

        <h2>7. Tarifas y pago</h2>
        <ul>
            <li>El remitente no paga nada al dejar el paquete.</li>
            <li>
                El destinatario paga el almacenaje al retirar: <strong>Bs {{ $tarifa }} por cada período de {{ $dias }} días</strong>.
                Cada período iniciado se cobra completo (por ejemplo, del día 1 al {{ $dias }} se paga un período,
                y del día {{ $dias + 1 }} al {{ $dias * 2 }}, dos).
            </li>
            <li>La tarifa puede variar según el tamaño del paquete; se informa al registrarlo.</li>
            <li>La entrega a domicilio tiene un costo adicional según la distancia. Se informa antes de la entrega y se paga con QR por adelantado o, si se coordina con la oficina, al recibir el paquete.</li>
        </ul>

        <h2>8. Plazo de custodia y paquetes no retirados</h2>
        <p>
            Guardamos cada paquete hasta <strong>{{ $plazo }} días</strong>. Durante ese tiempo intentamos
            comunicarnos con el destinatario para coordinar su entrega.
        </p>
        <p>
            Si se cumple el plazo y no logramos entregarlo, avisamos al remitente. Si en los
            <strong>{{ $abandono }} días</strong> siguientes nadie lo retira, el paquete se considera abandonado
            y {{ $s['nombre'] }} puede disponer de él (donarlo o desecharlo), dejando constancia en nuestro registro.
        </p>

        <h2>9. Reclamos</h2>
        <p>
            Cualquier reclamo sobre el estado de un paquete debe hacerse al momento de recibirlo.
            Puede escribirnos por WhatsApp al
            <a class="enlace" href="https://wa.me/{{ $s['whatsapp'] }}">+{{ $s['whatsapp'] }}</a>
            o acercarse a nuestra oficina.
        </p>

        <h2>10. Datos personales</h2>
        <p>
            Tratamos sus datos según nuestra
            <a class="enlace" href="{{ route('privacidad') }}">Política de privacidad</a>.
        </p>

        <h2>11. Cambios</h2>
        <p>
            Podemos actualizar estos términos. La versión vigente es la publicada en esta página; los paquetes
            ya registrados se rigen por los términos vigentes al momento de dejarlos.
        </p>

        <h2>12. Contacto</h2>
        <p>
            {{ $s['nombre'] }} · {{ $s['direccion'] }}, Cochabamba<br>
            WhatsApp: {{ implode(' · ', $s['telefonos']) }}<br>
            {{ $s['horario'] }}
        </p>
    </div>
</section>
@endsection