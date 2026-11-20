{{-- El logo de Encarbox: el cubo verde en su cuadrito azul (el ícono de la app, el mismo de la pestaña y del sitio) y el
     nombre. Sale arriba del menú y en el inicio de sesión. El tamaño y el color del nombre están en .eb-logo (theme.css) --}}
<div class="eb-logo">
    <img src="{{ asset('img/pwa/icono-192.png') . '?v=' . (@filemtime(public_path('img/pwa/icono-192.png')) ?: 1) }}" alt="" width="32" height="32">
    <span>Encarbox</span>
</div>
