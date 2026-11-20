<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\Casillero;
use App\Models\Package;
use App\Services\Casilleros;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Los casilleros del mueble (App\Services\Casilleros, 19 de noviembre): cuánto ocupa cada paquete por su tarifa,
 * cómo está cada casillero contado con lo que espera, el reparto de un recibo (mismo destinatario, mismo recibo, el
 * primero con lugar, lo voluminoso a uno vacío o a PISO), la marca de lleno que se quita sola y armar el mueble.
 */
class CasillerosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un mueble chico: filas A y B, 3 columnas, PISO, 5 lugares por casillero. */
    private function armar(array $forma = []): array
    {
        $this->actingAs($this->usuario('admin', ['name' => 'Franz']));

        return Casilleros::armar($forma + ['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
    }

    /** Un paquete que espera en un casillero, con su tarifa y sus bultos. */
    private function guardado(string $casillero, float $tarifa = 3, int $bultos = 1, array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + ['ubicacion' => $casillero, 'costo_almacenaje' => $tarifa, 'bultos' => $bultos], $columnas);
    }

    private function casilleros(): array
    {
        return Casilleros::estado()['casilleros'];
    }

    private function repartir(array $paquetes): array
    {
        $estado = $this->casilleros();

        return Casilleros::repartir(
            $paquetes,
            $estado,
            Casilleros::delDestinatario(array_column($paquetes, 'telefono'), $estado),
        );
    }

    // ── Los nombres y lo que ocupa cada paquete ──────────────────────────────────────────────────

    public function test_los_casilleros_escritos_de_cualquier_forma_son_el_mismo(): void
    {
        foreach (['B12' => 'B12', 'b12' => 'B12', 'B-12' => 'B12', ' b 12 ' => 'B12', 'B012' => 'B12', 'b_4' => 'B4', 'b.4' => 'B4'] as $escrito => $codigo) {
            $this->assertSame($codigo, Casilleros::normalizar($escrito), $escrito);
        }

        $this->assertSame('PISO', Casilleros::normalizar('piso'));
        $this->assertSame('LOCAL 25', Casilleros::normalizar('  Local   25 '));
        $this->assertNull(Casilleros::normalizar('   '));
        $this->assertNull(Casilleros::normalizar(null));
    }

    public function test_lo_que_ocupa_un_paquete_sale_de_su_tarifa_y_sus_bultos(): void
    {
        $this->assertSame(1, Casilleros::lugares(3, 1));
        $this->assertSame(1, Casilleros::lugares(2.5, 1));
        $this->assertSame(2, Casilleros::lugares(5, 1));
        $this->assertSame(2, Casilleros::lugares(4, 1));
        // Con varios bultos, lo que sea más: los bultos o el tamaño
        $this->assertSame(3, Casilleros::lugares(3, 3));
        $this->assertSame(2, Casilleros::lugares(5, 2));
        $this->assertSame(3, Casilleros::lugares(5, 3));
        // Lo voluminoso ocupa el casillero entero, con los bultos que sea
        $this->assertSame(Casilleros::TODO, Casilleros::lugares(7, 1));
        $this->assertSame(Casilleros::TODO, Casilleros::lugares(7, 2));
    }

    public function test_cuanto_ocupa_cada_tarifa_se_cambia_y_queda_en_la_bitacora(): void
    {
        $this->actingAs($this->usuario('admin'));

        Casilleros::guardarConfig(['tarifas' => [['hasta' => 3, 'lugares' => 1], ['hasta' => 5, 'lugares' => 3]], 'lugares' => 6]);

        $this->assertSame(3, Casilleros::lugares(5, 1));
        $this->assertSame(6, Casilleros::config()['lugares']);

        $anotada = Bitacora::query()->where('descripcion', 'Cambió los casilleros')->sole();
        $this->assertSame([
            'Lugares por casillero: 5 → 6',
            'Cuánto ocupa cada tarifa: Hasta Bs 3: 1 lugar · Hasta Bs 5: 2 lugares · Más: el casillero entero → Hasta Bs 3: 1 lugar · Hasta Bs 5: 3 lugares · Más: el casillero entero',
        ], $anotada->lineas());

        // Guardar lo mismo no anota nada
        Casilleros::guardarConfig(['lugares' => 6]);
        $this->assertSame(1, Bitacora::query()->where('descripcion', 'Cambió los casilleros')->count());
    }

    // ── Armar el mueble ──────────────────────────────────────────────────────────────────────────

    public function test_armar_crea_los_casilleros_y_enciende_el_automatico(): void
    {
        $this->assertFalse(Casilleros::armados());
        $this->assertFalse(Casilleros::activos());

        $resultado = $this->armar();

        $this->assertSame(['A1', 'A2', 'A3', 'B1', 'B2', 'B3', 'PISO'], $resultado['crear']);
        $this->assertSame(7, Casillero::query()->count());
        $this->assertSame(Casillero::OTRO, Casillero::query()->where('codigo', 'PISO')->value('tipo'));
        $this->assertSame(['B', 3], [Casillero::query()->where('codigo', 'B3')->value('fila'), Casillero::query()->where('codigo', 'B3')->value('columna')]);
        $this->assertTrue(Casilleros::activos());
        $this->assertSame(['A', 'B'], Casilleros::config()['orden_filas']);
        $this->assertTrue(Bitacora::query()->where('area', 'ajustes')->where('descripcion', 'Armó los casilleros')->exists());
    }

    public function test_armar_pasa_a_su_forma_lo_escrito_a_mano_sin_tocar_lo_demas(): void
    {
        $escrito = $this->guardado('b-2');
        $otro = $this->guardado('Local 25');
        $entregado = $this->guardado('a-1', columnas: ['estado' => 'entregado']);
        $antes = $escrito->updated_at;

        Carbon::setTestNow('2026-11-20 10:00:00');
        $previa = Casilleros::vistaPrevia(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
        $this->assertSame([['codigo' => $escrito->codigo, 'antes' => 'b-2', 'despues' => 'B2']], $previa['reconocidos']);
        $this->assertSame([['codigo' => $otro->codigo, 'ubicacion' => 'Local 25']], $previa['fuera']);

        $this->armar();

        $this->assertSame('B2', $escrito->fresh()->ubicacion);
        // Sin tocar updated_at: Mi ruta lo mira para saber si un "No estaba" es de hoy
        $this->assertEquals($antes, $escrito->fresh()->updated_at);
        $this->assertSame('Local 25', $otro->fresh()->ubicacion);
        $this->assertSame('a-1', $entregado->fresh()->ubicacion);
        $this->assertSame([['id' => $otro->id, 'codigo' => $otro->codigo, 'ubicacion' => 'Local 25']], Casilleros::estado()['fuera']);
    }

    public function test_cambiar_el_mueble_no_quita_un_casillero_con_paquetes(): void
    {
        $this->armar();
        $this->guardado('B3');

        // La vista previa lo separa: lo vacío se quita, lo que tiene paquetes no
        $previa = Casilleros::vistaPrevia(['filas' => 'A B', 'columnas' => 2, 'otros' => 'PISO']);
        $this->assertSame(['A3'], $previa['quitar']);
        $this->assertSame(['B3'], $previa['ocupados']);

        try {
            Casilleros::armar(['filas' => 'A B', 'columnas' => 2, 'otros' => 'PISO']);
            $this->fail('Quitó un casillero con paquetes');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('saca los paquetes de B3', $e->getMessage());
        }

        $this->assertTrue(Casillero::query()->where('codigo', 'A3')->exists());

        // Vacío, sí: y se pueden sumar columnas y filas
        Casilleros::armar(['filas' => 'A B C', 'columnas' => 4, 'otros' => 'PISO, MESA']);
        $this->assertSame(14, Casillero::query()->count());
        $this->assertSame(['A', 'B', 'C'], Casilleros::config()['orden_filas']);

        // Lo que se quitaría va en el orden del mueble (C1, C2… C10), no en el alfabético (C1, C10, C2…)
        Casilleros::armar(['filas' => 'A B C', 'columnas' => 11, 'otros' => 'PISO, MESA']);
        $this->assertSame(['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C10', 'C11'], Casilleros::vistaPrevia(['filas' => 'A B', 'columnas' => 11, 'otros' => 'PISO, MESA'])['quitar']);
    }

    public function test_cambiar_el_mueble_no_deja_sin_un_otro_lugar_en_uso(): void
    {
        $this->armar(['otros' => 'PISO, MESA']);
        Casilleros::ajustarCasillero('PISO', null, false);

        try {
            Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
            $this->fail('Quitó MESA y dejó solo a PISO, que no se usa');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('PISO está en «No usar»', $e->getMessage());
        }

        $this->assertTrue(Casillero::query()->where('codigo', 'MESA')->exists());
        // La vista previa nombra el que se usa
        $this->assertSame(['MESA'], Casilleros::vistaPrevia(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO, MESA'])['otros_en_uso']);
    }

    public function test_armar_sin_cambiar_nada_no_anota_y_el_orden_de_los_otros_si(): void
    {
        $this->armar(['otros' => 'PISO, MESA']);
        $anotadas = Bitacora::query()->count();

        $this->assertTrue(Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO, MESA'])['igual']);
        $this->assertSame($anotadas, Bitacora::query()->count());

        // Dar vuelta los otros lugares sí es un cambio: queda en la bitácora
        $this->assertFalse(Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'MESA, PISO'])['igual']);
        $anotacion = Bitacora::query()->latest('id')->first();
        $this->assertSame('Cambió el mueble de casilleros', $anotacion->descripcion);
        $this->assertContains(['campo' => 'Otros lugares', 'antes' => 'PISO, MESA', 'despues' => 'MESA, PISO'], $anotacion->cambios);
    }

    public function test_armar_pide_datos_que_tengan_sentido(): void
    {
        $this->actingAs($this->usuario('admin'));

        foreach ([
            [['filas' => '', 'columnas' => 3, 'otros' => 'PISO'], 'Escribe las letras de las filas'],
            [['filas' => 'A', 'columnas' => 0, 'otros' => 'PISO'], 'Las columnas van de 1 a'],
            [['filas' => 'A', 'columnas' => 3, 'otros' => ''], 'al menos un otro lugar'],
            [['filas' => 'A', 'columnas' => 3, 'otros' => 'B4'], 'parece un casillero'],
            [['filas' => 'A', 'columnas' => 3, 'otros' => 'ESTANTE GRANDE DE ATRAS'], 'muy largo para el talón'],
        ] as [$forma, $error]) {
            try {
                Casilleros::armar($forma);
                $this->fail('Armó con ' . json_encode($forma));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($error, $e->getMessage());
            }
        }

        $this->assertFalse(Casilleros::armados());
    }

    // ── Cómo está cada casillero ─────────────────────────────────────────────────────────────────

    public function test_la_ocupacion_se_cuenta_con_lo_que_espera(): void
    {
        $this->armar();
        $this->guardado('A1', 3);
        $this->guardado('a-1', 5);
        // Lo que va en ruta guarda su lugar: si no estaba, vuelve a su casillero
        $enRuta = $this->guardado('A1', 3, columnas: ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);
        // Lo entregado y lo abandonado ya no están
        $this->guardado('A1', 3, columnas: ['estado' => 'entregado']);
        $this->guardado('A1', 3, columnas: ['estado' => 'abandonado']);
        // Lo voluminoso ocupa el casillero entero
        $this->guardado('B2', 7);

        $estado = $this->casilleros();

        $this->assertSame(4, $estado['A1']['usados']);
        $this->assertSame([$enRuta->id], $estado['A1']['en_ruta']);
        $this->assertFalse($estado['A1']['lleno']);
        $this->assertSame(5, $estado['B2']['usados']);
        $this->assertTrue($estado['B2']['lleno']);
        $this->assertSame(0, $estado['A2']['usados']);
        $this->assertNull($estado['PISO']['capacidad']);
        $this->assertFalse($estado['PISO']['lleno']);
    }

    // ── El reparto de un recibo ──────────────────────────────────────────────────────────────────

    public function test_va_junto_a_otro_paquete_del_mismo_destinatario(): void
    {
        $this->armar();
        $this->guardado('B2', datos: ['destinatario_telefono' => '+59170000001']);

        $reparto = $this->repartir([
            ['telefono' => '70000001', 'lugares' => 1, 'elegido' => Casilleros::AUTOMATICO],
        ]);

        $this->assertSame(['codigo' => 'B2', 'motivo' => 'destinatario', 'usados' => 2, 'capacidad' => 5, 'lleno' => false, 'ya_lleno' => false], $reparto[0]);
        $this->assertSame('Va a B2, junto a su otro paquete. Con este, 2 de 5.', Casilleros::porQue($reparto[0], 1));
    }

    public function test_junto_a_su_otro_paquete_es_solo_en_un_casillero(): void
    {
        // Lo suyo que espera en PISO no lleva lo chico a PISO: el "junto a" es solo en un casillero del mueble
        $this->armar();
        $this->guardado('PISO', 7, datos: ['destinatario_telefono' => '+59170000001']);
        $this->guardado('B2', datos: ['destinatario_telefono' => '+59170000001']);

        $this->assertSame(['+59170000001' => ['B2']], Casilleros::delDestinatario(['70000001'], $this->casilleros()));
    }

    public function test_lo_que_va_en_ruta_no_cuenta_como_junto_a_su_otro_paquete(): void
    {
        $this->armar();
        $this->guardado('B2', datos: ['destinatario_telefono' => '+59170000001'], columnas: ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);

        $reparto = $this->repartir([['telefono' => '70000001', 'lugares' => 1, 'elegido' => null]]);

        $this->assertSame(['A1', 'libre'], [$reparto[0]['codigo'], $reparto[0]['motivo']]);
    }

    public function test_el_recibo_va_junto_y_si_no_entra_al_primero_con_lugar(): void
    {
        $this->armar();
        $this->guardado('A1', 3, 3, ['destinatario_telefono' => '+59170000009']);

        $reparto = $this->repartir([
            ['telefono' => '70000001', 'lugares' => 2, 'elegido' => null],
            ['telefono' => '70000002', 'lugares' => 2, 'elegido' => null],
            ['telefono' => '70000003', 'lugares' => 1, 'elegido' => null],
        ]);

        // A1 tiene 3 de 5: entra uno de 2; el siguiente de 2 ya no, y va al primero con lugar; el tercero, con él
        $this->assertSame([['A1', 'libre', 5], ['A2', 'libre', 2], ['A2', 'recibo', 3]], array_map(
            fn (array $r): array => [$r['codigo'], $r['motivo'], $r['usados']],
            $reparto,
        ));
        $this->assertSame('Va a A2, con el paquete anterior de este recibo. Con este, 3 de 5.', Casilleros::porQue($reparto[2], 1));
    }

    public function test_dos_paquetes_del_mismo_destinatario_en_un_recibo_van_juntos(): void
    {
        $this->armar();

        // El segundo va con el primero (mismo recibo); el tercero ya no entra y va al siguiente; el cuarto es del
        // mismo destinatario que el primero (escrito de otra forma) y vuelve con él, aunque el anterior esté en A2
        $reparto = $this->repartir([
            ['telefono' => '70000001', 'lugares' => 2, 'elegido' => null],
            ['telefono' => '70000002', 'lugares' => 2, 'elegido' => null],
            ['telefono' => '70000003', 'lugares' => 3, 'elegido' => null],
            ['telefono' => '+59170000001', 'lugares' => 1, 'elegido' => null],
        ]);

        $this->assertSame(['A1', 'A1', 'A2', 'A1'], array_column($reparto, 'codigo'));
        $this->assertSame('destinatario', $reparto[3]['motivo']);
    }

    public function test_se_llena_en_el_orden_elegido(): void
    {
        $this->armar();
        Casilleros::guardarConfig(['orden_filas' => ['B', 'A'], 'columnas_desde' => 'fin']);

        $reparto = $this->repartir([['telefono' => null, 'lugares' => 1, 'elegido' => null]]);

        $this->assertSame('B3', $reparto[0]['codigo']);
        $this->assertSame(['B3', 'B2', 'B1', 'A3', 'A2', 'A1', 'PISO'], array_keys($this->casilleros()));
    }

    public function test_lo_voluminoso_va_a_un_casillero_vacio_o_a_piso(): void
    {
        $this->armar(['filas' => 'A', 'columnas' => 2]);
        $this->guardado('A1');

        $reparto = $this->repartir([
            ['telefono' => null, 'lugares' => Casilleros::TODO, 'elegido' => null],
            ['telefono' => null, 'lugares' => Casilleros::TODO, 'elegido' => null],
            // Lo chico que sigue no entra donde está lo voluminoso: va con el otro chico
            ['telefono' => null, 'lugares' => 1, 'elegido' => null],
        ]);

        $this->assertSame([['A2', 'libre', 5], ['PISO', 'otro', null], ['A1', 'libre', 2]], array_map(
            fn (array $r): array => [$r['codigo'], $r['motivo'], $r['usados']],
            $reparto,
        ));
        $this->assertSame('Va a A2, el primero con lugar. Ocupa el casillero entero.', Casilleros::porQue($reparto[0], Casilleros::TODO));
        $this->assertSame('Es voluminoso y no queda un casillero vacío: va a PISO.', Casilleros::porQue($reparto[1], Casilleros::TODO));
    }

    public function test_lo_voluminoso_no_va_a_un_casillero_donde_no_entra_un_contenedor(): void
    {
        $this->armar(['filas' => 'A', 'columnas' => 2]);
        Casilleros::ajustarCasillero('A1', 1, true);

        $reparto = $this->repartir([['telefono' => null, 'lugares' => Casilleros::TODO, 'elegido' => null]]);

        $this->assertSame('A2', $reparto[0]['codigo']);
    }

    public function test_lo_que_no_entra_en_ninguno_va_a_piso(): void
    {
        $this->armar(['filas' => 'A', 'columnas' => 1]);
        $this->guardado('A1', 3, 4);

        $reparto = $this->repartir([['telefono' => null, 'lugares' => 2, 'elegido' => null]]);

        $this->assertSame(['PISO', 'otro'], [$reparto[0]['codigo'], $reparto[0]['motivo']]);
        $this->assertSame('No entra en ningún casillero: va a PISO.', Casilleros::porQue($reparto[0], 2));
    }

    public function test_lo_que_no_entra_va_al_primero_que_se_escribio(): void
    {
        // "Piso o mesa" (Franz, 19 de noviembre): el sistema propone el primero que se escribió al armar
        $this->armar(['filas' => 'A', 'columnas' => 1, 'otros' => 'MESA, PISO']);
        $this->guardado('A1', 3, 5);
        $uno = [['telefono' => null, 'lugares' => 1, 'elegido' => null]];

        $this->assertSame(['MESA', 'otro'], [$this->repartir($uno)[0]['codigo'], $this->repartir($uno)[0]['motivo']]);
        $this->assertSame(['MESA', 'PISO'], Casilleros::forma()['otros']);

        // Reordenados en "Cambiar el mueble": ahora PISO
        Casilleros::armar(['filas' => 'A', 'columnas' => 1, 'otros' => 'PISO, MESA']);
        $this->assertSame('PISO', $this->repartir($uno)[0]['codigo']);
        $this->assertSame(['PISO', 'MESA'], Casilleros::forma()['otros']);
        $this->assertSame(['PISO', 'MESA'], array_keys(array_filter(Casilleros::opciones($this->casilleros(), [], null), fn (string $c): bool => in_array($c, ['PISO', 'MESA'], true), ARRAY_FILTER_USE_KEY)));
    }

    public function test_lo_que_no_entra_va_al_otro_lugar_que_se_usa(): void
    {
        // PISO es el primero, pero está apartado: va a MESA
        $this->armar(['filas' => 'A', 'columnas' => 1, 'otros' => 'PISO, MESA']);
        $this->guardado('A1', 3, 5);
        Casilleros::ajustarCasillero('PISO', null, false);

        $reparto = $this->repartir([['telefono' => null, 'lugares' => 1, 'elegido' => null]]);

        $this->assertSame(['MESA', 'otro'], [$reparto[0]['codigo'], $reparto[0]['motivo']]);
    }

    public function test_lo_elegido_a_mano_se_respeta_y_los_siguientes_van_ahi(): void
    {
        $this->armar();
        $this->guardado('B3', 3, 5);

        $reparto = $this->repartir([
            ['telefono' => null, 'lugares' => 1, 'elegido' => 'b-1'],
            ['telefono' => null, 'lugares' => 1, 'elegido' => null],
            // Elegido aunque está lleno: se avisa, no se impide
            ['telefono' => null, 'lugares' => 1, 'elegido' => 'B3'],
            ['telefono' => null, 'lugares' => 1, 'elegido' => 'Local 25'],
        ]);

        $this->assertSame([['B1', 'elegido', false], ['B1', 'recibo', false], ['B3', 'elegido', true], ['LOCAL 25', 'escrito', false]], array_map(
            fn (array $r): array => [$r['codigo'], $r['motivo'], $r['lleno']],
            $reparto,
        ));
        $this->assertSame('Lo elegiste tú. Fíjate que entre: B3 ya está lleno. Con este, 6 de 5.', Casilleros::porQue($reparto[2], 1));

        // Si tenía lugar y es este paquete el que lo pasa, no dice "ya está lleno"
        $grande = $this->repartir([['telefono' => null, 'lugares' => 2, 'elegido' => 'A1'], ['telefono' => null, 'lugares' => 5, 'elegido' => 'A1']]);
        $this->assertSame('Lo elegiste tú. Fíjate que entre: con este, A1 se pasa. Con este, 7 de 5.', Casilleros::porQue($grande[1], 5));
    }

    public function test_lo_elegido_a_mano_se_reserva_antes_que_lo_automatico(): void
    {
        // El segundo paquete se eligió a mano en A1: el primero, automático y voluminoso, no se lo lleva
        $this->armar();

        $reparto = $this->repartir([
            ['telefono' => null, 'lugares' => Casilleros::TODO, 'elegido' => null],
            ['telefono' => null, 'lugares' => 1, 'elegido' => 'A1'],
        ]);

        $this->assertSame(['A2', 'A1'], array_column($reparto, 'codigo'));
        $this->assertFalse($reparto[1]['lleno']);
    }

    public function test_esta_lleno_desde_un_paquete_no_saca_a_los_de_antes(): void
    {
        $this->armar();

        $reparto = $this->repartir([
            ['telefono' => null, 'lugares' => 1, 'elegido' => null],
            ['telefono' => null, 'lugares' => 1, 'elegido' => null, 'evitar' => ['A1']],
        ]);

        $this->assertSame(['A1', 'A2'], array_column($reparto, 'codigo'));
    }

    public function test_no_elige_uno_marcado_lleno_ni_uno_que_no_se_usa(): void
    {
        $this->armar();
        Casilleros::marcarLleno('A1');
        Casilleros::ajustarCasillero('A2', null, false);

        $reparto = $this->repartir([['telefono' => null, 'lugares' => 1, 'elegido' => null]]);

        $this->assertSame('A3', $reparto[0]['codigo']);
    }

    // ── «Está lleno» ─────────────────────────────────────────────────────────────────────────────

    public function test_esta_lleno_vale_hasta_que_sale_uno_de_los_que_habia(): void
    {
        $this->armar();
        $uno = $this->guardado('A1');
        $dos = $this->guardado('A1');

        $this->assertTrue(Casilleros::marcarLleno('A1'));
        $estado = $this->casilleros()['A1'];
        $this->assertTrue($estado['marcado'] && $estado['lleno']);
        $this->assertSame('Franz', $estado['marcado_por']);

        // Cambiar la tarifa o los bultos, o salir a ruta, no lo quita
        $uno->update(['costo_almacenaje' => 7, 'bultos' => 2]);
        $dos->forceFill(['domicilio' => true, 'domicilio_estado' => 'en_ruta'])->save();
        $this->assertTrue($this->casilleros()['A1']['marcado']);

        // Entregar uno de los que había, sí: vuelve a tener lugar
        $uno->update(['estado' => 'entregado']);
        $this->assertFalse($this->casilleros()['A1']['marcado']);
        $this->assertFalse($this->casilleros()['A1']['lleno']);
    }

    public function test_lo_que_iba_en_ruta_al_marcarlo_no_cuenta_para_la_marca(): void
    {
        $this->armar();
        $this->guardado('A1');
        // Ya había salido con el repartidor: no estaba en el casillero cuando lo miraron
        $enRuta = $this->guardado('A1', columnas: ['domicilio' => true, 'domicilio_estado' => 'en_ruta']);

        Casilleros::marcarLleno('A1');
        $this->assertNotContains($enRuta->id, Casillero::query()->where('codigo', 'A1')->value('llena_con'));

        // Se entrega a domicilio, pero del casillero no salió nada: sigue lleno
        $enRuta->update(['estado' => 'entregado']);
        $this->assertTrue($this->casilleros()['A1']['marcado']);
    }

    public function test_marcado_lleno_sin_paquetes_queda_asi_hasta_tiene_lugar(): void
    {
        $this->armar();

        Casilleros::marcarLleno('A2');
        $this->guardado('A2');
        $this->guardado('A2', columnas: ['estado' => 'entregado']);
        $this->assertTrue($this->casilleros()['A2']['marcado']);

        $this->assertTrue(Casilleros::tieneLugar('A2'));
        $this->assertFalse($this->casilleros()['A2']['marcado']);
        $this->assertFalse(Casilleros::tieneLugar('A2'));
        // Un otro lugar no se marca lleno
        $this->assertFalse(Casilleros::marcarLleno('PISO'));
    }

    // ── «Cambiar casillero» ──────────────────────────────────────────────────────────────────────

    public function test_cambiar_casillero_mueve_el_paquete_y_queda_en_la_bitacora(): void
    {
        $this->armar();
        $paquete = $this->guardado('A1');
        $antes = $paquete->updated_at;
        Carbon::setTestNow('2026-11-20 11:00:00');

        $this->assertSame(['antes' => 'A1', 'despues' => 'B2'], Casilleros::cambiar($paquete, 'b-2'));

        $this->assertSame('B2', $paquete->fresh()->ubicacion);
        $this->assertEquals($antes, $paquete->fresh()->updated_at);
        $this->assertSame(['Casillero: A1 → B2'], Bitacora::query()->where('descripcion', 'Cambió el casillero del paquete ' . $paquete->codigo)->sole()->lineas());
    }

    public function test_cambiar_casillero_marcando_lleno_el_de_antes(): void
    {
        $this->armar();
        $sale = $this->guardado('A1');
        $queda = $this->guardado('A1');

        Casilleros::cambiar($sale, 'A2', anteriorLleno: true);

        // Primero salió y después se marcó: la marca vale con lo que quedó
        $this->assertSame([$queda->id], Casillero::query()->where('codigo', 'A1')->value('llena_con'));
        $this->assertTrue($this->casilleros()['A1']['marcado']);
    }

    public function test_cambiar_casillero_solo_a_uno_del_mueble(): void
    {
        $this->armar();
        $paquete = $this->guardado('A1');
        Casilleros::ajustarCasillero('B1', null, false);

        foreach (['Z9', 'B1', ''] as $nuevo) {
            try {
                Casilleros::cambiar($paquete, $nuevo);
                $this->fail("Lo pasó a «{$nuevo}»");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Elige un casillero de la lista.', $e->getMessage());
            }
        }

        $paquete->update(['estado' => 'entregado']);
        $this->expectExceptionMessage('ya no espera en la oficina');
        Casilleros::cambiar($paquete, 'A2');
    }

    // ── Lo de cada casillero ─────────────────────────────────────────────────────────────────────

    public function test_los_lugares_de_un_casillero_y_no_usar(): void
    {
        $this->armar();

        Casilleros::ajustarCasillero('A1', 3, true);
        Casilleros::ajustarCasillero('A2', null, false);

        $estado = $this->casilleros();
        $this->assertSame(3, $estado['A1']['capacidad']);
        $this->assertSame(5, $estado['A3']['capacidad']);
        $this->assertFalse($estado['A2']['activo']);
        $this->assertSame([
            'Lugares: 5 (los de todos) → 3',
        ], Bitacora::query()->where('descripcion', 'Cambió el casillero A1')->sole()->lineas());
        $this->assertSame(['Se usa: Sí → No'], Bitacora::query()->where('descripcion', 'Cambió el casillero A2')->sole()->lineas());
    }

    public function test_las_opciones_de_la_lista(): void
    {
        $this->armar(['filas' => 'A', 'columnas' => 3]);
        $this->guardado('A1', 3, 4);
        $this->guardado('A2', 3, 5);
        Casilleros::ajustarCasillero('A3', null, false);

        $estado = $this->casilleros();
        $opciones = Casilleros::opciones($estado, array_map(fn (array $c): int => $c['usados'], $estado), 'A1');

        // Siempre en el orden del mueble, aunque se llenen: la lista nativa se queda con el puesto elegido
        $this->assertSame(['auto' => 'Automático: A1', 'A1' => 'A1 · queda 1', 'A2' => 'A2 · lleno', 'PISO' => 'PISO'], $opciones);
    }

    public function test_el_aviso_de_donde_guardarlos(): void
    {
        $this->assertSame('Guárdalos: B4 → María · C8 → Juan y Pedro', Casilleros::dondeGuardarlos([
            ['codigo' => 'B4', 'nombre' => 'María Fernández'],
            ['codigo' => 'C8', 'nombre' => 'Juan Rojas'],
            ['codigo' => 'C8', 'nombre' => 'Pedro Vargas'],
        ]));
        $this->assertSame('Guárdalo: PISO → Ana', Casilleros::dondeGuardarlos([['codigo' => 'PISO', 'nombre' => 'Ana']]));
        $this->assertSame('Guárdalos: A1 → Ana, Luis y Eva', Casilleros::dondeGuardarlos([
            ['codigo' => 'A1', 'nombre' => 'Ana'], ['codigo' => 'A1', 'nombre' => 'Luis'], ['codigo' => 'A1', 'nombre' => 'Eva'],
        ]));
    }

    public function test_en_fila_hace_lo_pedido_aunque_otro_tenga_el_candado(): void
    {
        $this->assertSame('hecho', Casilleros::enFila(fn (): string => 'hecho'));

        // Mientras trabaja, el candado es suyo (otro que llegue espera) y al terminar lo suelta
        $this->assertFalse(Casilleros::enFila(fn (): bool => Cache::lock('casilleros', 20)->get()));
        $libre = Cache::lock('casilleros', 20);
        $this->assertTrue($libre->get());
        $libre->release();

        // Si alguien se quedó con el candado, espera su turno un rato y, si no llega, sigue igual: no se traba
        config(['encarbox.casilleros.espera' => 0]);
        $candado = Cache::lock('casilleros', 20);
        $this->assertTrue($candado->get());
        $this->assertSame('igual', Casilleros::enFila(fn (): string => 'igual'));
        $candado->release();
    }

    public function test_en_lista(): void
    {
        $this->assertSame('PISO', Casilleros::enLista(['PISO']));
        $this->assertSame('PISO y MESA', Casilleros::enLista(['PISO', 'MESA']));
        $this->assertSame('6 casilleros, PISO y MESA', Casilleros::enLista(['6 casilleros', 'PISO', 'MESA']));
    }

    public function test_el_ajuste_vacio_usa_lo_de_config(): void
    {
        Ajuste::guardar(Casilleros::AJUSTE, ['lugares' => 'abc', 'tarifas' => 'nada', 'orden_filas' => 'a, b, 4']);

        $config = Casilleros::config();
        $this->assertSame(1, $config['lugares']);
        // Sin escalones, todo ocuparía el casillero entero: valen los de siempre
        $this->assertSame([['hasta' => 3.0, 'lugares' => 1], ['hasta' => 5.0, 'lugares' => 2]], $config['tarifas']);
        $this->assertSame(['A', 'B'], $config['orden_filas']);
        $this->assertFalse($config['encendido']);
        $this->assertSame(1, Casilleros::lugares(3, 1));
        $this->assertSame(0, DB::table('casilleros')->count());
    }
}
