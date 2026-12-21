<?php

namespace Tests\Feature;

use App\Services\WhatsApp\PlantillasNuevas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * whatsapp:crear-plantillas (28 de noviembre): crea en Meta las plantillas nuevas del aviso (el horario nuevo, el
 * domicilio primero y las variables {{almacenaje}} y {{horario}}) y las manda a revisión. Meta se simula.
 */
class CrearPlantillasTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'token-secreto-de-prueba';

    /** Las plantillas que Meta dice que ya existen. */
    private array $existentes = [];

    /** Si Meta rechaza la creación, con qué mensaje. */
    private ?string $rechazo = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token' => self::CLAVE,
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.waba_id' => '300000000000003',
        ]);

        Http::fake(function (Request $r) {
            $ruta = (string) parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($ruta, '/message_templates') && $r->method() === 'GET' => Http::response(['data' => $this->existentes]),
                str_ends_with($ruta, '/message_templates') => $this->rechazo !== null
                    ? Http::response(['error' => ['message' => 'Invalid parameter', 'error_user_msg' => $this->rechazo]], 400)
                    : Http::response(['id' => '123', 'status' => 'PENDING', 'category' => 'UTILITY']),
                str_ends_with($ruta, '/app') => Http::response(['id' => '777000000000001']),
                str_ends_with($ruta, '/uploads') => Http::response(['id' => 'upload:MTphdHRhY2g']),
                str_contains($ruta, 'upload:') => Http::response(['h' => '4::ejemplo-del-pdf']),
                default => Http::response([], 404),
            };
        });
    }

    public function test_crea_las_dos_con_el_domicilio_primero_y_las_variables_nuevas(): void
    {
        $this->artisan('whatsapp:crear-plantillas')
            ->expectsOutputToContain('aviso_paquete_pdf_v2: enviada a revisión de Meta (estado PENDING).')
            ->expectsOutputToContain('aviso_paquete_texto_v2: enviada a revisión de Meta (estado PENDING).')
            ->doesntExpectOutputToContain(self::CLAVE)
            ->assertSuccessful();

        // El PDF de ejemplo se sube por partes, con la clave como «OAuth»
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'upload:MTphdHRhY2g')
            && $r->header('Authorization')[0] === 'OAuth ' . self::CLAVE
            && str_starts_with($r->body(), '%PDF'));

        $creadas = collect(Http::recorded())
            ->map(fn (array $par) => $par[0])
            ->filter(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/message_templates'))
            ->keyBy(fn (Request $r): string => $r['name']);

        // Desde el 21 de diciembre, también las de cada sucursal (PlantillasSucursalTest)
        $this->assertSame(PlantillasNuevas::TODAS, $creadas->keys()->all());

        $pdf = $creadas[PlantillasNuevas::AVISO_PDF];
        $this->assertSame('UTILITY', $pdf['category']);
        $this->assertSame('es', $pdf['language']);
        $this->assertSame('NAMED', $pdf['parameter_format']);
        $this->assertSame(['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => ['4::ejemplo-del-pdf']]], $pdf['components'][0]);
        $this->assertStringContainsString('{{horario}}', $pdf['components'][1]['text']);
        $this->assertStringContainsString('Almacenaje: {{almacenaje}}.', $pdf['components'][1]['text']);
        $this->assertStringNotContainsString('código', mb_strtolower($pdf['components'][1]['text']));
        $this->assertSame(
            ['nombre_destinatario', 'nombre_remitente', 'numero_paquete', 'almacenaje', 'horario'],
            array_column($pdf['components'][1]['example']['body_text_named_params'], 'param_name'),
        );
        $this->assertSame(['Quiero domicilio', 'Recoger en oficina', 'No deseo avisos'], array_column($pdf['components'][3]['buttons'], 'text'));

        $texto = $creadas[PlantillasNuevas::AVISO_TEXTO];
        $this->assertSame(['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Tiene un paquete en Encarbox'], $texto['components'][0]);

        // La del ticket como imagen (4 de diciembre): su propio texto (con el auto y el QR) y los mismos botones, con la imagen arriba
        $imagen = $creadas[PlantillasNuevas::AVISO_IMAGEN];
        $this->assertSame('UTILITY', $imagen['category']);
        $this->assertSame('IMAGE', $imagen['components'][0]['format']);
        $this->assertSame(PlantillasNuevas::CUERPO_IMAGEN, $imagen['components'][1]['text']);
        $this->assertSame($pdf['components'][3], $imagen['components'][3]);
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'upload:MTphdHRhY2g') && str_starts_with($r->body(), "\x89PNG"));

        // La del pedido de la tienda a domicilio (9 de diciembre): pide la ubicación de una vez, sin el almacenaje (y sin
        // su ejemplo: Meta rechaza uno de más), con las mismas acciones en otras palabras
        $domicilio = $creadas[PlantillasNuevas::AVISO_DOMICILIO];
        $this->assertSame('UTILITY', $domicilio['category']);
        $this->assertSame(['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Su pedido está en Encarbox'], $domicilio['components'][0]);
        $this->assertStringContainsString('toque «Enviar mi ubicación»', $domicilio['components'][1]['text']);
        $this->assertStringNotContainsString('código', mb_strtolower($domicilio['components'][1]['text']));
        $this->assertSame(
            ['nombre_destinatario', 'nombre_remitente', 'numero_paquete', 'horario'],
            array_column($domicilio['components'][1]['example']['body_text_named_params'], 'param_name'),
        );
        $this->assertSame(['Enviar mi ubicación', 'Prefiero recogerlo', 'No deseo avisos'], array_column($domicilio['components'][3]['buttons'], 'text'));
    }

    public function test_lo_que_ya_existe_no_se_vuelve_a_crear(): void
    {
        $this->existentes = [
            ['name' => PlantillasNuevas::AVISO_PDF, 'status' => 'PENDING'],
            ['name' => PlantillasNuevas::AVISO_IMAGEN, 'status' => 'APPROVED'],
            ['name' => PlantillasNuevas::AVISO_IMAGEN_SUCURSAL, 'status' => 'PENDING'],
        ];

        $this->artisan('whatsapp:crear-plantillas')
            ->expectsOutputToContain('aviso_paquete_pdf_v2: ya existe en Meta (estado PENDING): no se vuelve a crear.')
            ->expectsOutputToContain('aviso_paquete_texto_v2: enviada a revisión')
            ->assertSuccessful();

        // Sin la del PDF ni la de la imagen, no hace falta subir los ejemplos
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/uploads'));
    }

    public function test_si_meta_la_rechaza_lo_dice_sin_mostrar_la_clave(): void
    {
        $this->rechazo = 'El texto del cuerpo tiene demasiadas variables para su largo.';

        $this->artisan('whatsapp:crear-plantillas')
            ->expectsOutputToContain('aviso_paquete_pdf_v2: Meta no la aceptó. WhatsApp (crear plantilla): El texto del cuerpo tiene demasiadas variables para su largo.')
            ->doesntExpectOutputToContain(self::CLAVE)
            ->assertFailed();
    }

    public function test_solo_mostrar_no_crea_nada(): void
    {
        $this->artisan('whatsapp:crear-plantillas --solo-mostrar')
            ->expectsOutputToContain('Toque «Ver el costo y pedir» y vea en el mapa cuánto cuesta antes de confirmar.')
            ->expectsOutputToContain('No se creó nada (--solo-mostrar).')
            ->assertSuccessful();

        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
    }

    public function test_sin_las_claves_no_hace_nada(): void
    {
        config(['services.whatsapp.token' => null]);

        $this->artisan('whatsapp:crear-plantillas')->assertFailed();
        Http::assertNothingSent();
    }
}
