{{-- El respaldo de cada noche falló o dejó de correr (App\Services\EstadoRespaldo). Solo para el superusuario,
     arriba de todas las pantallas, con el mismo aviso grande que los mensajes que no llegaron (css/avisos-panel.css).
     Se va solo cuando hay un respaldo bueno. --}}
<section class="eb-aviso-grande eb-aviso-respaldo" role="alert">
    <div class="eb-aviso-grande__titulo">
        <x-filament::icon icon="heroicon-s-exclamation-triangle" class="eb-aviso-grande__icono" />
        <span>{{ $aviso['titulo'] }}</span>
    </div>

    <ul class="eb-aviso-grande__lista">
        <li class="eb-aviso-grande__fila">
            <div class="eb-aviso-grande__datos">
                @foreach ($aviso['lineas'] as $linea)
                    <span>{{ $linea }}</span>
                @endforeach
            </div>
        </li>
    </ul>
</section>
