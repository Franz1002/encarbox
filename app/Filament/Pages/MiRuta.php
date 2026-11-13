<?php

namespace App\Filament\Pages;

use App\Models\Package;
use App\Support\EstadoDomicilio;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Renderless;

/**
 * Vista del repartidor: sus domicilios de hoy, el botón Salir a ruta
 * y el mapa a pantalla completa, parada por parada.
 * También puede mirar mañana u otro día, para prepararse y sacar su lista para firmar.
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

    /** El aviso de cobros por vencer va solo en "Mapa de domicilios": no es asunto de la ruta del repartidor. */
    public static function getNavigationBadge(): ?string
    {
        return null;
    }

    /**
     * Mis domicilios de un día (sin fecha, los de hoy), con la ruta numerada.
     * Otro día es solo para mirar: se sale a ruta y se entrega desde "Hoy".
     * Los "no estaba" de días anteriores son asunto de la oficina: aquí no se muestran.
     */
    #[Renderless]
    public function misDomicilios(?string $fecha = null): array
    {
        // cargar() revisa la fecha: si llega mal escrita, usa la de hoy
        $mios = $this->cargar($fecha ?? now(self::ZONA_HORARIA)->toDateString(), (string) auth()->id());

        return array_values(array_filter($mios, fn (array $p) => $p['estado'] !== 'no_estaba' || $p['tocado_hoy']));
    }

    /**
     * Cuántos domicilios ya pagados tengo para un día que todavía no llegó. Va en el botón
     * "Mañana": así se ve que hay algo que preparar sin tener que entrar a mirar.
     * Cuenta lo mismo que muestra la lista de ese día (los que no tienen fecha también salen ahí).
     */
    #[Renderless]
    public function cuantosTengo(string $fecha): int
    {
        $fecha = $this->fechaValida($fecha);

        return Package::query()
            ->where('domicilio', true)
            ->where('domicilio_repartidor_id', auth()->id())
            ->where('estado', '!=', 'entregado')
            ->whereIn('domicilio_estado', EstadoDomicilio::EN_RUTA)
            ->where(fn (Builder $q) => $q->whereDate('domicilio_fecha', $fecha)->orWhereNull('domicilio_fecha'))
            ->count();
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
