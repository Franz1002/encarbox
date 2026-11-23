<?php

namespace Tests\Feature;

use App\Exports\ListaEntregasExport;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * La lista de entregas en Excel (23 de noviembre, a pedido de Franz): en el Mapa de domicilios, al lado de la lista
 * para firmar, para administradores y caja. Los mismos paquetes y en el mismo orden que el PDF, una hoja por
 * repartidor, con el código, el celular, la dirección, los km, el monto, el estado y el casillero.
 */
class ListaEntregasExcelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio pagado, por entregar hoy. */
    private function pagado(?User $de, array $columnas = [], string $nombre = 'Cliente de prueba'): Package
    {
        return $this->paquete(['destinatario_nombre' => $nombre], $columnas + [
            'domicilio' => true,
            'domicilio_estado' => 'programado',
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now(),
            'domicilio_fecha' => now()->toDateString(),
            'domicilio_repartidor_id' => $de?->id,
            'domicilio_repartidor' => $de?->name,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
            'domicilio_direccion' => "Calle de prueba 10\nportón negro",
            'ubicacion' => 'B4',
        ]);
    }

    /** Baja el Excel y lo abre: [nombre de la hoja => filas]. */
    private function bajar(array $parametros = []): array
    {
        $respuesta = $this->get(route('filament.admin.domicilios.lista-entregas-excel', $parametros));
        $respuesta->assertOk();
        $this->assertStringContainsString('Encarbox-entregas-2026-11-23.xlsx', $respuesta->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', $respuesta->headers->get('cache-control'));

        $libro = IOFactory::load($respuesta->getFile()->getPathname());
        $hojas = [];
        foreach ($libro->getAllSheets() as $hoja) {
            $hojas[$hoja->getTitle()] = $hoja->toArray(null, false, false);
        }

        return $hojas;
    }

    public function test_una_hoja_por_repartidor_con_sus_paquetes(): void
    {
        $ana = $this->usuario('repartidor', ['name' => 'Ana Rojas']);
        $luis = $this->usuario('repartidor', ['name' => 'Luis Vargas']);
        $uno = $this->pagado($ana, [], 'María Fernández');
        $this->pagado($luis, ['domicilio_estado' => 'en_ruta']);
        $sinUbicacion = $this->pagado($ana, ['domicilio_lat' => null, 'domicilio_lng' => null], 'Pedro Sin Mapa');
        // Lo que no está pagado no va
        $this->pagado($ana, ['domicilio_estado' => 'esperando_pago'], 'Todavía Debe');

        $this->actingAs($this->usuario('cajero'));
        $hojas = $this->bajar();

        $this->assertSame(['Ana Rojas', 'Luis Vargas'], array_keys($hojas));
        $this->assertSame(ListaEntregasExport::ENCABEZADOS, $hojas['Ana Rojas'][0]);
        $this->assertCount(3, $hojas['Ana Rojas'], 'Los títulos y dos paquetes');

        $fila = $hojas['Ana Rojas'][1];
        $this->assertSame(1, $fila[0]);
        $this->assertSame('#' . str_pad((string) $uno->id, 4, '0', STR_PAD_LEFT), $fila[1]);
        $this->assertSame($uno->codigo, $fila[2]);
        $this->assertSame('María Fernández', $fila[3]);
        $this->assertEquals('70000001', $fila[4]);
        $this->assertSame('Calle de prueba 10 portón negro', $fila[5]);
        $this->assertIsNumeric($fila[6]);
        $this->assertEquals(15, $fila[7]);
        $this->assertSame('Por entregar', $fila[8]);
        $this->assertSame('B4', $fila[9]);

        // Sin ubicación: al final y sin número de parada, como en el PDF
        $this->assertNull($hojas['Ana Rojas'][2][0]);
        $this->assertSame($sinUbicacion->codigo, $hojas['Ana Rojas'][2][2]);
        $this->assertNull($hojas['Ana Rojas'][2][6]);

        $this->assertSame('En ruta', $hojas['Luis Vargas'][1][8]);
    }

    public function test_con_el_filtro_de_repartidor_sale_solo_la_suya(): void
    {
        $ana = $this->usuario('repartidor', ['name' => 'Ana Rojas']);
        $this->pagado($ana);
        $this->pagado($this->usuario('repartidor', ['name' => 'Luis Vargas']));

        $this->actingAs($this->usuario('admin'));

        $this->assertSame(['Ana Rojas'], array_keys($this->bajar(['fecha' => '2026-11-23', 'repartidor' => (string) $ana->id])));
    }

    public function test_sin_entregas_sale_una_hoja_vacia_con_sus_titulos(): void
    {
        $this->actingAs($this->usuario('admin'));

        $hojas = $this->bajar();

        $this->assertSame(['Sin entregas'], array_keys($hojas));
        $this->assertSame([ListaEntregasExport::ENCABEZADOS], $hojas['Sin entregas']);
    }

    public function test_el_nombre_de_la_hoja_es_valido_para_excel_y_no_se_repite(): void
    {
        $usados = [];

        $this->assertSame('Ana Rojas', ListaEntregasExport::nombreDeHoja('Ana [/] Rojas', $usados));
        $this->assertSame('ana rojas (2)', ListaEntregasExport::nombreDeHoja('ana rojas', $usados));
        $this->assertLessThanOrEqual(31, mb_strlen(ListaEntregasExport::nombreDeHoja(str_repeat('Nombre muy largo ', 5), $usados)));
    }

    public function test_el_repartidor_no_la_baja_y_sin_sesion_pide_entrar(): void
    {
        $this->get(route('filament.admin.domicilios.lista-entregas-excel'))->assertRedirect(route('filament.admin.auth.login'));

        $this->actingAs($this->usuario('repartidor'));
        $this->get(route('filament.admin.domicilios.lista-entregas-excel'))->assertForbidden();
    }

    public function test_el_boton_sale_en_el_mapa_y_no_en_mi_ruta(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $mapa = Livewire::test(MapaDomicilios::class);
        $mapa->assertSee('Excel');
        // La dirección llega en los datos de la página (con las comillas escritas como \u0022)
        $this->assertStringContainsString('lista_excel\\u0022:\\u0022http', $mapa->html());

        $this->actingAs($this->usuario('repartidor'));
        $this->assertStringContainsString('lista_excel\\u0022:null', Livewire::test(MiRuta::class)->html());
    }
}
