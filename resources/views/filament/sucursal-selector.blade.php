{{--
    Arriba, al lado del buscador (V4, parte 4b, 21 de diciembre): el administrador general elige qué sucursal mirar
    (SucursalVistaController), y los demás ven el nombre de la suya. Solo aparece con más de una sucursal activa
    (AdminPanelProvider, App\Services\Sucursales::hayVarias). Al elegir se manda solo; sin JavaScript, con «Ver».
--}}
@if ($general)
    <form method="POST" action="{{ route('filament.admin.sucursal.vista') }}" class="flex items-center gap-2" x-data>
        @csrf
        <label for="eb-sucursal-vista" class="sr-only">Sucursal que ves</label>
        {{-- Con un ancho mínimo: en el celular la caja se achicaba y cortaba el nombre («Toda…») --}}
        <x-filament::input.wrapper class="eb-sucursal-selector shrink-0" style="min-width: 9.5rem">
            <x-filament::input.select id="eb-sucursal-vista" name="sucursal" x-on:change="$el.form.submit()">
                <option value="todas" @selected($elegida === null)>Todas</option>
                @foreach ($activas as $id => $nombre)
                    <option value="{{ $id }}" @selected($elegida === $id)>{{ $nombre }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <noscript><x-filament::button type="submit" size="sm" color="gray">Ver</x-filament::button></noscript>
    </form>
@elseif (filled($suya))
    <x-filament::badge color="gray" icon="heroicon-m-building-office-2">{{ $suya }}</x-filament::badge>
@endif
