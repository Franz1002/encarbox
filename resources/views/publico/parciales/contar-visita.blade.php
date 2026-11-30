{{-- El contador de visitas (App\Services\VisitasSitio): lo agrega ContarVisitas al final de cada página que se cuenta. La ficha va cifrada: la página y de dónde llegó --}}
<script src="{{ asset('js/visitas-sitio.js') }}?v={{ filemtime(public_path('js/visitas-sitio.js')) }}" data-url="{{ route('visita', [], false) }}" data-ficha="{{ $ficha }}" defer></script>
