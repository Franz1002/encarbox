<?php

use App\Models\Package;
use App\Support\Permisos;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SeguimientoController;
use App\Http\Controllers\VendedorController;
use App\Http\Controllers\WhatsappWebhookController;

// Sitio público
Route::view('/', 'publico.inicio')->name('inicio');
// Para los buscadores (BuscadoresController): qué no mirar y el mapa del sitio. Antes, robots.txt era un archivo fijo de
// public/; un archivo ahí taparía esta ruta (el servidor lo sirve primero)
Route::get('/robots.txt', [\App\Http\Controllers\BuscadoresController::class, 'robots'])->name('robots');
Route::get('/sitemap.xml', [\App\Http\Controllers\BuscadoresController::class, 'sitemap'])->name('sitemap');
// Las páginas del sitio público. Solo muestran información: no leen datos de clientes
Route::view('/servicios', 'publico.servicios')->name('servicios');
Route::view('/vendedores', 'publico.vendedores')->name('vendedores');
// «Quiero ser vendedor» (App\Services\SolicitudesVendedor): queda como solicitud, que el personal verifica y aprueba
Route::post('/vendedores/solicitud', [\App\Http\Controllers\SolicitudVendedorController::class, 'guardar'])
    ->middleware('throttle:5,60')
    ->name('vendedores.solicitud');
// «Quillacollo, muy pronto» (App\Services\ProximaSucursal, 22 de diciembre): el aviso y quien quiere que le avisen
Route::get('/quillacollo', [\App\Http\Controllers\ProximaSucursalController::class, 'pagina'])->name('quillacollo');
Route::post('/quillacollo', [\App\Http\Controllers\ProximaSucursalController::class, 'anotar'])
    ->middleware('throttle:5,60,quillacollo')
    ->name('quillacollo.anotar');
Route::view('/como-funciona', 'publico.como-funciona')->name('como-funciona');
Route::view('/tarifas', 'publico.tarifas')->name('tarifas');
// Cuánto cuesta llevarlo hasta el punto que marcan en el mapa de Tarifas (CotizarDomicilio::paraElSitio). No guarda nada
Route::post('/tarifas/cotizar', \App\Http\Controllers\CotizarSitioController::class)
    ->middleware('throttle:20,1,cotizar-sitio')
    ->name('tarifas.cotizar');
Route::view('/como-llegar', 'publico.como-llegar')->name('como-llegar');
Route::view('/privacidad', 'publico.privacidad')->name('privacidad');
Route::view('/terminos', 'publico.terminos')->name('terminos');

// La pantalla de la tablet del mostrador (App\Services\PantallaMostrador): sin sesión ni datos de nadie, sin
// buscadores (robots.txt) y fuera del contador de visitas. La tablet pregunta cada 5 minutos si cambió algo
Route::get('/mostrador', [\App\Http\Controllers\MostradorController::class, 'pantalla'])->name('mostrador');
Route::get('/mostrador/version', [\App\Http\Controllers\MostradorController::class, 'version'])
    ->middleware('throttle:30,1,mostrador')
    ->name('mostrador.version');
Route::get('/mostrador/manifiesto', [\App\Http\Controllers\MostradorController::class, 'manifiesto'])
    ->middleware('throttle:30,1,mostrador-manifiesto')
    ->name('mostrador.manifiesto');

// El simulador del chat de WhatsApp para grabar videos (App\Services\SimuladorChat): con la sesión del personal
// (administradores y caja), sin buscadores (robots.txt) y fuera del contador de visitas. El manifiesto, sin sesión:
// el navegador lo pide sin cookies, y no lleva nada privado
Route::get('/simulador', [\App\Http\Controllers\SimuladorController::class, 'pantalla'])
    ->middleware('auth')
    ->name('simulador');
Route::get('/simulador/manifiesto', [\App\Http\Controllers\SimuladorController::class, 'manifiesto'])
    ->middleware('throttle:30,1,simulador-manifiesto')
    ->name('simulador.manifiesto');
// La ruleta del sorteo para el live (App\Services\Sorteos): solo el personal, con su sesión
Route::controller(\App\Http\Controllers\SorteoController::class)->prefix('sorteo')->middleware('auth')->group(function (): void {
    Route::get('/', 'pantalla')->name('sorteo');
    Route::get('/estado', 'estado')->name('sorteo.estado');
    Route::post('/sortear', 'sortear')->name('sorteo.sortear');
    Route::post('/devolver/{participante}', 'devolver')->whereNumber('participante')->name('sorteo.devolver');
    Route::post('/avisar/{participante}', 'avisar')->whereNumber('participante')->name('sorteo.avisar');
});
// La página de una vendedora, de ejemplo, también para grabar (App\Services\SimuladorVendedora)
Route::controller(\App\Http\Controllers\SimuladorVendedoraController::class)->prefix('simulador/vendedora')->group(function (): void {
    Route::get('/', 'pantalla')->middleware('auth')->name('simulador.vendedora');
    Route::get('/paquete/{codigo}', 'paquete')->where('codigo', '[A-Za-z0-9-]{6,12}')->middleware('auth')->name('simulador.vendedora.paquete');
    Route::get('/buscar', 'buscar')->middleware('auth')->name('simulador.vendedora.buscar');
    Route::get('/manifiesto', 'manifiesto')->middleware('throttle:30,1,simulador-vendedora-manifiesto')->name('simulador.vendedora.manifiesto');
});

// El contador de visitas del sitio (App\Services\VisitasSitio): cada página que se cuenta avisa aquí cuando se ve, con
// su ficha cifrada (la agrega ContarVisitas). Sin el token de los formularios: la ficha ya dice que la página salió de
// aquí, y una ficha cuenta una vez. Con su propio límite, aparte de los demás
Route::post('/visita', \App\Http\Controllers\VisitaController::class)
    ->middleware('throttle:120,1,visitas')
    ->withoutMiddleware([
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    ])
    ->name('visita');

// El seguimiento del paquete, sin cuenta (SeguimientoController): un paquete se ve solo con su número y los
// últimos 4 dígitos del celular del destinatario. El freno de las consultas fallidas está en el controlador;
// el de la ruta es aparte, para quien insiste a lo bruto
Route::get('/seguimiento', [SeguimientoController::class, 'formulario'])->name('seguimiento');
Route::post('/seguimiento', [SeguimientoController::class, 'consultar'])->middleware('throttle:30,1')->name('seguimiento.consultar');
Route::get('/seguimiento/{codigo}', [SeguimientoController::class, 'paquete'])
    ->where('codigo', '[A-Za-z0-9-]{6,12}')
    ->name('seguimiento.paquete');
// «¿Cómo le fue?»: la calificación de un paquete entregado, solo para quien ya lo puede ver (App\Services\Calificaciones)
Route::post('/seguimiento/{codigo}/calificar', [SeguimientoController::class, 'calificar'])
    ->where('codigo', '[A-Za-z0-9-]{6,12}')
    ->middleware('throttle:10,1,calificar')
    ->name('seguimiento.calificar');
Route::get('/seguimiento/{codigo}/en-vivo', [SeguimientoController::class, 'enVivo'])
    ->where('codigo', '[A-Za-z0-9-]{6,12}')
    ->middleware('throttle:60,1')
    ->name('seguimiento.en-vivo');

// Marcar en el mapa dónde recibir el domicilio (App\Services\MarcarUbicacion), con el enlace firmado que le llega al
// cliente por WhatsApp. La firma la revisa el controlador, para decir en palabras si el enlace venció
Route::get('/ubicacion/{codigo}', [\App\Http\Controllers\UbicacionClienteController::class, 'mostrar'])
    ->where('codigo', '[A-Za-z0-9-]{6,12}')
    ->middleware('throttle:30,1,ubicacion')
    ->name('ubicacion.marcar');
// También el precio mientras mueve el punto (accion=precio, 21 de diciembre: CotizarDomicilio). La página lo pide recién
// cuando deja de moverlo: 40 por minuto alcanza de sobra y frena a quien lo use para gastar rutas
Route::post('/ubicacion/{codigo}', [\App\Http\Controllers\UbicacionClienteController::class, 'guardar'])
    ->where('codigo', '[A-Za-z0-9-]{6,12}')
    ->middleware('throttle:40,1,ubicacion-guardar')
    ->name('ubicacion.guardar');

// La página privada de cada vendedor (VendedorController): sus paquetes de los últimos 30 días, con el enlace fijo
// que se le envía por WhatsApp y va como QR en su comprobante. Corta, para que el QR del ticket sea chico
Route::get('/v/{enlace}', [VendedorController::class, 'pagina'])
    ->where('enlace', '[A-Za-z0-9]{20}')
    ->middleware('throttle:30,1')
    ->name('vendedor');

// El detalle de uno de sus paquetes (22 de diciembre; App\Services\PaqueteDelVendedor): se pide al tocarlo. Con su propio
// límite, para que mirar varios seguidos no frene la página
Route::get('/v/{enlace}/paquete/{codigo}', [VendedorController::class, 'paquete'])
    ->where(['enlace' => '[A-Za-z0-9]{20}', 'codigo' => '[A-Za-z0-9-]{6,12}'])
    ->middleware('throttle:60,1,paquete-vendedor')
    ->name('vendedor.paquete');

// Pedirle algo a la oficina sobre un paquete, o cancelarlo (App\Services\SolicitudesPaquete)
Route::post('/v/{enlace}/paquete/{codigo}/pedir', [VendedorController::class, 'pedir'])
    ->where(['enlace' => '[A-Za-z0-9]{20}', 'codigo' => '[A-Za-z0-9-]{6,12}'])
    ->middleware('throttle:10,1,pedir-vendedor')
    ->name('vendedor.paquete.pedir');

// Buscar en todos sus paquetes (PaqueteDelVendedor::buscarEnTodo), mientras escribe: la página espera a que pare
Route::get('/v/{enlace}/buscar', [VendedorController::class, 'buscar'])
    ->where('enlace', '[A-Za-z0-9]{20}')
    ->middleware('throttle:60,1,buscar-vendedor')
    ->name('vendedor.buscar');
// El reporte del mes, para descargar (App\Services\ReporteVendedora): armar un PDF pesa, así que con un límite corto
Route::get('/v/{enlace}/reporte/{mes}.{tipo}', [\App\Http\Controllers\ReporteVendedoraController::class, 'descargar'])
    ->where(['enlace' => '[A-Za-z0-9]{20}', 'mes' => '\d{4}-\d{2}', 'tipo' => 'pdf|xlsx'])
    ->middleware('throttle:10,1,reporte-vendedora')
    ->name('vendedor.reporte');

// Su página como una app en el celular (27 de noviembre): el manifiesto, con su enlace como inicio. Lo pide el navegador
// cada vez que abre la página: con su propio límite, para no sumarse con las visitas
Route::get('/v/{enlace}/manifiesto', [VendedorController::class, 'manifiesto'])
    ->where('enlace', '[A-Za-z0-9]{20}')
    ->middleware('throttle:30,1,manifiesto-vendedor')
    ->name('vendedor.manifiesto');

// Su página avisa cuando la instala y cuando la abre desde el ícono (public/js/vendedor-instalar.js), para ver en
// Vendedores quién usa la app. Con su propio límite, aparte de las visitas
Route::post('/v/{enlace}/app', [VendedorController::class, 'app'])
    ->where('enlace', '[A-Za-z0-9]{20}')
    ->middleware('throttle:20,1,app-vendedor')
    ->name('vendedor.app');

// Su logo (2 de diciembre; LogoVendedorController, App\Services\LogoVendedor): los íconos de su app y de su página, que
// el navegador pide sin sesión (la dirección lleva la versión del logo), y subirlo o quitarlo desde su página
Route::get('/v/{enlace}/icono/{archivo}.png', [\App\Http\Controllers\LogoVendedorController::class, 'icono'])
    ->where(['enlace' => '[A-Za-z0-9]{20}', 'archivo' => 'icono-180|icono-192|icono-512|icono-maskable-512'])
    ->middleware('throttle:60,1,icono-vendedor')
    ->name('vendedor.icono');
Route::controller(\App\Http\Controllers\LogoVendedorController::class)
    ->prefix('/v/{enlace}/logo')
    ->where(['enlace' => '[A-Za-z0-9]{20}'])
    ->middleware('throttle:10,1,logo-vendedor')
    ->group(function () {
        Route::post('/', 'subir')->name('vendedor.logo');
        Route::post('/quitar', 'quitar')->name('vendedor.logo.quitar');
    });

// Los avisos en el celular del vendedor (AvisosVendedorController, App\Services\Avisos\AvisosVendedor): activarlos,
// elegir cuáles y quitarlos, desde la campanita de su página. Con su propio límite, aparte de las visitas
Route::controller(\App\Http\Controllers\AvisosVendedorController::class)
    ->prefix('/v/{enlace}/avisos')
    ->where(['enlace' => '[A-Za-z0-9]{20}'])
    ->middleware('throttle:20,1,avisos-vendedor')
    ->group(function () {
        Route::post('/', 'guardar')->name('vendedor.avisos');
        Route::post('/quitar', 'quitar')->name('vendedor.avisos.quitar');
    });

// La lista de países del botón al lado de cada campo de celular (App\Support\Telefono::paises, public/js/celular-pais.js):
// nombres y códigos, sin datos de nadie. Se pide una vez y el navegador la guarda un día
Route::get('/celular/paises', function () {
    return response()->json(\App\Support\Telefono::paises())
        ->header('Cache-Control', 'public, max-age=86400');
})->middleware('throttle:30,1,paises')->name('celular.paises');

// Los pedidos que el vendedor anota en su página antes de traerlos (PedidosVendedorController). Con su propio límite de
// pedidos (el nombre al final: si no, se sumarían con los de la página), y uno más corto para el Excel
$enlaceVendedor = ['enlace' => '[A-Za-z0-9]{20}', 'pedido' => '[0-9]+'];
Route::controller(\App\Http\Controllers\PedidosVendedorController::class)->prefix('/v/{enlace}/pedidos')->group(function () use ($enlaceVendedor) {
    Route::get('/plantilla', 'plantilla')->where($enlaceVendedor)->middleware('throttle:10,1,pedidos-plantilla')->name('vendedor.pedidos.plantilla');
    // Lleva los celulares de sus clientes: con un límite más corto
    Route::get('/clientes', 'clientes')->where($enlaceVendedor)->middleware('throttle:15,1,pedidos-clientes')->name('vendedor.pedidos.clientes');
    Route::post('/excel', 'excel')->where($enlaceVendedor)->middleware('throttle:10,1,pedidos-excel')->name('vendedor.pedidos.excel');

    Route::middleware('throttle:60,1,pedidos')->group(function () use ($enlaceVendedor) {
        Route::post('/', 'agregar')->where($enlaceVendedor)->name('vendedor.pedidos.agregar');
        Route::post('/lista', 'lista')->where($enlaceVendedor)->name('vendedor.pedidos.lista');
        Route::delete('/', 'quitarTodos')->where($enlaceVendedor)->name('vendedor.pedidos.quitar-todos');
        Route::post('/{pedido}', 'editar')->where($enlaceVendedor)->name('vendedor.pedidos.editar');
        Route::delete('/{pedido}', 'quitar')->where($enlaceVendedor)->name('vendedor.pedidos.quitar');
    });
});

// «Pedir recojo» desde su página (RecojoVendedorController, App\Services\PedirRecojo). Con su propio límite de pedidos
// (el nombre al final: si no, se sumarían con los de la página y los de sus pedidos)
Route::controller(\App\Http\Controllers\RecojoVendedorController::class)
    ->prefix('/v/{enlace}/recojo')
    ->where(['enlace' => '[A-Za-z0-9]{20}'])
    ->middleware('throttle:10,1,recojo-vendedor')
    ->group(function () {
        Route::post('/', 'pedir')->name('vendedor.recojo.pedir');
        Route::post('/cancelar', 'cancelar')->name('vendedor.recojo.cancelar');
    });

Route::get('/ticket/{package}', function (Package $package) {
    // El ticket lleva los datos del destinatario: lo abre quien registra (administradores y caja), con la cuenta activa
    abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

    return $package->generarTicketPdf()->stream();
})->middleware('auth')->name('ticket.show');

// La imagen del aviso (el ticket con el QR), para verla en Conversaciones (23 de diciembre): se dibuja de nuevo con los
// datos de ahora, como el PDF. La abre quien registra (administradores y caja), con la cuenta activa
Route::get('/ticket/{package}/imagen', function (Package $package) {
    abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

    return response(\App\Services\TicketImagen::png($package), 200, [
        'Content-Type' => 'image/png',
        'Cache-Control' => 'no-store, private',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->middleware('auth')->name('ticket.imagen');

// Webhook de la API oficial de WhatsApp (Meta)
Route::get('/webhook/whatsapp', [WhatsappWebhookController::class, 'verificar'])->name('whatsapp.verificar');
Route::post('/webhook/whatsapp', [WhatsappWebhookController::class, 'recibir'])
    ->name('whatsapp.recibir')
    ->withoutMiddleware([
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    ]);
