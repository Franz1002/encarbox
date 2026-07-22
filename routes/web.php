<?php

use Illuminate\Support\Facades\Route;
use App\Models\Package;

Route::get('/ticket/{package}', function (Package $package) {
    return $package->generarTicketPdf()->stream();
})->name('ticket.show');
