<?php

namespace Tests\Feature;

use App\Jobs\EnviarAvisoWhatsapp;
use App\Models\WhatsappMensaje;
use App\Services\AvisoDestinatario;
use App\Services\WhatsApp\AvisosWhatsapp;
use App\Services\WhatsApp\PlantillasNuevas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El aviso al destinatario con las plantillas nuevas (desde el 30 de noviembre, aprobadas por Meta como Utilidad): el
 * almacenaje y el horario como variables y el domicilio primero en los botones. Meta se simula.
 */
class AvisoPlantillasNuevasTest extends TestCase
{
    use RefreshDatabase;

    /** Si Meta rechaza la subida del PDF (para ver que sale la de solo texto). */
    private bool $pdfFalla = false;

    /** Lo que Meta dice de la plantilla con la imagen del ticket (null: no existe). */
    private ?string $estadoImagen = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
        ]);

        $enviados = 0;
        Http::fake(function (Request $r) use (&$enviados) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/message_templates')) {
                return Http::response(['data' => $this->estadoImagen === null ? [] : [['name' => PlantillasNuevas::AVISO_IMAGEN, 'status' => $this->estadoImagen]]]);
            }

            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/media')) {
                return $this->pdfFalla ? Http::response(['error' => ['message' => 'falló']], 500) : Http::response(['id' => 'media-pdf-1']);
            }

            return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
        });
    }

    /** La plantilla que salió, como la recibió Meta. */
    private function plantillaEnviada(): array
    {
        $r = collect(Http::recorded())->map(fn (array $par) => $par[0])
            ->first(fn (Request $r): bool => ($r['type'] ?? null) === 'template');

        $this->assertNotNull($r, 'No salió ninguna plantilla');

        return $r['template'];
    }

    private function variables(array $plantilla): array
    {
        $cuerpo = collect($plantilla['components'])->firstWhere('type', 'body');

        return collect($cuerpo['parameters'])->pluck('text', 'parameter_name')->all();
    }

    public function test_sale_la_nueva_con_el_almacenaje_el_horario_y_el_domicilio_primero(): void
    {
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández', 'remitente_nombre' => 'Tienda Sol', 'costo_almacenaje' => 3]);

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_PDF, $plantilla['name']);
        $this->assertSame('document', $plantilla['components'][0]['parameters'][0]['type']);
        $this->assertSame([
            'nombre_destinatario' => 'María Fernández',
            'nombre_remitente' => 'Tienda Sol',
            'numero_paquete' => $paquete->codigo,
            'almacenaje' => 'Bs 3 por semana, se paga al recogerlo',
            // Entero: no se corta a 60 letras como los nombres
            'horario' => 'de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a 17:00 y los domingos de 9:00 a 14:00',
        ], $this->variables($plantilla));

        // «Quiero domicilio» es el primer botón de la plantilla nueva
        $botones = collect($plantilla['components'])->where('type', 'button')->values();
        $this->assertSame(['0', '1', '2'], $botones->pluck('index')->all());
        $this->assertSame(
            ["DOMICILIO:{$paquete->id}", "OFICINA:{$paquete->id}", "BAJA:{$paquete->id}"],
            $botones->map(fn (array $b): string => $b['parameters'][0]['payload'])->all(),
        );

        $this->assertSame(PlantillasNuevas::AVISO_PDF, WhatsappMensaje::where('direccion', 'saliente')->value('plantilla'));
    }

    public function test_con_la_plantilla_de_la_imagen_aprobada_sale_el_ticket_como_imagen(): void
    {
        config(['services.whatsapp.waba_id' => '300000000000003']);
        $this->estadoImagen = 'APPROVED';
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández', 'remitente_nombre' => 'Tienda Sol', 'costo_almacenaje' => 3]);

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_IMAGEN, $plantilla['name']);
        $this->assertSame(['type' => 'image', 'image' => ['id' => 'media-pdf-1']], $plantilla['components'][0]['parameters'][0]);
        $this->assertSame('Bs 3 por semana, se paga al recogerlo', $this->variables($plantilla)['almacenaje']);
        $this->assertSame("DOMICILIO:{$paquete->id}", collect($plantilla['components'])->where('type', 'button')->first()['parameters'][0]['payload']);

        // Lo que se subió es la imagen del ticket, en PNG
        Http::assertSent(fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/media')
            && str_contains($r->body(), 'image/png') && str_contains($r->body(), 'Encarbox-' . $paquete->codigo . '.png'));
    }

    public function test_la_imagen_del_ticket(): void
    {
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59170012345', 'remitente_nombre' => 'Tienda Sol 🌸']);

        $png = \App\Services\TicketImagen::png($paquete);

        // 1,91 a 1: WhatsApp la muestra entera arriba del aviso
        $this->assertSame([1200, 628], array_slice(getimagesizefromstring($png), 0, 2));
        $this->assertSame('Encarbox-' . $paquete->codigo . '.png', \App\Services\TicketImagen::nombreArchivo($paquete));
    }

    public function test_mientras_meta_no_aprueba_la_imagen_sigue_el_pdf(): void
    {
        config(['services.whatsapp.waba_id' => '300000000000003']);
        $this->estadoImagen = 'PENDING';

        app(AvisosWhatsapp::class)->avisarDestinatario($this->paquete());
        $this->assertSame(PlantillasNuevas::AVISO_PDF, $this->plantillaEnviada()['name']);

        // Se le pregunta a Meta una vez por hora, no en cada aviso
        app(AvisosWhatsapp::class)->avisarDestinatario($this->paquete());
        $this->assertCount(1, collect(Http::recorded())->filter(fn (array $par): bool => str_ends_with((string) parse_url($par[0]->url(), PHP_URL_PATH), '/message_templates')));
    }

    public function test_si_lo_pago_el_remitente_el_aviso_lo_dice(): void
    {
        $paquete = $this->paquete([], ['remitente_pago' => 3, 'remitente_pago_metodo' => 'efectivo', 'almacenaje_pagado' => 3]);

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $this->assertSame('ya lo pagó quien se lo envió, por 7 días', $this->variables($this->plantillaEnviada())['almacenaje']);
    }

    public function test_si_el_pdf_falla_sale_la_nueva_de_solo_texto(): void
    {
        $this->pdfFalla = true;
        $paquete = $this->paquete(['costo_almacenaje' => 5]);

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_TEXTO, $plantilla['name']);
        $this->assertSame('body', $plantilla['components'][0]['type']);
        $this->assertSame('Bs 5 por semana, se paga al recogerlo', $this->variables($plantilla)['almacenaje']);
    }

    public function test_si_el_env_sigue_con_una_de_antes_sale_con_lo_que_esa_espera(): void
    {
        config(['encarbox.whatsapp_plantillas.aviso_con_pdf' => 'aviso_paquete_con_pdf']);
        $paquete = $this->paquete(['costo_almacenaje' => 3]);

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame('aviso_paquete_con_pdf', $plantilla['name']);
        $variables = $this->variables($plantilla);
        $this->assertSame('3', $variables['tarifa']);
        $this->assertArrayNotHasKey('horario', $variables);
        $botones = collect($plantilla['components'])->where('type', 'button')->values();
        $this->assertSame("OFICINA:{$paquete->id}", $botones[0]['parameters'][0]['payload']);
    }

    public function test_lo_que_salio_con_las_de_antes_sigue_siendo_un_aviso(): void
    {
        $this->assertSame(
            ['aviso_paquete_pdf_v2', 'aviso_paquete_texto_v2', 'aviso_paquete_con_pdf', 'aviso_paquete_destinatario'],
            AvisoDestinatario::plantillas(),
        );

        // Un paquete que ya recibió su aviso con la de antes no lo recibe otra vez si la cola reintenta
        $paquete = $this->paquete();
        WhatsappMensaje::create([
            'package_id' => $paquete->id, 'direccion' => 'saliente', 'telefono' => '59170000001', 'tipo' => 'template',
            'plantilla' => 'aviso_paquete_con_pdf', 'wamid' => 'wamid.de.antes', 'estado' => 'delivered',
        ]);

        (new EnviarAvisoWhatsapp($paquete->id))->handle(app(AvisosWhatsapp::class));

        Http::assertNothingSent();
    }
}
