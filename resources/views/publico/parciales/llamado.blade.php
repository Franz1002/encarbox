{{-- La franja del final de cada página: una frase y el botón de WhatsApp. $frase, $texto, $mensaje, $boton --}}
@php $s = config('encarbox.sitio'); @endphp
<section class="llamado">
    <div class="contenedor llamado__fila">
        <div>
            <h2>{{ $frase }}</h2>
            <p>{{ $texto }}</p>
        </div>
        <a class="boton" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ rawurlencode($mensaje) }}" target="_blank" rel="noopener">
            @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
            {{ $boton ?? 'Escribir por WhatsApp' }}
        </a>
    </div>
</section>
