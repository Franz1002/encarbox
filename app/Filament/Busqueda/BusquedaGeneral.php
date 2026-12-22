<?php

namespace App\Filament\Busqueda;

use App\Filament\Pages\FichaCliente;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\VendedorResource;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\SeguimientoPaquete;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\GlobalSearch\Contracts\GlobalSearchProvider;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El buscador de arriba, en todas las pantallas del panel (3 de diciembre, a pedido de Franz): paquetes, clientes y
 * vendedores, para administradores y caja (Permisos::REGISTRAR; el repartidor no lo ve). Lo que se escribe puede ser:
 *
 * - el número de paquete, como se escriba («k3a7uv», «ENB-K3A7UV»), o el del talón («#1024» o «1024»);
 * - un nombre (o parte), del destinatario o del vendedor;
 * - un celular (desde 4 dígitos, como se escriba: «7001 2345», «+591…»).
 *
 * Un paquete abre Paquetes buscando su número; un cliente, su ficha (FichaCliente); un vendedor, Vendedores buscándolo.
 */
class BusquedaGeneral implements GlobalSearchProvider
{
    private const POR_GRUPO = 6;

    public function getResults(string $query): ?GlobalSearchResults
    {
        $resultados = GlobalSearchResults::make();
        $texto = trim($query);

        if (! Permisos::puede(Permisos::REGISTRAR) || mb_strlen($texto) < 2) {
            return $resultados;
        }

        $digitos = (string) preg_replace('/\D+/', '', $texto);
        $nombre = preg_match('/\p{L}{2,}/u', $texto) === 1 ? $texto : null;

        if (($paquetes = $this->paquetes($texto, $digitos, $nombre)) !== []) {
            $resultados->category('Paquetes', $paquetes);
        }

        if (($clientes = $this->clientes($digitos, $nombre)) !== []) {
            $resultados->category('Clientes', $clientes);
        }

        if (($vendedores = $this->vendedores($digitos, $nombre)) !== []) {
            $resultados->category('Vendedores', $vendedores);
        }

        return $resultados;
    }

    /** @return list<GlobalSearchResult> */
    private function paquetes(string $texto, string $digitos, ?string $nombre): array
    {
        $codigo = SeguimientoPaquete::codigo($texto);
        $talon = preg_match('/^#?\s*(\d{1,7})$/', $texto, $m) === 1 ? (int) $m[1] : null;

        if ($codigo === null && $talon === null && $nombre === null && strlen($digitos) < 4) {
            return [];
        }

        return Package::query()
            ->where(function (Builder $q) use ($codigo, $talon, $nombre, $digitos, $texto): void {
                if ($codigo !== null) {
                    $q->orWhere('codigo', $codigo);
                } elseif (preg_match('/^[A-Za-z0-9-]{3,12}$/', $texto) === 1 && preg_match('/\p{L}/u', $texto) === 1) {
                    // Parte del número («K3A7»)
                    $q->orWhere('codigo', 'like', '%' . mb_strtoupper($texto) . '%');
                }

                if ($talon !== null) {
                    $q->orWhere('id', $talon);
                }

                if ($nombre !== null) {
                    $q->orWhere('destinatario_nombre', 'like', '%' . $nombre . '%');
                }

                if (strlen($digitos) >= 4) {
                    $q->orWhere('destinatario_telefono', 'like', '%' . $digitos . '%');
                }
            })
            ->latest('id')
            ->limit(self::POR_GRUPO)
            ->get(['id', 'codigo', 'destinatario_nombre', 'destinatario_telefono', 'estado', 'domicilio', 'domicilio_estado', 'ubicacion', 'created_at', 'sucursal_id'])
            ->map(fn (Package $p): GlobalSearchResult => new GlobalSearchResult(
                title: $p->codigo . ' · ' . $p->destinatario_nombre,
                url: PackageResource::getUrl('index', ['tableSearch' => $p->codigo]),
                details: array_filter([
                    'Estado' => self::estado($p),
                    'Talón' => '#' . str_pad((string) $p->id, 4, '0', STR_PAD_LEFT),
                    'Casillero' => $p->estado === 'pendiente' && filled($p->ubicacion) ? (string) $p->ubicacion : null,
                ]),
            ))
            ->all();
    }

    /** @return list<GlobalSearchResult> */
    private function clientes(string $digitos, ?string $nombre): array
    {
        if ($nombre === null && strlen($digitos) < 4) {
            return [];
        }

        return Package::query()
            ->select('destinatario_telefono', DB::raw('max(id) as ultimo'), DB::raw('count(*) as cuantos'))
            ->whereNotNull('destinatario_telefono')
            ->where(function (Builder $q) use ($nombre, $digitos): void {
                if ($nombre !== null) {
                    $q->orWhere('destinatario_nombre', 'like', '%' . $nombre . '%');
                }

                if (strlen($digitos) >= 4) {
                    $q->orWhere('destinatario_telefono', 'like', '%' . $digitos . '%');
                }
            })
            ->groupBy('destinatario_telefono')
            ->orderByDesc('ultimo')
            ->limit(self::POR_GRUPO)
            ->get()
            ->map(function ($fila): ?GlobalSearchResult {
                $tel = (string) preg_replace('/\D+/', '', (string) $fila->destinatario_telefono);

                if ($tel === '') {
                    return null;
                }

                $nombre = (string) Package::query()->whereKey($fila->ultimo)->value('destinatario_nombre');

                return new GlobalSearchResult(
                    title: $nombre !== '' ? $nombre : Telefono::corto($fila->destinatario_telefono),
                    url: FichaCliente::getUrl(['tel' => $tel]),
                    details: [
                        'Celular' => Telefono::corto($fila->destinatario_telefono),
                        'Paquetes' => (string) $fila->cuantos,
                    ],
                );
            })
            ->filter()
            ->values()
            ->all();
    }

    /** @return list<GlobalSearchResult> */
    private function vendedores(string $digitos, ?string $nombre): array
    {
        if ($nombre === null && strlen($digitos) < 4) {
            return [];
        }

        return Vendedor::query()
            ->where(function (Builder $q) use ($nombre, $digitos): void {
                if ($nombre !== null) {
                    $q->orWhere('nombre', 'like', '%' . $nombre . '%');
                }

                if (strlen($digitos) >= 4) {
                    $q->orWhere('telefono', 'like', '%' . $digitos . '%');
                }
            })
            ->orderBy('nombre')
            ->limit(self::POR_GRUPO)
            ->get(['id', 'nombre', 'telefono'])
            ->map(fn (Vendedor $v): GlobalSearchResult => new GlobalSearchResult(
                title: (string) $v->nombre,
                url: VendedorResource::getUrl('index', ['tableSearch' => $v->nombre]),
                details: ['Celular' => Telefono::corto($v->telefono)],
            ))
            ->all();
    }

    /** El estado en palabras del personal: «En la oficina», «A domicilio: Por cobrar», «Entregado»… */
    public static function estado(Package $p): string
    {
        return match (true) {
            $p->estado === 'entregado' => $p->domicilio ? 'Entregado a domicilio' : 'Entregado',
            $p->estado === 'devuelto' => 'Devuelto al remitente',
            $p->estado === 'enviado' => \App\Services\EnvioAOtroLugar::etiqueta($p),
            $p->estado === 'abandonado' => 'Pasó el plazo de custodia',
            $p->enCamino() => \App\Services\Traslados::enCaminoA($p),
            (bool) $p->domicilio || filled($p->domicilio_estado) => 'A domicilio: ' . (\App\Support\EstadoDomicilio::ESTADOS[\App\Support\EstadoDomicilio::enMapa($p)][0] ?? 'Por cobrar'),
            default => 'En la oficina',
        };
    }
}
