<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Vendedor;
use App\Services\ReporteVendedora;
use App\Services\ResumenDelMes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * El reporte del mes en la página de una vendedora y sus descargas (22 de diciembre, a pedido de Franz, 1A y 2A): los
 * números, la comparación, las semanas, sus clientes, los que esperan, el PDF y el Excel.
 */
class ReporteVendedoraTest extends TestCase
{
    use RefreshDatabase;

    private Vendedor $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 15:00:00'); // un martes
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol')->fresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dejo(string $cuando, string $cliente, string $celular, array $columnas = []): Package
    {
        return $this->paquete(
            ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'destinatario_nombre' => $cliente, 'destinatario_telefono' => $celular],
            $columnas + ['created_at' => Carbon::parse($cuando)],
        );
    }

    private function entregado(string $cuando, bool $domicilio = false): array
    {
        return ['estado' => 'entregado', 'fecha_entrega' => Carbon::parse($cuando), 'domicilio' => $domicilio];
    }

    /** Diciembre: 7 paquetes, 4 entregados. Noviembre: 3 hasta el día 22 y 1 después. */
    private function unMes(): void
    {
        $this->dejo('2026-12-01 10:00', 'Ana Rojas', '71234501', $this->entregado('2026-12-02 18:00') + ['remitente_pago' => 3, 'remitente_pago_metodo' => 'qr']);
        $this->dejo('2026-12-03 10:00', 'Ana Rojas', '71234501', $this->entregado('2026-12-03 17:00'));
        $this->dejo('2026-12-09 10:00', 'Ana R.', '71234501', $this->entregado('2026-12-14 09:00'));
        $this->dejo('2026-12-10 10:00', 'Rosa Quispe', '71234502', $this->entregado('2026-12-11 12:00', true));
        $this->dejo('2026-12-13 23:30', 'Luis Vargas', '71234503');
        $this->dejo('2026-12-21 10:00', 'Rosa Quispe', '71234502');
        $this->dejo('2026-12-22 09:00', 'Carla Soto', '71234504', ['domicilio' => true, 'domicilio_estado' => 'programado']);

        foreach (['2026-11-02', '2026-11-15', '2026-11-22', '2026-11-23'] as $dia) {
            $this->dejo("{$dia} 12:00", 'De Noviembre', '71234509', $this->entregado("{$dia} 18:00"));
        }

        // De otra tienda
        $this->paquete(['remitente_telefono' => '70000098', 'destinatario_nombre' => 'De Otra Tienda'], ['created_at' => Carbon::parse('2026-12-10 10:00')]);
    }

    public function test_los_numeros_del_mes_y_la_comparacion_hasta_el_mismo_dia(): void
    {
        $this->unMes();
        $r = ReporteVendedora::de($this->vendedor, now());

        $this->assertSame([7, 4, 57, 3, 3, 1], [$r['dejados'], $r['entregados'], $r['porcentaje'], $r['por_entregar'], $r['en_oficina'], $r['a_domicilio']]);
        $this->assertSame([3.0, 1], [$r['pagado'], $r['pagados']]);
        // Contra noviembre hasta el 22 (3), no contra el mes entero (4)
        $this->assertSame('4 más que en noviembre hasta el día 22', $r['comparacion']);
        // En la oficina: 1, 0 y 5 días. El domicilio no cuenta
        $this->assertSame(2.0, $r['dias']);
        $this->assertSame('2 días', ReporteVendedora::enDias($r['dias']));

        // Noviembre ya terminó: entero, y sin octubre no se compara
        $nov = ReporteVendedora::de($this->vendedor, Carbon::parse('2026-11-05'));
        $this->assertSame([4, 100, null], [$nov['dejados'], $nov['porcentaje'], $nov['comparacion']]);
        $this->assertSame('el mismo día', ReporteVendedora::enDias($nov['dias']));
    }

    public function test_las_semanas_suman_el_mes_y_las_del_mes_en_curso_llegan_hasta_hoy(): void
    {
        $this->unMes();
        $r = ReporteVendedora::de($this->vendedor, now());

        $this->assertSame([
            ['texto' => 'Del 1 al 6', 'dejados' => 2, 'entregados' => 2],
            // El del domingo 13 a las 23:30 es de esta semana
            ['texto' => 'Del 7 al 13', 'dejados' => 3, 'entregados' => 2],
            ['texto' => 'Del 14 al 20', 'dejados' => 0, 'entregados' => 0],
            ['texto' => 'Del 21 al 27', 'dejados' => 2, 'entregados' => 0],
        ], $r['semanas']);

        $nov = ReporteVendedora::de($this->vendedor, Carbon::parse('2026-11-01'))['semanas'];
        $this->assertSame(['El 1', 'Del 2 al 8', 'Del 9 al 15', 'Del 16 al 22', 'Del 23 al 29', 'El 30'], array_column($nov, 'texto'));
        $this->assertSame(4, array_sum(array_column($nov, 'dejados')));
    }

    public function test_sus_mejores_clientes_y_los_que_esperan(): void
    {
        $this->unMes();
        // Una devolución que le guardamos va a su propio celular: no es una clienta
        $this->dejo('2026-12-05 10:00', 'Tienda Sol', '70000099', $this->entregado('2026-12-06 10:00'));
        $this->dejo('2026-12-05 11:00', 'Tienda Sol', '70000099', $this->entregado('2026-12-06 10:00'));
        $r = ReporteVendedora::de($this->vendedor, now());

        // Uno por celular, con el último nombre; quien tiene uno solo no está
        $this->assertSame([['nombre' => 'Ana R.', 'paquetes' => 3], ['nombre' => 'Rosa Quispe', 'paquetes' => 2]], $r['clientes']);

        // El que más lleva primero; el que va a domicilio lo coordinamos nosotros
        $this->assertSame([['Luis Vargas', 'Espera hace 9 días', true], ['Rosa Quispe', 'Espera desde ayer', false]],
            array_map(fn (array $e): array => [$e['paquete']->destinatario_nombre, $e['texto'], $e['recordar']], $r['por_atender']));
    }

    public function test_su_pagina_muestra_el_reporte_y_deja_elegir_el_mes(): void
    {
        $this->unMes();
        $miMes = fn (string $busca = ''): string => Str::after((string) $this->get('/v/' . $this->vendedor->enlace . $busca)->assertOk()->getContent(), 'data-seccion="mes"');

        $html = $miMes();
        foreach (['Diciembre, hasta hoy', '4 ya se entregaron (57%)', 'Semana por semana', 'Esperan a su cliente', 'Recordarle', 'Sus mejores clientes',
            'Todos los paquetes del mes (7)', 'Bs 3', "/reporte/2026-12.pdf", "/reporte/2026-12.xlsx"] as $texto) {
            $this->assertStringContainsString($texto, $html);
        }
        foreach (['7123450', 'De Otra Tienda', 'De Noviembre'] as $no) {
            $this->assertStringNotContainsString($no, $html);
        }

        $html = $miMes('?reporte=2026-11');
        $this->assertStringContainsString('De Noviembre', $html);
        $this->assertStringContainsString('/reporte/2026-11.pdf', $html);
        // Uno que no puede elegir, o cualquier cosa: el de siempre
        foreach (['?reporte=2020-01', '?reporte=hola', '?reporte[]=2026-11'] as $busca) {
            $this->assertStringContainsString('Diciembre, hasta hoy', $miMes($busca));
        }
    }

    public function test_si_este_mes_no_dejo_nada_muestra_el_ultimo_y_si_nunca_dejo_lo_dice(): void
    {
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()->assertSee('Cuando nos deje paquetes, aquí verá su reporte');

        $this->dejo('2026-10-05 10:00', 'Ana Rojas', '71234501');
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()->assertSee('/reporte/2026-10.pdf', false);
        $this->get('/v/' . $this->vendedor->enlace . '?reporte=2026-12')->assertOk()->assertSee('Todavía no nos dejó paquetes este mes.');
    }

    public function test_el_pdf_y_el_excel_solo_con_su_enlace_y_sin_celulares(): void
    {
        $this->unMes();
        $base = '/v/' . $this->vendedor->enlace . '/reporte/';

        $pdf = $this->get($base . '2026-12.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertDownload('Reporte-tienda-sol-2026-12.pdf');
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        $html = view('pdf.reporte-vendedora', ['vendedor' => $this->vendedor, 'r' => ReporteVendedora::de($this->vendedor, now())])->render();
        $this->assertStringContainsString('Luis Vargas', $html);
        $this->assertStringNotContainsString('7123450', $html);

        $this->get($base . '2020-01.pdf')->assertNotFound();
        $this->get('/v/' . str_repeat('A', 20) . '/reporte/2026-12.pdf')->assertNotFound();
        $this->assertDatabaseHas('accesos', ['tipo' => 'vendedor_fallido']);
    }

    public function test_en_el_excel_un_nombre_que_parece_formula_es_texto(): void
    {
        $this->unMes();
        $this->dejo('2026-12-22 10:00', '=HYPERLINK("http://malo.example","Ana")', '71234505', ['descripcion' => '+591 algo']);

        $libro = IOFactory::load($this->get('/v/' . $this->vendedor->enlace . '/reporte/2026-12.xlsx')->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertSame(['Resumen', 'Paquetes'], $libro->getSheetNames());

        $hoja = $libro->getSheetByName('Paquetes');
        $this->assertSame(9, $hoja->getHighestRow());
        $this->assertSame(DataType::TYPE_STRING, $hoja->getCell('C2')->getDataType());
        $this->assertStringStartsWith('=HYPERLINK', (string) $hoja->getCell('C2')->getValue());
        $this->assertSame(8, (int) $libro->getSheetByName('Resumen')->getCell('B4')->getValue());

        $todo = json_encode([$hoja->toArray(), $libro->getSheetByName('Resumen')->toArray()]);
        $this->assertStringNotContainsString('7123450', $todo);
    }

    public function test_cuenta_lo_mismo_que_el_resumen_que_manda_la_oficina(): void
    {
        $this->unMes();
        $this->dejo('2026-12-02 10:00', 'Fuera de Plazo', '71234506', ['estado' => 'abandonado']);
        $this->dejo('2026-12-02 11:00', 'Se Devolvio', '71234507', ['estado' => 'devuelto', 'devuelto_at' => Carbon::parse('2026-12-04 10:00')]);
        $r = ReporteVendedora::de($this->vendedor, now());

        foreach (ResumenDelMes::de($this->vendedor, now()) as $que => $cuanto) {
            if (is_int($cuanto) || is_float($cuanto)) {
                $this->assertSame($cuanto, $r[$que], $que);
            }
        }

        $this->assertSame([9, 1, 1], [$r['dejados'], $r['vencidos'], $r['devueltos']]);
        $this->get('/v/' . $this->vendedor->enlace)->assertSeeInOrder(['Pasaron el plazo de custodia', '1', 'Se los devolvimos', '1', 'Almacenaje que pagó al dejarlos', 'Bs 3']);
    }
}
