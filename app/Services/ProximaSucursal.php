<?php

namespace App\Services;

use App\Models\Sucursal;
use Illuminate\Database\QueryException;

/**
 * «Quillacollo, muy pronto» en el sitio (22 de diciembre, a pedido de Franz): las tiendas de allá dejan su celular antes
 * de que abra, para empezar con clientes esperando. No dice la dirección ni una fecha: todavía no están.
 *
 * El nombre sale de config/encarbox.php ('sitio.proxima_sucursal'). El aviso y la página se apagan solos cuando esa
 * sucursal se activa en Administración → Sucursales (o dejando el nombre vacío). Quien se anota llega a Vendedores →
 * Solicitudes (App\Services\SolicitudesVendedor::anotarEnEspera).
 */
final class ProximaSucursal
{
    /** La sucursal que está por abrir, o null si no hay ninguna (o ya abrió). */
    public static function cual(): ?Sucursal
    {
        $nombre = (string) config('encarbox.sitio.proxima_sucursal');

        if ($nombre === '') {
            return null;
        }

        try {
            return Sucursal::query()->where('nombre', $nombre)->where('activa', false)->first();
        } catch (QueryException) {
            // Sin la tabla (antes de la primera migración) el sitio abre igual, sin el aviso
            return null;
        }
    }
}
