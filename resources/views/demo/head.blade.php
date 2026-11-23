{{-- La demo (App\Support\Demo): sus estilos y lo que muestra en la pantalla en vez de abrir WhatsApp o llamar.
     Va en el panel (también en el inicio de sesión) y en el sitio, solo con DEMO=true. --}}
@php($v = fn (string $archivo) => asset($archivo) . '?v=' . (@filemtime(public_path($archivo)) ?: 1))
<meta name="robots" content="noindex, nofollow">
<link rel="stylesheet" href="{{ $v('css/demo.css') }}">
<script src="{{ $v('js/demo.js') }}" defer></script>
