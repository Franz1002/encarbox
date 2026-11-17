<?php

namespace Tests\Feature;

use App\Services\RutaPorCalle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

/**
 * La distancia por calle de openrouteservice: el pedido, lo que se guarda y el recorrido para dibujar.
 * Sin internet: las respuestas del servicio se simulan.
 */
class RutaPorCalleTest extends TestCase
{
    use RefreshDatabase;

    private const COCHABAMBA = [[-17.391183, -66.157566], [-17.39, -66.15], [-17.40237, -66.14411], [-17.4111, -66.1302]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openrouteservice.key' => 'clave-de-prueba', 'services.openrouteservice.url' => null]);
    }

    /** El formato de Google, para armar respuestas de prueba. */
    private static function codificar(array $puntos): string
    {
        $sale = '';
        $antes = [0, 0];

        foreach ($puntos as $p) {
            foreach ([0, 1] as $eje) {
                $valor = (int) round($p[$eje] * 1e5);
                $d = $valor - $antes[$eje];
                $antes[$eje] = $valor;
                $d = $d < 0 ? ~($d << 1) : ($d << 1);

                while ($d >= 0x20) {
                    $sale .= chr((0x20 | ($d & 0x1f)) + 63);
                    $d >>= 5;
                }

                $sale .= chr($d + 63);
            }
        }

        return $sale;
    }

    private static function decodificar(mixed $codigo): array
    {
        return (new ReflectionMethod(RutaPorCalle::class, 'decodificar'))->invoke(null, $codigo);
    }

    private static function respuesta(bool $conDibujo = true): array
    {
        $ruta = ['summary' => ['distance' => 4321.4, 'duration' => 600.4]];

        if ($conDibujo) {
            $ruta['geometry'] = self::codificar(self::COCHABAMBA);
        }

        return ['routes' => [$ruta]];
    }

    public function test_lee_el_recorrido_como_lo_explica_google(): void
    {
        $this->assertSame([[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]], self::decodificar('_p~iF~ps|U_ulLnnqC_mqNvxq`@'));
    }

    public function test_lee_una_respuesta_real_de_openrouteservice(): void
    {
        $puntos = self::decodificar('ghrlHir~s@?BIC{ELgDo@aBa@}@I?sB?k@BwD?_JgAJgHt@I@]iHC?B?KuB]oFASg@wImAt@y@f@d@bJ');

        $this->assertCount(24, $puntos);
        $this->assertEqualsWithDelta(49.41, $puntos[0][0], 0.01);
        $this->assertEqualsWithDelta(8.68, $puntos[0][1], 0.01);
    }

    public function test_ida_y_vuelta_con_puntos_de_cochabamba(): void
    {
        $esperado = array_map(fn ($p) => [round($p[0], 5), round($p[1], 5)], self::COCHABAMBA);

        $this->assertSame($esperado, self::decodificar(self::codificar(self::COCHABAMBA)));
    }

    public function test_un_recorrido_que_no_se_puede_leer_da_una_lista_vacia(): void
    {
        $this->assertSame([], self::decodificar('_p~iF~ps|U_ulLnnqC_mqN'), 'cortado a la mitad de un punto');
        $this->assertSame([], self::decodificar('_p~iF~ps|U'), 'un solo punto no es un recorrido');
        $this->assertSame([], self::decodificar("_p~iF~ps|U_ulL\x01nqC"), 'una letra que no es del formato');
        $this->assertSame([], self::decodificar(str_repeat('~', 40)), 'un número que no termina nunca');
        $this->assertSame([], self::decodificar(self::codificar([[95, 10], [96, 10]])), 'latitud imposible');
        $this->assertSame([], self::decodificar(''));
        $this->assertSame([], self::decodificar(null));
        $this->assertSame([], self::decodificar(str_repeat('?', 70000)), 'demasiado largo');
    }

    public function test_con_recorrido_pide_el_dibujo_y_guarda_la_distancia(): void
    {
        Http::fake(['*' => Http::response(self::respuesta())]);

        $r = RutaPorCalle::conRecorrido(-17.4111, -66.1302);

        $this->assertSame(4.32, $r['km']);
        $this->assertSame(10, $r['minutos']);
        $this->assertCount(4, $r['recorrido']);
        $this->assertSame([-17.4111, -66.1302], $r['recorrido'][3]);

        Http::assertSent(fn (Request $q) => $q->url() === 'https://api.heigit.org/openrouteservice/v2/directions/driving-car'
            && $q['geometry'] === true
            && $q->hasHeader('Authorization', 'clave-de-prueba'));

        // Queda guardada: Cobrar la usa sin pedirla otra vez
        $this->assertSame(['km' => 4.32, 'minutos' => 10], RutaPorCalle::guardada(-17.4111, -66.1302));
    }

    public function test_la_ruta_de_siempre_no_pide_el_dibujo_ni_se_pide_dos_veces(): void
    {
        Http::fake(['*' => Http::response(self::respuesta(false))]);

        $this->assertSame(['km' => 4.32, 'minutos' => 10], RutaPorCalle::calcular(-17.415, -66.13));
        Http::assertSent(fn (Request $q) => $q['geometry'] === false);

        RutaPorCalle::calcular(-17.415, -66.13);
        Http::assertSentCount(1);
    }

    public function test_sin_dibujo_en_la_respuesta_la_distancia_vale_igual(): void
    {
        Http::fake(['*' => Http::response(self::respuesta(false))]);

        $r = RutaPorCalle::conRecorrido(-17.42, -66.13);

        $this->assertSame(4.32, $r['km']);
        $this->assertSame([], $r['recorrido']);
    }

    public function test_si_el_servicio_dice_que_no_se_usa_la_estimacion(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Rate limit exceeded']], 429)]);

        $this->assertNull(RutaPorCalle::conRecorrido(-17.43, -66.13));
        $this->assertNull(RutaPorCalle::guardada(-17.43, -66.13));
    }

    public function test_sin_clave_no_se_pide_nada(): void
    {
        config(['services.openrouteservice.key' => null]);
        Http::fake();

        $this->assertNull(RutaPorCalle::conRecorrido(-17.43, -66.13));
        $this->assertNull(RutaPorCalle::calcular(-17.43, -66.13));
        Http::assertNothingSent();
    }

    public function test_ors_url_cambia_la_direccion_del_servicio(): void
    {
        config(['services.openrouteservice.url' => 'http://127.0.0.1:8013/ors/v2/directions/']);
        Http::fake(['*' => Http::response(self::respuesta())]);

        RutaPorCalle::conRecorrido(-17.43, -66.13);

        Http::assertSent(fn (Request $q) => $q->url() === 'http://127.0.0.1:8013/ors/v2/directions/driving-car');
    }
}
