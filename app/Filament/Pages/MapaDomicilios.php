<?php

namespace App\Filament\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\User;
use App\Services\TarifaDomicilio;
use App\Support\EstadoDomicilio;
use App\Support\Ruta;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Renderless;

class MapaDomicilios extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $navigationGroup = 'Domicilios';

    protected static ?string $navigationLabel = 'Mapa de domicilios';

    protected static ?string $title = 'Mapa de domicilios';

    protected static ?string $slug = 'mapa-domicilios';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.pages.mapa-domicilios';

    protected const ZONA_HORARIA = 'America/La_Paz';

    /** Estados que entran en la ruta del repartidor. */
    protected const EN_RUTA = ['en_ruta', 'programado'];

    /** Página a la que vuelve la entrega: "mapa" aquí, "ruta" en Mi ruta. */
    protected const DESDE = 'mapa';

    protected function getViewData(): array
    {
        $activos = User::query()->where('activo', true)->orderBy('name')->pluck('name', 'id');

        return [
            // Para el filtro: los demás usuarios (el propio aparece como "Mis entregas")
            'repartidores' => $activos->except(auth()->id()),
            'config' => [
                'datos' => asset('mapa/cochabamba.json'),
                'oficina' => config('encarbox.oficina'),
                'estados' => EstadoDomicilio::paraMapa(),
                'zonas' => TarifaDomicilio::config(),
                // Para asignar: todos los usuarios activos
                'repartidores' => $activos->map(fn ($nombre, $id) => ['id' => (int) $id, 'nombre' => $nombre])->values()->all(),
            ],
        ];
    }

    /**
     * Domicilios de un día, más los que aún no tienen fecha si el día es hoy o después.
     * Los que hay que entregar y tienen ubicación llevan su número de parada en la ruta sugerida.
     */
    #[Renderless]
    public function cargar(string $fecha, ?string $repartidor = null): array
    {
        $fecha = $this->fechaValida($fecha);
        $hoy = now(self::ZONA_HORARIA)->toDateString();

        $paquetes = Package::query()
            ->with('repartidor:id,name')
            ->where('domicilio', true)
            ->where(function (Builder $q) use ($fecha, $hoy) {
                $q->whereDate('domicilio_fecha', $fecha)
                    ->orWhere(fn (Builder $q) => $q->whereNull('domicilio_fecha')->whereDate('fecha_entrega', $fecha));

                if ($fecha >= $hoy) {
                    $q->orWhere(fn (Builder $q) => $q->whereNull('domicilio_fecha')->where('estado', '!=', 'entregado'));
                }
            })
            ->when($repartidor === 'sin', fn (Builder $q) => $q->whereNull('domicilio_repartidor_id'))
            ->when(ctype_digit((string) $repartidor), fn (Builder $q) => $q->where('domicilio_repartidor_id', (int) $repartidor))
            ->limit(300)
            ->get()
            ->map(fn (Package $p) => $this->datosPaquete($p));

        $paradas = $paquetes
            ->filter(fn (array $p) => in_array($p['estado'], self::EN_RUTA, true) && $p['lat'] !== null)
            ->map(fn (array $p) => [$p['lat'], $p['lng']])
            ->all();
        $oficina = config('encarbox.oficina');
        $posicion = array_flip(Ruta::ordenar($paradas, $oficina['lat'], $oficina['lng']));

        return $paquetes
            ->map(fn (array $p, $clave) => $p + ['parada' => isset($posicion[$clave]) ? $posicion[$clave] + 1 : null])
            ->sortBy([
                fn (array $a, array $b) => ($a['parada'] ?? PHP_INT_MAX) <=> ($b['parada'] ?? PHP_INT_MAX),
                ['orden', 'asc'],
                ['km', 'asc'],
            ])
            ->values()
            ->all();
    }

    /** Guarda la ubicación que se marcó en el mapa para un domicilio. */
    #[Renderless]
    public function ubicar(int $id, float $lat, float $lng): bool
    {
        $enCochabamba = $lat > -18.0 && $lat < -16.9 && $lng > -66.7 && $lng < -65.6;
        $paquete = Package::query()->where('domicilio', true)->find($id);

        if (! $enCochabamba || ! $paquete) {
            Notification::make()->title('No se pudo guardar la ubicación')->danger()->send();

            return false;
        }

        $paquete->update([
            'domicilio_lat' => round($lat, 7),
            'domicilio_lng' => round($lng, 7),
        ]);

        Notification::make()
            ->title('Ubicación guardada')
            ->body($paquete->codigo . ' · ' . $paquete->destinatario_nombre)
            ->success()
            ->send();

        return true;
    }

    /** El cliente no estaba: no hay segundo intento, el paquete vuelve a la oficina. */
    #[Renderless]
    public function noEstaba(int $id): bool
    {
        $paquete = Package::query()
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->find($id);

        if (! $paquete) {
            Notification::make()->title('Ese paquete ya no está pendiente')->warning()->send();

            return false;
        }

        $paquete->update(['domicilio_estado' => 'no_estaba']);

        logger()->info('Domicilio: el cliente no estaba', ['paquete' => $paquete->id, 'usuario' => auth()->id()]);

        Notification::make()
            ->title('Marcado: no estaba')
            ->body($paquete->codigo . ' vuelve a la oficina.')
            ->warning()
            ->send();

        return true;
    }

    /** Asigna un repartidor a un domicilio pendiente, o se lo quita si llega vacío. */
    #[Renderless]
    public function asignar(int $id, ?int $repartidorId = null): bool
    {
        $paquete = Package::query()
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->find($id);

        if (! $paquete) {
            Notification::make()->title('Ese paquete ya no está pendiente')->warning()->send();

            return false;
        }

        $repartidor = $repartidorId ? User::query()->where('activo', true)->find($repartidorId) : null;

        if ($repartidorId && ! $repartidor) {
            Notification::make()->title('Ese usuario no está activo')->danger()->send();

            return false;
        }

        // Ya lo tenía esa persona (o ya estaba sin repartidor): no hay nada que cambiar
        if ((int) $paquete->domicilio_repartidor_id === (int) $repartidor?->id) {
            return true;
        }

        $datos = [
            'domicilio_repartidor_id' => $repartidor?->id,
            'domicilio_repartidor' => $repartidor?->name,
        ];

        // Si el repartidor anterior ya había salido a ruta, el nuevo todavía no salió
        if ($paquete->domicilio_estado === 'en_ruta') {
            $datos['domicilio_estado'] = 'programado';
        }

        $paquete->update($datos);

        Notification::make()
            ->title($repartidor ? 'Asignado a ' . $repartidor->name : 'Quedó sin repartidor')
            ->body($paquete->codigo . ' · ' . $paquete->destinatario_nombre)
            ->success()
            ->send();

        return true;
    }

    /** Asigna un repartidor a varios domicilios por entregar que todavía no tienen. */
    #[Renderless]
    public function asignarVarios(array $ids, int $repartidorId): int
    {
        $repartidor = User::query()->where('activo', true)->find($repartidorId);
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 300);

        if (! $repartidor || $ids === []) {
            Notification::make()->title('No se pudo asignar')->danger()->send();

            return 0;
        }

        $cantidad = Package::query()
            ->whereKey($ids)
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->whereNull('domicilio_repartidor_id')
            ->where(fn (Builder $q) => $q->where('domicilio_estado', 'programado')->orWhereNull('domicilio_estado')->orWhere('domicilio_estado', ''))
            ->update([
                'domicilio_repartidor_id' => $repartidor->id,
                'domicilio_repartidor' => $repartidor->name,
            ]);

        Notification::make()
            ->title($cantidad === 1 ? '1 paquete asignado a ' . $repartidor->name : "{$cantidad} paquetes asignados a {$repartidor->name}")
            ->success()
            ->send();

        return $cantidad;
    }

    private function datosPaquete(Package $p): array
    {
        $estado = EstadoDomicilio::de($p);
        $ubicado = $p->domicilio_lat !== null && $p->domicilio_lng !== null;
        $sugerencia = $ubicado ? TarifaDomicilio::sugerir((float) $p->domicilio_lat, (float) $p->domicilio_lng) : null;
        $pendiente = $p->estado !== 'entregado';

        $digitos = preg_replace('/\D+/', '', (string) $p->destinatario_telefono);
        if (strlen($digitos) === 8) {
            $digitos = '591' . $digitos;
        }

        return [
            'id' => $p->id,
            'codigo' => $p->codigo,
            'nombre' => $p->destinatario_nombre,
            'telefono' => strlen($digitos) === 11 && str_starts_with($digitos, '591') ? substr($digitos, 3) : $p->destinatario_telefono,
            'llamar' => $digitos !== '' ? 'tel:+' . $digitos : null,
            'whatsapp' => $digitos !== '' ? 'https://wa.me/' . $digitos : null,
            'direccion' => $p->domicilio_direccion,
            'lat' => $ubicado ? (float) $p->domicilio_lat : null,
            'lng' => $ubicado ? (float) $p->domicilio_lng : null,
            'km' => $sugerencia['km'] ?? null,
            'monto' => $p->domicilio_monto !== null ? (float) $p->domicilio_monto : null,
            'sugerido' => $sugerencia['precio'] ?? null,
            'estado' => $estado,
            'orden' => EstadoDomicilio::orden($estado),
            'sin_fecha' => $p->domicilio_fecha === null,
            'repartidor' => $p->repartidor?->name ?? $p->domicilio_repartidor,
            'repartidor_id' => $p->domicilio_repartidor_id !== null ? (int) $p->domicilio_repartidor_id : null,
            'entregado' => $p->fecha_entrega?->copy()->setTimezone(self::ZONA_HORARIA)->format('H:i'),
            'llegar' => $ubicado ? 'https://www.google.com/maps/dir/?api=1&destination=' . $p->domicilio_lat . ',' . $p->domicilio_lng : null,
            'entregar' => $pendiente ? EntregaPaquete::getUrl(['paquete' => $p->id, 'desde' => static::DESDE]) : null,
            'no_estaba' => $pendiente && in_array($estado, self::EN_RUTA, true),
            'asignar' => $pendiente,
            'ver' => $this->urlPaquete($p),
        ];
    }

    private function urlPaquete(Package $p): ?string
    {
        foreach (['view', 'edit'] as $pagina) {
            if (PackageResource::hasPage($pagina)) {
                return PackageResource::getUrl($pagina, ['record' => $p]);
            }
        }

        return null;
    }

    private function fechaValida(string $fecha): string
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $fecha)->toDateString();
        } catch (\Throwable) {
            return now(self::ZONA_HORARIA)->toDateString();
        }
    }
}