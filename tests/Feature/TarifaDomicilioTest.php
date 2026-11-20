<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Services\TarifaDomicilio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * El precio sugerido del domicilio por tramos de km por calle: hasta 4 km Bs 15, de 4 a 8 km Bs 20,
 * de 8 a 12 km Bs 25; más lejos se coordina. Un tramo incluye su final.
 */
class TarifaDomicilioTest extends TestCase
{
    use RefreshDatabase;

    public function test_sin_nada_guardado_valen_los_tramos_de_los_socios(): void
    {
        $c = TarifaDomicilio::config();

        $this->assertSame([
            ['hasta_km' => 4.0, 'precio' => 15.0],
            ['hasta_km' => 8.0, 'precio' => 20.0],
            ['hasta_km' => 12.0, 'precio' => 25.0],
        ], $c['tramos']);
        $this->assertSame(12.0, $c['cobertura_km']);
        $this->assertSame('coordinar', $c['fuera_de_zona']);
        $this->assertSame(1.3, $c['factor_calle']);
        $this->assertFalse(TarifaDomicilio::vieneDeAntes());
    }

    public static function distancias(): array
    {
        return [
            'en la puerta' => [0, 15.0],
            '3,99 km' => [3.99, 15.0],
            'justo 4 km: es del primer tramo' => [4, 15.0],
            '4,004 km se redondea a 4,00' => [4.004, 15.0],
            '4,01 km: segundo tramo' => [4.01, 20.0],
            '8 km' => [8, 20.0],
            '8,01 km' => [8.01, 25.0],
            '12 km' => [12, 25.0],
            '12,01 km: más lejos que el último' => [12.01, null],
            '30 km' => [30, null],
        ];
    }

    #[DataProvider('distancias')]
    public function test_el_precio_es_el_de_su_tramo(float $km, ?float $precio): void
    {
        $this->assertSame($precio, TarifaDomicilio::precio($km));
    }

    public function test_el_tramo_dice_desde_y_hasta_donde_va(): void
    {
        $this->assertSame(['desde_km' => 4.0, 'hasta_km' => 8.0, 'precio' => 20.0], TarifaDomicilio::tramo(5.3));
        $this->assertSame(0.0, TarifaDomicilio::tramo(2)['desde_km']);
        $this->assertNull(TarifaDomicilio::tramo(13));
    }

    public function test_el_resumen_en_palabras(): void
    {
        $r = TarifaDomicilio::resumen();

        $this->assertSame(['tramo' => 'De 0 a 4 km', 'precio' => 'Bs 15'], $r[0]);
        $this->assertSame(['tramo' => 'De 8 a 12 km', 'precio' => 'Bs 25'], $r[2]);
        $this->assertSame(['tramo' => 'Más de 12 km', 'precio' => 'a coordinar'], $r[3]);
    }

    public function test_los_anillos_del_mapa_van_en_linea_recta(): void
    {
        $m = TarifaDomicilio::paraMapa();

        $this->assertCount(3, $m['anillos']);
        // 4 km por calle ≈ 3,08 km en línea recta (dividido por el factor de calle, 1,3)
        $this->assertSame(4.0, $m['anillos'][0]['km_calle']);
        $this->assertEqualsWithDelta(3.08, $m['anillos'][0]['hasta_km'], 0.01);
        $this->assertSame(12.0, $m['cobertura_km']);
    }

    public function test_guardar_ordena_y_limpia_los_tramos(): void
    {
        TarifaDomicilio::guardar([
            'tramos' => [
                ['hasta_km' => '10', 'precio' => '30'],
                ['hasta_km' => '2.5', 'precio' => '12'],
                ['hasta_km' => '10', 'precio' => '99'],   // repetido: vale el primero
                ['hasta_km' => 'x', 'precio' => 5],        // no es un número
                ['hasta_km' => -3, 'precio' => 5],         // negativo
                ['hasta_km' => 6, 'precio' => 20.5],
            ],
            'fuera_de_zona' => 'sin_cobertura',
            'factor_calle' => 1.45,
        ]);

        $c = TarifaDomicilio::config();
        $this->assertSame([2.5, 6.0, 10.0], array_column($c['tramos'], 'hasta_km'));
        $this->assertSame([12.0, 20.5, 30.0], array_column($c['tramos'], 'precio'));
        $this->assertSame(10.0, $c['cobertura_km']);
        $this->assertSame('sin_cobertura', $c['fuera_de_zona']);
        $this->assertSame(1.45, $c['factor_calle']);

        // La cobertura sale de los tramos: no se guarda aparte
        $this->assertArrayNotHasKey('cobertura_km', Ajuste::obtener(TarifaDomicilio::CLAVE));

        $this->assertSame(12.0, TarifaDomicilio::precio(2.5));
        $this->assertSame(20.5, TarifaDomicilio::precio(2.51));
        $this->assertNull(TarifaDomicilio::precio(10.01));
        $this->assertSame('sin cobertura', TarifaDomicilio::resumen()[3]['precio']);
        $this->assertSame('De 0 a 2,5 km', TarifaDomicilio::resumen()[0]['tramo']);
    }

    public function test_topes_contra_errores_al_escribir(): void
    {
        $muchos = [];
        for ($i = 1; $i <= 8; $i++) {
            $muchos[] = ['hasta_km' => $i * 2, 'precio' => 10 + $i];
        }
        $this->assertCount(TarifaDomicilio::MAX_TRAMOS, TarifaDomicilio::tramos(['tramos' => $muchos]));

        // Ningún tramo válido (999 km, Bs 9999): valen los iniciales
        $this->assertSame(
            TarifaDomicilio::INICIAL['tramos'],
            TarifaDomicilio::tramos(['tramos' => [['hasta_km' => 999, 'precio' => 5], ['hasta_km' => 5, 'precio' => 9999]]]),
        );
    }

    public function test_una_tarifa_de_antes_no_se_convierte_y_se_avisa(): void
    {
        // La de base + precio por km (del 14 al 16 de noviembre)
        Ajuste::guardar(TarifaDomicilio::CLAVE, ['base' => 5, 'por_km' => 1.3, 'minimo' => 10, 'cobertura_km' => 10, 'fuera_de_zona' => 'sin_cobertura', 'factor_calle' => 1.4]);

        $c = TarifaDomicilio::config();
        $this->assertTrue(TarifaDomicilio::vieneDeAntes());
        $this->assertSame([15.0, 20.0, 25.0], array_column($c['tramos'], 'precio'));
        $this->assertSame('sin_cobertura', $c['fuera_de_zona']);
        $this->assertSame(1.4, $c['factor_calle']);

        // La de anillos (hasta el 14 de noviembre)
        Ajuste::guardar(TarifaDomicilio::CLAVE, ['anillos' => [['hasta_km' => 3, 'precio' => 10]], 'fuera_de_zona' => 'coordinar']);
        $this->assertTrue(TarifaDomicilio::vieneDeAntes());
        $this->assertSame(20.0, TarifaDomicilio::precio(5));

        // Al guardar de nuevo, deja de avisar
        TarifaDomicilio::guardar(TarifaDomicilio::config());
        $this->assertFalse(TarifaDomicilio::vieneDeAntes());
    }

    public function test_sin_ruta_por_calle_se_estima_con_la_linea_recta(): void
    {
        $oficina = config('encarbox.oficina');

        // Unos 5 km al sur en línea recta × 1,3 ≈ 6,5 km por calle: tramo de 4 a 8, Bs 20
        $s = TarifaDomicilio::sugerir($oficina['lat'] - 0.045, $oficina['lng']);
        $this->assertFalse($s['por_calle']);
        $this->assertEqualsWithDelta(round($s['km'] * 1.3, 2), $s['km_calle'], 0.02);
        $this->assertSame(20.0, $s['precio']);
        $this->assertSame(8.0, $s['tramo']['hasta_km']);

        // Muy lejos: sin precio
        $lejos = TarifaDomicilio::sugerir($oficina['lat'] - 0.2, $oficina['lng']);
        $this->assertNull($lejos['precio']);
        $this->assertNull($lejos['tramo']);
    }
}
