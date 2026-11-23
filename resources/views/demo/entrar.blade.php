{{-- La demo: en el inicio de sesión, un botón por rol que entra sin contraseña (IniciarSesion::entrarComo) --}}
<div class="eb-demo-entrar">
    <p class="eb-demo-entrar__titulo">Esta es la demo de Encarbox, con datos inventados. Entra como:</p>
    <div class="eb-demo-entrar__botones">
        @foreach (\App\Support\Demo::ROLES as $rol => $nombre)
            <x-filament::button
                wire:click="entrarComo('{{ $rol }}')"
                :color="$rol === 'admin' ? 'primary' : 'gray'"
                class="w-full"
            >
                {{ $nombre }}
            </x-filament::button>
        @endforeach
    </div>
    <p class="eb-demo-entrar__ayuda">Cada uno ve lo que le toca a ese rol en la oficina. No hace falta contraseña.</p>
</div>
