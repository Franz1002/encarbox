{{-- La demo: arriba de todas las pantallas del panel, para que nadie la confunda con el sistema de verdad --}}
@php($simular = filament()->auth()->check() && \App\Filament\Pages\SimularCliente::canAccess())
<div class="eb-demo-franja" role="note">
    <span><strong>Demo</strong> con datos inventados: nada le llega a clientes de verdad.</span>
    @if ($simular)
        <a href="{{ \App\Filament\Pages\SimularCliente::getUrl() }}">Hacer de cliente</a>
    @endif
</div>
