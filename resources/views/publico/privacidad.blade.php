@extends('publico.layout')

@section('titulo', 'Política de privacidad | Encarbox')
@section('descripcion', 'Cómo Encarbox recopila, usa y protege los datos personales de sus clientes.')

@section('contenido')
@php $s = config('encarbox.sitio'); @endphp

<section class="seccion">
    <div class="contenedor texto-legal">
        <h1>Política de privacidad</h1>
        <p class="actualizado">Última actualización: 24 de diciembre de 2026</p>

        <h2>1. Quiénes somos</h2>
        <p>
            {{ $s['nombre'] }} es un servicio de custodia de encomiendas, almacenamiento de productos
            y entrega de pedidos ubicado en {{ $s['direccion'] }}, Cochabamba, Bolivia.
            @if ($s['titular_legal'])
                El responsable de los datos es {{ $s['titular_legal'] }}@if ($s['nit']), NIT {{ $s['nit'] }}@endif.
            @endif
        </p>

        <h2>2. Qué datos recopilamos</h2>
        <ul>
            <li><strong>De quien deja un paquete (remitente):</strong> nombre, número de celular y, cuando corresponde, número de carnet de identidad.</li>
            <li><strong>De quien recibe un paquete (destinatario):</strong> nombre y número de celular que nos proporciona el remitente.</li>
            <li><strong>Del paquete:</strong> código de retiro, fechas de recepción y entrega, cantidad de bultos, estado al recibirlo, valor declarado y observaciones.</li>
            <li><strong>Al registrarlo con la cámara:</strong> a veces fotografiamos la etiqueta del paquete para leer el nombre y el celular del destinatario. La foto se borra apenas se registra el paquete o, si no se registra, al día siguiente.</li>
            <li><strong>Para entregas a domicilio:</strong> dirección, referencias y, si usted la comparte, su ubicación.</li>
            <li><strong>Al ver en este sitio cuánto cuesta una entrega:</strong> usamos el punto que marca en el mapa solo para medir la distancia. No lo guardamos con sus datos ni sabemos de quién es.</li>
            <li><strong>Al entregar:</strong> nombre de quien retira, su firma y el registro del pago.</li>
            <li><strong>Por WhatsApp:</strong> los mensajes que usted nos envía y el estado de los mensajes que le enviamos (enviado, entregado, leído).</li>
            <li><strong>Si participa en un sorteo:</strong> su nombre y su celular, que se ven en la ruleta mientras lo transmitimos en vivo. Solo participa quien nos escribe para hacerlo, y puede pedirnos que lo quitemos.</li>
            <li><strong>Al seguir un paquete en este sitio:</strong> la conexión (dirección IP) y el tipo de equipo de cada consulta, para evitar que alguien adivine números de paquete.</li>
            <li><strong>Al visitar este sitio:</strong> contamos las visitas sin cookies y sin guardar su conexión ni su navegador. De cada página vista guardamos solo cuál fue, el día, si fue desde un celular, una tableta o una computadora, y de dónde llegó (por ejemplo, TikTok o Google). Para no contar dos veces a la misma persona en un día usamos un código que cambia cada día y que no permite saber quién es. Se borran al año.</li>
            <li><strong>De negocios clientes:</strong> los datos de contacto del negocio y los de los destinatarios de sus pedidos.</li>
            <li><strong>Si pide ser vendedor en este sitio:</strong> su nombre, el de su tienda, su celular, qué vende, el enlace de su página y su zona, y la conexión desde donde lo envió. Si no la aprobamos, se borran 30 días después de revisarla.</li>
            <li><strong>Si pide que le avisemos cuando abramos una oficina nueva:</strong> su nombre, el de su tienda, su celular y la conexión desde donde lo envió, solo para escribirle cuando abramos. Se borran al año, o antes si nos lo pide.</li>
            <li><strong>Si es vendedor y anota sus pedidos en su enlace:</strong> el nombre de cada cliente, su celular y qué es el paquete. Se guardan hasta que nos trae el paquete y, si no lo trae, se borran a los 30 días. Al anotarlos, usted confirma que su cliente está de acuerdo en que le avisemos por WhatsApp. En su enlace también ve el nombre y el celular de los clientes a quienes ya les envió con nosotros, para volver a elegirlos: por eso, no comparta su enlace.</li>
        </ul>

        <h2>3. Para qué los usamos</h2>
        <ul>
            <li>Registrar, guardar y entregar cada paquete a la persona correcta.</li>
            <li>Avisar al destinatario que tiene un paquete y enviar comprobantes al remitente.</li>
            <li>Coordinar entregas a domicilio y mostrarle, en el seguimiento de este sitio, el estado de su paquete y por dónde va mientras se lo llevamos.</li>
            <li>Llevar el registro de cobros y cumplir obligaciones contables y tributarias.</li>
            <li>Atender consultas y reclamos.</li>
        </ul>
        <p>No vendemos ni alquilamos sus datos, y no los usamos para enviarle publicidad.</p>

        <h2>4. Avisos por WhatsApp</h2>
        <p>
            Enviamos avisos sobre el estado de su paquete a través de WhatsApp. Si no desea recibirlos,
            puede responder con la opción <strong>«No deseo avisos»</strong> o escribirnos, y dejaremos de enviarle mensajes.
            En ese caso podrá seguir retirando su paquete en nuestra oficina con su código.
        </p>

        <h2>5. Con quién los compartimos</h2>
        <p>Solo con quienes nos ayudan a prestar el servicio, y únicamente lo necesario:</p>
        <ul>
            <li>WhatsApp (Meta) y nuestro proveedor de mensajería, para enviar los avisos.</li>
            <li>Nuestro proveedor de alojamiento web, donde funciona el sistema.</li>
            <li>El servicio que mide la distancia por las calles (openrouteservice): solo el punto en el mapa, sin su nombre ni su celular.</li>
            <li>Google Maps, para ubicar direcciones de entrega.</li>
            <li>OCR.space, un servicio que lee el texto de la foto de una etiqueta, cuando registramos un paquete con la cámara.</li>
            <li>Las autoridades, cuando la ley lo exija.</li>
        </ul>

        <h2>6. Cuánto tiempo los guardamos</h2>
        <p>
            Conservamos los datos mientras sean necesarios para el servicio y durante el tiempo que exijan
            nuestras obligaciones contables y tributarias. Después los eliminamos o los anonimizamos.
        </p>

        <h2>7. Cómo los protegemos</h2>
        <p>
            El acceso al sistema es solo para personal autorizado, con usuario y contraseña. La conexión al sitio
            está cifrada y hacemos copias de seguridad periódicas.
        </p>

        <h2>8. Sus derechos</h2>
        <p>
            Puede pedirnos ver, corregir o eliminar sus datos, o dejar de recibir avisos. Para hacerlo, escríbanos por
            WhatsApp al <a class="enlace" href="https://wa.me/{{ $s['whatsapp'] }}">+{{ $s['whatsapp'] }}</a>
            o acérquese a nuestra oficina. Algunos datos los debemos conservar por obligaciones legales.
        </p>

        <h2>9. Cambios a esta política</h2>
        <p>Si cambiamos esta política, publicaremos la nueva versión en esta página con su fecha de actualización.</p>

        <h2>10. Contacto</h2>
        <p>
            {{ $s['nombre'] }} · {{ $s['direccion'] }}, Cochabamba<br>
            WhatsApp: {{ implode(' · ', $s['telefonos']) }}<br>
            {{ $s['horario'] }}
        </p>
    </div>
</section>
@endsection