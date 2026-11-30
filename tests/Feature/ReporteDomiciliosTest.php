<?php

namespace Tests\Feature;

use App\Filament\Pages\MiRuta;
use App\Filament\Widgets\Domicilios\EntregasPorDiaChart;
use App\Filament\Widgets\Domicilios\MapaEntregas;
use App\Filament\Widgets\Domicilios\PorDistancia;
use App\Filament\Widgets\Domicilios\PorRepartidor;
use App\Filament\Widgets\Domicilios\ResumenStats;
use App\Models\DistanciaCalle;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\Recojo;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Recojos;
use App\Services\ReporteDomicilios;
use App\Services\RutaPorCalle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El reporte de domicilios (parte 6 del plan), como lo aprobó Franz el 18 de noviembre: para un período, los
 * entregados, lo cobrado por domicilios (sin el almacenaje y con las devoluciones restadas), cuántos llegaron el
 * día que se le dijo al cliente y cuántos "no estaba"; por repartidor, por distancia, por día y en el mapa. Solo
 * para administradores. "No estaba" se anota desde ese día, con cuándo y quién.
 */
class ReporteDomiciliosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caja;

    private User $juan;

    private User $zulema;

    protected function setUp(): void
    {
        parent::setUp();
        // Un miércoles a media mañana: "este mes" va del 1 al 18 de noviembre
        Carbon::setTestNow('2026-11-18 10:00:00');

        $this->admin = $this->usuario('admin', ['name' => 'Admin de prueba']);
        $this->caja = $this->usuario('cajero', ['name' => 'Caja de prueba']);
        $this->juan = $this->usuario('repartidor', ['name' => 'Juan Pérez']);
        $this->zulema = $this->usuario('repartidor', ['name' => 'Zulema Rojas']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio entregado: quién, cuándo, el día que se le dijo al cliente, el monto y dónde lo pidió. */
    private function entregado(User $por, string $cuando, ?string $dia, float $monto, ?array $donde = [-17.39, -66.16]): Package
    {
        return $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_monto' => $monto,
            'domicilio_pagado_at' => Carbon::parse($cuando)->subDay(),
            'domicilio_fecha' => $dia,
            'domicilio_lat' => $donde[0] ?? null,
            'domicilio_lng' => $donde[1] ?? null,
            'estado' => 'entregado',
            'entregado_por' => $por->id,
            'fecha_entrega' => $cuando,
        ]);
    }

    private function cobro(string $cuando, float $monto, string $tipo = 'domicilio'): void
    {
        Movimiento::create(['fecha' => $cuando, 'tipo' => $tipo, 'monto' => $monto, 'metodo' => 'qr', 'concepto' => 'Entrega a domicilio']);
    }

    /**
     * Noviembre, con lo de octubre que no tiene que contar:
     * - A (Juan): el día que se le dijo, cerca de la oficina, Bs 15.
     * - B (Juan): un día después, Bs 20. En línea recta queda en el primer tramo, pero su ruta por calle guardada
     *   (6,2 km) es del segundo: cuenta la ruta.
     * - C (Zulema): sin día y sin ubicación, Bs 25.
     * - F (Zulema): un día antes, lejos (más de 12 km), Bs 30.
     *
     * @return array<string, Package>
     */
    private function noviembre(): array
    {
        $paquetes = [
            'A' => $this->entregado($this->juan, '2026-11-10 11:00:00', '2026-11-10', 15, [-17.3900, -66.1600]),
            // Con más decimales que la ruta guardada (5): se busca redondeada, como se guardó
            'B' => $this->entregado($this->juan, '2026-11-12 16:00:00', '2026-11-11', 20, [-17.3700012, -66.1500041]),
            'C' => $this->entregado($this->zulema, '2026-11-15 09:30:00', null, 25, null),
            'F' => $this->entregado($this->zulema, '2026-11-16 12:00:00', '2026-11-17', 30, [-17.2500, -66.0500]),
            // Octubre: el período anterior
            'D' => $this->entregado($this->juan, '2026-10-30 10:00:00', '2026-10-30', 15),
        ];

        $oficina = config('encarbox.oficina');
        DistanciaCalle::create([
            'desde' => number_format($oficina['lat'], 5, '.', '') . ',' . number_format($oficina['lng'], 5, '.', ''),
            'lat' => -17.37,
            'lng' => -66.15,
            'metros' => 6200,
            'segundos' => 900,
        ]);

        // Una entrega en la oficina y un domicilio que todavía no se entregó: no son del reporte
        $this->paquete([], ['estado' => 'entregado', 'entregado_por' => $this->caja->id, 'fecha_entrega' => '2026-11-12 10:00:00']);
        $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_monto' => 15, 'domicilio_fecha' => '2026-11-18']);

        // "No estaba": uno de Zulema en noviembre y uno de Juan en octubre
        $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'no_estaba', 'domicilio_no_estaba_at' => '2026-11-14 15:00:00', 'domicilio_no_estaba_por' => $this->zulema->id]);
        $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'no_estaba', 'domicilio_no_estaba_at' => '2026-10-20 15:00:00', 'domicilio_no_estaba_por' => $this->juan->id]);

        // Recojos: uno de Zulema en noviembre; uno pendiente y uno de octubre no cuentan
        $recogido = Recojos::programar(Vendedor::anotar('70000099', 'Tienda Sol'), '2026-11-16', $this->zulema->id, null, $this->admin);
        Recojos::recoger($recogido, $this->zulema);
        Recojo::query()->whereKey($recogido->id)->update(['recogido_at' => '2026-11-16 10:00:00']);
        Recojos::programar(Vendedor::anotar('70000098', 'Bazar Luna'), '2026-11-18', $this->juan->id, null, $this->admin);
        $viejo = Recojos::programar(Vendedor::anotar('70000097', 'Ropa Mía'), '2026-10-25', $this->juan->id, null, $this->admin);
        Recojos::recoger($viejo, $this->juan);
        Recojo::query()->whereKey($viejo->id)->update(['recogido_at' => '2026-10-25 10:00:00']);

        // La caja: los domicilios cobrados y una devolución (en negativo); el almacenaje y octubre no cuentan
        $this->cobro('2026-11-09 10:00:00', 15);
        $this->cobro('2026-11-11 10:00:00', 20);
        $this->cobro('2026-11-11 10:00:00', 3, 'registro');
        $this->cobro('2026-11-14 10:00:00', 25);
        $this->cobro('2026-11-15 10:00:00', 30);
        $this->cobro('2026-11-16 10:00:00', -15);
        $this->cobro('2026-10-29 10:00:00', 18);

        return $paquetes;
    }

    public function test_los_numeros_del_periodo(): void
    {
        $p = $this->noviembre();
        $desde = Carbon::parse('2026-11-01');
        $hasta = Carbon::parse('2026-11-18');

        $this->assertSame(
            ['entregados' => 4, 'cobrado' => 75.0, 'con_dia' => 3, 'a_tiempo' => 2, 'no_estaba' => 1],
            ReporteDomicilios::resumen($desde, $hasta)
        );

        // Zulema primero: las mismas entregas que Juan, y además un recojo (el nombre no decide). "Cobrado": el domicilio de sus entregas
        $this->assertSame([
            ['usuario' => 'Zulema Rojas', 'entregas' => 2, 'no_estaba' => 1, 'recojos' => 1, 'cobrado' => 55.0],
            ['usuario' => 'Juan Pérez', 'entregas' => 2, 'no_estaba' => 0, 'recojos' => 0, 'cobrado' => 35.0],
        ], ReporteDomicilios::porRepartidor($desde, $hasta)->all());

        $this->assertSame([
            ['tramo' => 'Hasta 4 km', 'entregas' => 1, 'cobrado' => 15.0],
            ['tramo' => 'De 4 a 8 km', 'entregas' => 1, 'cobrado' => 20.0],
            ['tramo' => 'De 8 a 12 km', 'entregas' => 0, 'cobrado' => 0.0],
            ['tramo' => 'Más de 12 km', 'entregas' => 1, 'cobrado' => 30.0],
            ['tramo' => 'Sin ubicación', 'entregas' => 1, 'cobrado' => 25.0],
        ], ReporteDomicilios::porDistancia($desde, $hasta));

        $this->assertSame(['2026-11-10' => 1, '2026-11-12' => 1, '2026-11-15' => 1, '2026-11-16' => 1], ReporteDomicilios::entregasPorDia($desde, $hasta)->all());
        $this->assertSame(['2026-11-14' => 1], ReporteDomicilios::noEstabaPorDia($desde, $hasta)->all());

        // El mapa: los que tienen ubicación, los más nuevos primero, sin nombres ni celulares
        $puntos = ReporteDomicilios::puntos($desde, $hasta);
        $this->assertSame([$p['F']->codigo, $p['B']->codigo, $p['A']->codigo], array_map(fn (array $x): string => explode(' · ', $x['titulo'])[0], $puntos));
        $this->assertSame(['lat' => -17.39, 'lng' => -66.16, 'titulo' => $p['A']->codigo . ' · 10 de noviembre · Bs 15'], $puntos[2]);
        $this->assertStringNotContainsString('Cliente de prueba', json_encode($puntos));

        // Octubre: lo suyo
        $this->assertSame(
            ['entregados' => 1, 'cobrado' => 18.0, 'con_dia' => 1, 'a_tiempo' => 1, 'no_estaba' => 1],
            ReporteDomicilios::resumen(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))
        );
    }

    public function test_no_cuenta_el_cobro_de_un_paquete_de_prueba_que_se_borro_y_se_anulo(): void
    {
        // Lo que pasó el 24 de noviembre: un domicilio de prueba cobrado por QR, después el paquete se borró y su cobro
        // se anuló con un ajuste (no con un movimiento de domicilio)
        $prueba = $this->paquete(['destinatario_telefono' => '+59170000077']);
        Movimiento::create(['fecha' => '2026-11-10 18:59', 'tipo' => 'domicilio', 'monto' => 15, 'metodo' => 'qr', 'codigo' => $prueba->codigo, 'package_id' => $prueba->id, 'concepto' => 'Entrega a domicilio (pagada por adelantado)']);
        $codigo = $prueba->codigo;
        $prueba->delete();
        Movimiento::create(['fecha' => '2026-11-11 09:42', 'tipo' => 'ajuste', 'monto' => -15, 'metodo' => 'qr', 'codigo' => $codigo, 'concepto' => "Anulado: se borró el paquete {$codigo}"]);

        // Uno de verdad, que sí cuenta
        $this->cobro('2026-11-12 10:00', 12);

        // Y un paquete borrado sin anulación: esa plata entró, sigue contando
        $otro = $this->paquete(['destinatario_telefono' => '+59170000078']);
        Movimiento::create(['fecha' => '2026-11-13 10:00', 'tipo' => 'domicilio', 'monto' => 20, 'metodo' => 'efectivo', 'codigo' => $otro->codigo, 'package_id' => $otro->id, 'concepto' => 'Entrega a domicilio']);
        $otro->delete();

        $resumen = ReporteDomicilios::resumen(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-18'));
        $this->assertSame(32.0, $resumen['cobrado']);

        // Solo el día del cobro de prueba: nada, aunque la anulación sea del día siguiente
        $this->assertSame(0.0, ReporteDomicilios::resumen(Carbon::parse('2026-11-10'), Carbon::parse('2026-11-10'))['cobrado']);
    }

    public function test_la_ruta_guardada_manda_sobre_la_estimada(): void
    {
        $this->noviembre();

        $this->assertSame([], RutaPorCalle::guardadas([]));
        $this->assertSame(
            [RutaPorCalle::clave(-17.37, -66.15) => ['km' => 6.2, 'minutos' => 15]],
            RutaPorCalle::guardadas([[-17.37, -66.15], [-17.39, -66.16]])
        );
    }

    public function test_cada_parte_del_reporte_en_la_pagina(): void
    {
        $p = $this->noviembre();
        $this->actingAs($this->admin);
        $filtros = ['filters' => ['periodo' => 'mes']];

        Livewire::test(ResumenStats::class, $filtros)
            ->assertSee([
                'Domicilios · 01/11/2026 al 18/11/2026',
                'Entregados a domicilio', '+300% vs. período anterior',
                'Cobrado por domicilios', 'Bs 75', 'En la caja, sin el almacenaje y con las devoluciones restadas',
                'Entregados a tiempo', '2 de 3', '1 llegó después del día que se le dijo',
                // Este mes empezó antes de que se anotara "No estaba": se dice
                'No estaba', 'Se anotan desde el 18 de noviembre',
            ]);

        Livewire::test(EntregasPorDiaChart::class, $filtros)->assertSee('Por día');

        Livewire::test(PorDistancia::class, $filtros)
            ->assertSeeInOrder(['Hasta 4 km', 'De 4 a 8 km', 'De 8 a 12 km', 'Más de 12 km', 'Sin ubicación']);

        Livewire::test(PorRepartidor::class, $filtros)
            ->assertSeeInOrder(['Zulema Rojas', '2', '1', '1', 'Bs 55', 'Juan Pérez', '2', '0', '0', 'Bs 35', 'Total', '4', '1', '1', 'Bs 90']);

        Livewire::test(MapaEntregas::class, $filtros)
            ->assertSee(['3 entregas, donde las pidió el cliente.', '1 sin ubicación no está en el mapa.', $p['A']->codigo]);

        // El mes anterior: otros números
        Livewire::test(ResumenStats::class, ['filters' => ['periodo' => 'mes_anterior']])
            ->assertSee(['Domicilios · 01/10/2026 al 31/10/2026', 'Bs 18', '1 de 1', 'Todos el día que se le dijo al cliente']);

        // Sin nada que mostrar
        $hoy = ['filters' => ['periodo' => 'hoy']];
        Livewire::test(PorDistancia::class, $hoy)->assertSee('Sin domicilios entregados en este período.');
        Livewire::test(PorRepartidor::class, $hoy)->assertSee('Sin domicilios ni recojos en este período.');
        Livewire::test(MapaEntregas::class, $hoy)->assertSee('Sin entregas con ubicación en este período.');
        Livewire::test(ResumenStats::class, $hoy)->assertSee(['El día que se le dijo al cliente', 'Ninguno en este período']);
    }

    public function test_no_estaba_dice_que_parte_de_las_salidas_fue(): void
    {
        // Una semana después de que se empezara a anotar: 3 entregas y 1 "no estaba" son 4 salidas
        Carbon::setTestNow('2026-11-25 18:00:00');
        $this->entregado($this->juan, '2026-11-20 10:00:00', '2026-11-20', 15);
        $this->entregado($this->juan, '2026-11-21 10:00:00', '2026-11-21', 15);
        $this->entregado($this->zulema, '2026-11-24 10:00:00', '2026-11-24', 20);
        $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'no_estaba', 'domicilio_no_estaba_at' => '2026-11-22 11:00:00', 'domicilio_no_estaba_por' => $this->zulema->id]);

        $this->actingAs($this->admin);
        Livewire::test(ResumenStats::class, ['filters' => ['periodo' => 'rango', 'desde' => '2026-11-19', 'hasta' => '2026-11-25']])
            ->assertSee(['25% de las salidas', '3 de 3'])
            ->assertDontSee('Se anotan desde');

        // Desde el día en que se empezó a anotar, ya no falta nada
        $this->assertTrue(ReporteDomicilios::noEstabaIncompleto(Carbon::parse('2026-11-17')));
        $this->assertFalse(ReporteDomicilios::noEstabaIncompleto(Carbon::parse('2026-11-18')));

        // Todos cerca y con ubicación: ni "Más de 12 km" ni "Sin ubicación"
        $this->assertSame(
            ['Hasta 4 km', 'De 4 a 8 km', 'De 8 a 12 km'],
            array_column(ReporteDomicilios::porDistancia(Carbon::parse('2026-11-19'), Carbon::parse('2026-11-25')), 'tramo')
        );
    }

    public function test_por_repartidor_primero_los_que_mas_entregaron(): void
    {
        // Alberto entregó menos pero recogió más: va después de Juan
        $alberto = $this->usuario('repartidor', ['name' => 'Alberto Soria']);
        $this->entregado($this->juan, '2026-11-18 09:00:00', '2026-11-18', 15);
        $this->entregado($this->juan, '2026-11-18 09:30:00', '2026-11-18', 15);
        $this->entregado($alberto, '2026-11-18 09:45:00', '2026-11-18', 15);

        foreach (['70000099', '70000098'] as $celular) {
            $recojo = Recojos::programar(Vendedor::anotar($celular, 'Tienda ' . $celular), '2026-11-18', $alberto->id, null, $this->admin);
            Recojos::recoger($recojo, $alberto);
        }

        $this->assertSame(
            ['Juan Pérez', 'Alberto Soria'],
            ReporteDomicilios::porRepartidor(today(), today())->pluck('usuario')->all()
        );
    }

    public function test_no_estaba_queda_anotado_con_cuando_y_quien(): void
    {
        $paquete = $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now()->subDay(),
            'domicilio_fecha' => '2026-11-18',
            'domicilio_repartidor_id' => $this->juan->id,
            'domicilio_repartidor' => $this->juan->name,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);

        Carbon::setTestNow('2026-11-18 11:40:00');
        $this->actingAs($this->juan);
        Livewire::test(MiRuta::class)->call('noEstaba', $paquete->id)->assertNotified('Marcado: no estaba');

        $paquete->refresh();
        $this->assertSame(
            ['no_estaba', '2026-11-18 11:40:00', $this->juan->id],
            [$paquete->domicilio_estado, $paquete->domicilio_no_estaba_at->toDateTimeString(), (int) $paquete->domicilio_no_estaba_por]
        );
        $this->assertSame(['2026-11-18' => 1], ReporteDomicilios::noEstabaPorDia(today(), today())->all());
    }

    public function test_el_administrador_lo_tiene_en_el_menu_y_lo_abre(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/mapa-domicilios')->assertOk()->assertSee('Reporte de domicilios');
        $this->get('/admin/reporte-domicilios')->assertOk()->assertSee(['Reporte de domicilios', 'Período']);
    }

    // En una prueba, el menú se arma con la primera página que se abre: por eso caja va en una prueba aparte
    public function test_caja_y_el_repartidor_no_ven_el_reporte(): void
    {
        $this->actingAs($this->caja);
        $this->get('/admin/mapa-domicilios')->assertOk()->assertDontSee('Reporte de domicilios');
        $this->get('/admin/reporte-domicilios')->assertForbidden();

        $this->actingAs($this->juan);
        $this->get('/admin/reporte-domicilios')->assertForbidden();
    }
}
