<?php

namespace App\Http\Controllers;

use App\Models\Vendedor;
use App\Services\CompraSegura;
use App\Support\Permisos;
use Illuminate\Http\Response;

/**
 * La imagen «Compra segura con Encarbox» (App\Services\CompraSegura), para bajarla desde Vendedores y subirla a los
 * estados de WhatsApp de la oficina: la de un vendedor, con su nombre y su logo, o sin vendedor, la de Encarbox.
 * La bajan quienes ven Vendedores (administradores y caja).
 */
class CompraSeguraController extends Controller
{
    public function __invoke(?int $vendedor = null): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $deQuien = $vendedor !== null ? Vendedor::query()->findOrFail($vendedor) : null;

        return response(CompraSegura::imagen($deQuien), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="' . CompraSegura::nombreArchivo($deQuien) . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
