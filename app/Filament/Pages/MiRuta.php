<?php

namespace App\Filament\Pages;

use App\Models\Package;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Renderless;

/**
 * Vista del repartidor: sus domicilios de hoy, el botón Salir a ruta
 * y el mapa a pantalla completa, parada por parada.
 * Usa los mismos datos que el Mapa de domicilios.
 */
class MiRuta extends MapaDomicilios
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'Mi ruta';

    protected static ?string $title = 'Mi ruta';

    protected static ?string $slug = 'mi-ruta';

    protected static ?int $navigationSort = -1;

    protected static string $view = 'filament.pages.mi-ruta';

    protected const DESDE = 'ruta';

    /**
     * Mis domicilios de hoy, con la ruta numerada.
     * Los "no estaba" de días anteriores son asunto de la oficina: aquí no se muestran.
     */
    #[Renderless]
    public function misDomicilios(): array
    {
        $mios = $this->cargar(now(self::ZONA_HORARIA)->toDateString(), (string) auth()->id());

        return array_values(array_filter($mios, fn (array $p) => $p['estado'] !== 'no_estaba' || $p['tocado_hoy']));
    }

    /** Pasa a "En ruta" mis domicilios por entregar (ya pagados) de hoy y los que quedaron de antes. */
    #[Renderless]
    public function salirARuta(): int
    {
        $hoy = now(self::ZONA_HORARIA)->toDateString();

        $cantidad = Package::query()
            ->where('domicilio', true)
            ->where('domicilio_repartidor_id', auth()->id())
            ->where('estado', '!=', 'entregado')
            ->where('domicilio_estado', 'programado')
            ->where(fn (Builder $q) => $q->whereDate('domicilio_fecha', '<=', $hoy)->orWhereNull('domicilio_fecha'))
            ->update(['domicilio_estado' => 'en_ruta']);

        Notification::make()
            ->title($cantidad === 1 ? 'Saliste a ruta con 1 paquete' : "Saliste a ruta con {$cantidad} paquetes")
            ->success()
            ->send();

        return $cantidad;
    }
}
