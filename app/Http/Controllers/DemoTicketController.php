<?php

namespace App\Http\Controllers;

use App\Support\Demo;
use App\Support\TicketEnTexto;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\Response;

/**
 * En la demo, el ticket que habría salido en la térmica, dibujado como en el papel (App\Support\Demo::ticket): el
 * texto con su negrita y su tamaño, el QR y cada talón. Solo existe con la demo encendida.
 */
class DemoTicketController extends Controller
{
    public function __invoke(string $ticket): Response
    {
        abort_unless(Demo::activo(), 404);

        $guardado = Demo::ticketGuardado($ticket);

        abort_if($guardado === null, 404);

        $renglones = collect(TicketEnTexto::renglones($guardado['bytes']))
            ->map(function (array $r) use ($guardado): array {
                if ($r['tipo'] === 'qr') {
                    $r['imagen'] = 'data:image/png;base64,' . base64_encode((new PngWriter())->write(new QrCode(data: $r['contenido'], size: 150, margin: 0))->getString());
                }

                if ($r['tipo'] === 'imagen') {
                    $png = $guardado['talones'][$r['numero']] ?? null;
                    $r['imagen'] = $png !== null ? 'data:image/png;base64,' . base64_encode($png) : null;
                }

                return $r;
            })
            ->all();

        return response()
            ->view('demo.ticket', [
                'descripcion' => $guardado['descripcion'],
                'renglones' => $renglones,
            ])
            ->header('Cache-Control', 'no-store');
    }
}
