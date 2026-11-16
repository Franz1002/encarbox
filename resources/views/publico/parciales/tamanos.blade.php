{{-- Los tres tamaños del tarifario, con una caja dibujada a escala. Sale de config('encarbox.sitio.tarifas') --}}
<ul class="tamanos">
    @foreach (config('encarbox.sitio.tarifas') as $i => $t)
        <li class="tamano tamano--{{ $i + 1 }}" data-aparece>
            <span class="tamano__caja" aria-hidden="true"></span>
            <span class="tamano__precio">Bs {{ $t['bs'] }}</span>
            <strong>{{ $t['nombre'] }}</strong>
            <span class="tamano__detalle">{{ $t['detalle'] }}</span>
        </li>
    @endforeach
</ul>
