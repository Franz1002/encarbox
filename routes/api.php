<?php

use App\Http\Controllers\ImpresionController;
use App\Http\Controllers\TiendaApiController;
use Illuminate\Support\Facades\Route;

// Impresión con el sistema en el hosting. La PC de la oficina (`php artisan impresion:atender`)
// pide los tickets en espera y avisa el resultado. Se identifica con la clave IMPRESION_TOKEN.
// Son POST para que ninguna caché del camino guarde la respuesta.
Route::prefix('impresion')->middleware('throttle:120,1')->group(function () {
    Route::post('pendientes', [ImpresionController::class, 'pendientes'])->name('impresion.pendientes');
    Route::post('{impresion}/resultado', [ImpresionController::class, 'resultado'])
        ->whereNumber('impresion')
        ->name('impresion.resultado');
    // La lista para trabajar sin internet (App\Services\Contingencia), que la PC guarda cada 5 minutos
    Route::post('contingencia', [ImpresionController::class, 'contingencia'])->name('impresion.contingencia');
});

// La tienda en línea (sistema aparte; mira "Tienda en línea") trae de aquí a sus vendedoras y, desde la etapa 3, manda sus
// pedidos confirmados como pedidos por traer. Se identifica con la clave TIENDA_TOKEN. De los vendedores lee solo el
// nombre, el celular y el logo: nunca el enlace ni sus paquetes. POST, como las de arriba, para que ninguna caché del
// camino guarde la respuesta.
Route::prefix('tienda')->middleware('throttle:60,1')->group(function () {
    Route::post('vendedores/buscar', [TiendaApiController::class, 'buscar'])->name('tienda.vendedores.buscar');
    Route::post('vendedores', [TiendaApiController::class, 'vendedores'])->name('tienda.vendedores');
    Route::post('vendedores/{vendedor}/logo', [TiendaApiController::class, 'logo'])
        ->whereNumber('vendedor')
        ->name('tienda.vendedores.logo');
    Route::post('pedidos', [TiendaApiController::class, 'pedido'])->name('tienda.pedidos');
    Route::post('pedidos/quitar', [TiendaApiController::class, 'quitarPedido'])->name('tienda.pedidos.quitar');
    Route::post('pedidos/estado', [TiendaApiController::class, 'estadosPedidos'])->name('tienda.pedidos.estado');
});
