<?php

namespace App\Filament\Pages;

use App\Filament\Busqueda\BusquedaGeneral;
use App\Filament\Resources\IncidenciaResource;
use App\Filament\Resources\PackageResource;
use App\Models\Calificacion;
use App\Models\Incidencia;
use App\Models\Movimiento;
use App\Models\Package;
use App\Filament\Resources\WhatsappBajaResource;
use App\Models\WhatsappBaja;
use App\Support\DireccionAnterior;
use App\Support\Domicilio;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/**
 * La ficha de un cliente (3 de diciembre, a pedido de Franz): todo lo de un destinatario, por su celular. Se abre desde
 * el buscador de arriba (App\Filament\Busqueda\BusquedaGeneral) y desde el celular en el detalle del paquete. Para
 * administradores y caja (Permisos::REGISTRAR). Solo lee datos.
 */
class FichaCliente extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-user';

    protected static ?string $title = 'Ficha del cliente';

    protected static ?string $slug = 'clientes/ficha';

    protected static string $view = 'filament.pages.ficha-cliente';

    protected static bool $shouldRegisterNavigation = false;

    /** El celular, solo con dígitos («59170012345»), o como se haya escrito. */
    #[Url(as: 'tel')]
    public string $tel = '';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    /** La dirección de la ficha de quien tiene ese celular, o null si no es un celular. */
    public static function urlDe(?string $telefono): ?string
    {
        $digitos = (string) preg_replace('/\D+/', '', (string) $telefono);

        return $digitos !== '' ? static::getUrl(['tel' => $digitos]) : null;
    }

    /** El celular en E.164 (+591…), o null. */
    private function telefono(): ?string
    {
        $crudo = trim($this->tel);

        if ($crudo === '') {
            return null;
        }

        return Telefono::normalizar(str_starts_with($crudo, '+') ? $crudo : (strlen((string) preg_replace('/\D+/', '', $crudo)) > 8 ? '+' . preg_replace('/\D+/', '', $crudo) : $crudo));
    }

    /** @return Collection<int, Package> */
    private function paquetes(?string $telefono): Collection
    {
        if ($telefono === null) {
            return collect();
        }

        return Package::query()
            ->whereIn('destinatario_telefono', [$telefono, ltrim($telefono, '+')])
            ->latest('id')
            ->limit(300)
            ->get();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        $telefono = $this->telefono();
        $paquetes = $this->paquetes($telefono);
        $codigos = $paquetes->pluck('codigo')->filter()->values();
        $ultimoDomicilio = $paquetes->first(fn (Package $p): bool => $p->domicilio_lat !== null && DireccionAnterior::referencia((string) $p->domicilio_direccion) !== null);

        // Lo que pagó: lo de la caja con sus paquetes (almacenaje y domicilios, con las devoluciones ya restadas), sin lo
        // que pagó el remitente al dejarlos
        $pagado = $codigos->isEmpty() ? 0.0
            : (float) Movimiento::query()->whereIn('codigo', $codigos)->sum('monto') - (float) $paquetes->sum(fn (Package $p): float => (float) ($p->remitente_pago ?? 0));

        return [
            'telefono' => $telefono,
            'celular' => $telefono ? Telefono::corto($telefono) : $this->tel,
            'nombre' => (string) ($paquetes->first()?->destinatario_nombre ?? ''),
            'nombres' => $paquetes->pluck('destinatario_nombre')->filter()->unique()->values(),
            'paquetes' => $paquetes->take(50)->map(fn (Package $p): array => [
                'codigo' => $p->codigo,
                'talon' => '#' . str_pad((string) $p->id, 4, '0', STR_PAD_LEFT),
                'fecha' => Domicilio::fechaLegible($p->created_at) . ($p->created_at->year !== now()->year ? ' de ' . $p->created_at->year : ''),
                'remitente' => (string) $p->remitente_nombre,
                'estado' => BusquedaGeneral::estado($p),
                'casillero' => $p->estado === 'pendiente' ? (string) $p->ubicacion : '',
                'url' => PackageResource::getUrl('index', ['tableSearch' => $p->codigo]),
            ])->all(),
            'total' => $paquetes->count(),
            'enOficina' => $paquetes->where('estado', 'pendiente')->filter(fn (Package $p): bool => ! $p->domicilio)->count(),
            'aDomicilio' => $paquetes->filter(fn (Package $p): bool => (bool) $p->domicilio)->count(),
            'entregados' => $paquetes->where('estado', 'entregado')->count(),
            'pagado' => max(0, $pagado),
            'direccion' => $ultimoDomicilio ? [
                'referencia' => DireccionAnterior::referencia((string) $ultimoDomicilio->domicilio_direccion),
                'codigo' => $ultimoDomicilio->codigo,
                'mapa' => 'https://www.google.com/maps/search/?api=1&query=' . $ultimoDomicilio->domicilio_lat . ',' . $ultimoDomicilio->domicilio_lng,
            ] : null,
            'incidencias' => $codigos->isEmpty() ? collect() : Incidencia::query()->whereIn('codigo', $codigos)->latest('id')->limit(10)->get(),
            'calificaciones' => $codigos->isEmpty() ? collect() : Calificacion::query()->whereIn('codigo', $codigos)->latest('id')->limit(10)->get(),
            'baja' => $telefono !== null && WhatsappBaja::query()->where('telefono', WhatsappBaja::normalizar($telefono))->exists(),
            // Donde se le quita (solo administradores)
            'bajaUrl' => WhatsappBajaResource::canViewAny() ? WhatsappBajaResource::getUrl('index', ['tableSearch' => WhatsappBaja::normalizar($telefono)]) : null,
            'conversacion' => $telefono !== null && Permisos::puede(Permisos::CONVERSACIONES)
                ? Conversaciones::getUrl(['tel' => ltrim($telefono, '+')])
                : null,
            'whatsapp' => $telefono !== null ? 'https://wa.me/' . Telefono::paraWhatsapp($telefono) : null,
            'incidenciaUrl' => IncidenciaResource::getUrl('index'),
        ];
    }
}
