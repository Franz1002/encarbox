<?php

use App\Http\Controllers\ImpresionController;
use Illuminate\Support\Facades\Route;

// Impresión con el sistema en el hosting. La PC de la oficina (`php artisan impresion:atender`)
// pide los tickets en espera y avisa el resultado. Se identifica con la clave IMPRESION_TOKEN.
// Son POST para que ninguna caché del camino guarde la respuesta.
Route::prefix('impresion')->middleware('throttle:120,1')->group(function () {
    Route::post('pendientes', [ImpresionController::class, 'pendientes'])->name('impresion.pendientes');
    Route::post('{impresion}/resultado', [ImpresionController::class, 'resultado'])
        ->whereNumber('impresion')
        ->name('impresion.resultado');
});
