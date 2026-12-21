<?php

namespace Tests\Feature;

use App\Models\Sucursal;
use App\Models\WhatsappMensaje;
use App\Services\AvisoDestinatario;
use App\Services\Sucursales;
use App\Services\WhatsApp\AvisosWhatsapp;
use App\Services\WhatsApp\PlantillasNuevas;
use App\Services\WhatsApp\Respuestas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Las plantillas del aviso de cada sucursal (5a, 21 de diciembre, a pedido de Franz): la dirección, el horario y el
 * celular de consultas como variables, con los de la sucursal del paquete. Se usan solas cuando Meta las aprueba;
 * mientras tanto, las de antes. Meta se simula.
 */
class PlantillasSucursalTest extends TestCase
{
    use RefreshDatabase;

    /** Las plantillas que Meta dice que aprobó. */
    private array $aprobadas = [];

    /** Si Meta rechaza la subida de la imagen (para ver que sale la de solo texto). */
    private bool $imagenFalla = false;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.waba_id' => '300000000000003',
        ]);

        $enviados = 0;
        Http::fake(function (Request $r) use (&$enviados) {
            $ruta = (string) parse_url($r->url(), PHP_URL_PATH);

            if (str_ends_with($ruta, '/message_templates')) {
                return $r->method() === 'GET'
                    ? Http::response(['data' => array_map(fn (string $n): array => ['name' => $n, 'status' => 'APPROVED'], $this->aprobadas)])
                    : Http::response(['id' => '123', 'status' => 'PENDING', 'category' => 'UTILITY']);
            }

            // La subida del ejemplo de whatsapp:crear-plantillas
            if (str_ends_with($ruta, '/app')) {
                return Http::response(['id' => '777000000000001']);
            }

            if (str_ends_with($ruta, '/uploads')) {
                return Http::response(['id' => 'upload:MTphdHRhY2g']);
            }

            if (str_contains($ruta, 'upload:')) {
                return Http::response(['h' => '4::ejemplo']);
            }

            if (str_ends_with($ruta, '/media')) {
                return $this->imagenFalla ? Http::response(['error' => ['message' => 'falló']], 500) : Http::response(['id' => 'media-1']);
            }

            return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
        });

        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        $this->quillacollo->forceFill([
            'activa' => true,
            'direccion' => 'Av. Blanco Galindo km 13, frente a la plaza',
            'whatsapp' => '71234567',
            'telefonos' => ['71234567'],
            'lat' => -17.3925,
            'lng' => -66.2785,
        ])->save();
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
        return collect(collect($plantilla['components'])->firstWhere('type', 'body')['parameters'])->pluck('text', 'parameter_name')->all();
    }

    public function test_con_la_de_la_sucursal_aprobada_un_paquete_de_quillacollo_dice_su_direccion(): void
    {
        $this->aprobadas = [PlantillasNuevas::AVISO_IMAGEN_SUCURSAL, PlantillasNuevas::AVISO_IMAGEN];
        $paquete = $this->paquete(['destinatario_nombre' => 'Luis Vargas', 'remitente_nombre' => 'Tienda Sol', 'costo_almacenaje' => 3], ['sucursal_id' => $this->quillacollo->getKey()]);

        app(AvisosWhatsapp::class)->avisarDestinatario($paquete);

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_IMAGEN_SUCURSAL, $plantilla['name']);
        $this->assertSame([
            'nombre_destinatario' => 'Luis Vargas',
            'nombre_remitente' => 'Tienda Sol',
            'numero_paquete' => $paquete->codigo,
            'almacenaje' => 'Bs 3 por semana, se paga al recogerlo',
            // Quillacollo no atiende los domingos
            'horario' => 'de lunes a viernes de 9:00 a 19:00 y los sábados de 9:00 a 17:00',
            'direccion' => 'Av. Blanco Galindo km 13, frente a la plaza',
            'consultas' => '71234567',
        ], $this->variables($plantilla));
        $this->assertSame("DOMICILIO:{$paquete->id}", collect($plantilla['components'])->where('type', 'button')->first()['parameters'][0]['payload']);

        // Los datos de Cochabamba siguen siendo los de siempre para lo demás
        $this->assertStringStartsWith('Calle Colombia', (string) config('encarbox.sitio.direccion'));

        // Cuenta como el aviso: no sale como «no salió» ni se manda dos veces
        $this->assertSame(PlantillasNuevas::AVISO_IMAGEN_SUCURSAL, WhatsappMensaje::where('direccion', 'saliente')->value('plantilla'));
        $this->assertContains(PlantillasNuevas::AVISO_IMAGEN_SUCURSAL, AvisoDestinatario::plantillas());
        $this->assertContains(PlantillasNuevas::AVISO_TEXTO_SUCURSAL, AvisoDestinatario::plantillas());
        $this->assertContains(PlantillasNuevas::AVISO_DOMICILIO_SUCURSAL, AvisoDestinatario::plantillas());
    }

    public function test_un_paquete_de_cochabamba_dice_la_de_cochabamba(): void
    {
        $this->aprobadas = [PlantillasNuevas::AVISO_IMAGEN_SUCURSAL];

        app(AvisosWhatsapp::class)->avisarDestinatario($this->paquete());

        $variables = $this->variables($this->plantillaEnviada());
        $this->assertStringStartsWith('Calle Colombia #235', $variables['direccion']);
        $this->assertSame('62208746', $variables['consultas']);
        $this->assertStringContainsString('los domingos', $variables['horario']);
    }

    public function test_mientras_meta_no_la_aprueba_sigue_la_de_antes(): void
    {
        $this->aprobadas = [PlantillasNuevas::AVISO_IMAGEN];

        app(AvisosWhatsapp::class)->avisarDestinatario($this->paquete());

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_IMAGEN, $plantilla['name']);
        // Sin las variables nuevas: Meta rechaza una de más
        $this->assertArrayNotHasKey('direccion', $this->variables($plantilla));
    }

    public function test_si_la_imagen_falla_sale_la_de_texto_y_no_la_del_pdf(): void
    {
        $this->aprobadas = [PlantillasNuevas::AVISO_IMAGEN_SUCURSAL, PlantillasNuevas::AVISO_TEXTO_SUCURSAL];
        $this->imagenFalla = true;

        app(AvisosWhatsapp::class)->avisarDestinatario($this->paquete([], ['sucursal_id' => $this->quillacollo->getKey()]));

        $plantilla = $this->plantillaEnviada();
        $this->assertSame(PlantillasNuevas::AVISO_TEXTO_SUCURSAL, $plantilla['name']);
        $this->assertSame('Av. Blanco Galindo km 13, frente a la plaza', $this->variables($plantilla)['direccion']);
        $this->assertNotContains('document', collect($plantilla['components'])->pluck('parameters.0.type')->all());
    }

    public function test_recoger_en_oficina_dice_la_direccion_de_la_sucursal_del_paquete(): void
    {
        $paquete = $this->paquete([], ['sucursal_id' => $this->quillacollo->getKey()]);

        $texto = Respuestas::oficina($paquete, ' ' . $paquete->codigo);

        $this->assertStringContainsString('Dirección: Av. Blanco Galindo km 13, frente a la plaza.', $texto);
        $this->assertStringContainsString('Horario: Lunes a viernes de 9:00 a 19:00 y sábados de 9:00 a 17:00.', $texto);
        $this->assertStringContainsString('-17.3925,-66.2785', $texto);
        $this->assertStringContainsString('Calle Colombia', Respuestas::oficina($this->paquete(), ''));
    }

    public function test_el_celular_de_consultas(): void
    {
        $this->assertSame('62208746', Sucursales::celularConsultas());
        $this->assertSame('71234567', Sucursales::conDatosDe($this->quillacollo->getKey(), fn (): string => Sucursales::celularConsultas()));
        $this->assertSame('62208746', Sucursales::celularConsultas());
    }

    public function test_crear_plantillas_crea_las_de_cada_sucursal(): void
    {
        // Las de antes ya están en Meta: solo faltan las de cada sucursal
        $this->aprobadas = [PlantillasNuevas::AVISO_PDF, PlantillasNuevas::AVISO_TEXTO, PlantillasNuevas::AVISO_IMAGEN, PlantillasNuevas::AVISO_DOMICILIO];

        $this->artisan('whatsapp:crear-plantillas')
            ->expectsOutputToContain('Se lo llevamos a donde esté: su casa, su trabajo u otro lugar.')
            ->expectsOutputToContain('aviso_paquete_imagen_v4: enviada a revisión de Meta (estado PENDING).')
            ->expectsOutputToContain('aviso_paquete_texto_v3: enviada a revisión de Meta (estado PENDING).')
            ->expectsOutputToContain('aviso_paquete_domicilio_v2: enviada a revisión de Meta (estado PENDING).')
            ->doesntExpectOutputToContain('token-de-prueba')
            ->assertSuccessful();

        $creadas = collect(Http::recorded())->map(fn (array $par) => $par[0])
            ->filter(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/message_templates'))
            ->keyBy(fn (Request $r): string => $r['name']);

        $this->assertSame(PlantillasNuevas::DE_SUCURSAL, $creadas->keys()->all());

        foreach ($creadas as $nombre => $plantilla) {
            $cuerpo = collect($plantilla['components'])->firstWhere('type', 'BODY');
            $this->assertSame('UTILITY', $plantilla['category'], $nombre);
            // Meta rechaza una variable al principio o al final del texto, y «código» lo lleva a Autenticación
            $this->assertDoesNotMatchRegularExpression('/^\{\{|\}\}[.\s]*$/u', $cuerpo['text'], $nombre);
            $this->assertStringNotContainsString('código', mb_strtolower($cuerpo['text']), $nombre);
            $this->assertStringContainsString('{{direccion}}', $cuerpo['text']);
            $this->assertStringContainsString('{{consultas}}', $cuerpo['text']);
            // Sin el número en el pie: cambia por sucursal
            $this->assertSame(PlantillasNuevas::PIE_SUCURSAL, collect($plantilla['components'])->firstWhere('type', 'FOOTER')['text']);
            $this->assertContains('direccion', array_column($cuerpo['example']['body_text_named_params'], 'param_name'));
        }

        $this->assertSame('IMAGE', $creadas[PlantillasNuevas::AVISO_IMAGEN_SUCURSAL]['components'][0]['format']);
        $this->assertNotContains('almacenaje', array_column(collect($creadas[PlantillasNuevas::AVISO_DOMICILIO_SUCURSAL]['components'])->firstWhere('type', 'BODY')['example']['body_text_named_params'], 'param_name'));
        $this->assertSame(['Ver el costo y pedir', 'Prefiero recogerlo', 'No deseo avisos'], array_column(collect($creadas[PlantillasNuevas::AVISO_DOMICILIO_SUCURSAL]['components'])->firstWhere('type', 'BUTTONS')['buttons'], 'text'));
    }
}
