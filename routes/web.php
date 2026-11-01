<?php

use Illuminate\Support\Facades\Route;
use App\Models\Package;


Route::get('/ticket/{package}', function (Package $package) {
    return $package->generarTicketPdf()->stream();
})->name('ticket.show');


use App\Models\WhatsappConversation;
use Illuminate\Http\Request;

Route::post('/webhook/whatsapp-conversacion', function (Request $request) {
    $telefono = preg_replace('/\D/', '', $request->input('telefono'));

    if (!$telefono) {
        return response()->json(['ok' => false], 422);
    }

    WhatsappConversation::updateOrCreate(
        ['telefono' => $telefono],
        ['fecha_ultimo_mensaje' => now()]
    );

    return response()->json(['ok' => true]);
})->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);

Route::get('/ticket/{package}', function (Package $package) {
    return $package->generarTicketPdf()->stream();
})->middleware('auth')->name('ticket.show');