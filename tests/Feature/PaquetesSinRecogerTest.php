<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PackageResource\Pages\PaquetesADomicilio;
use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappBaja;
use App\Services\PaquetesSinRecoger;
use App\Support\Pantalla;
use App\Support\Telefono;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El recordatorio de los 7 días sin recoger (App\Services\PaquetesSinRecoger, parte 5 del plan): el número rojo
 * de "Retiro en oficina", el filtro "7 días o más", "Escribirle" con el mensaje que aprobó Franz y
 * "Ya le escribí", que lo anota una sola vez.
 */
class PaquetesSinRecogerTest extends TestCase
{
    use RefreshDatabase;

    private User $caja;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-18 09:00:00');

        $this->caja = $this->usuario('cajero', ['name' => 'Caja de prueba']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        unset($_COOKIE[Pantalla::MARCA]);
        parent::tearDown();
    }

    /** Un paquete de "Retiro en oficina" registrado en ese momento (por defecto, hace 7 días). */
    private function enOficina(string $registrado = '2026-11-11 10:00:00', array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos, ['created_at' => Carbon::parse($registrado)] + $columnas);
    }

    /** El acceso "Retiro en oficina" del menú, armado de nuevo (cada vez cuenta otra vez). */
    private function itemOficina(): NavigationItem
    {
        return collect(PackageResource::getNavigationItems())
            ->first(fn (NavigationItem $item): bool => $item->getLabel() === 'Retiro en oficina');
    }

    public function test_el_mensaje_es_el_que_aprobo_franz(): void
    {
        // Como en el hosting, donde el enlace sale con su dirección
        URL::forceRootUrl('https://encarbox.org');
        URL::forceScheme('https');
        $paquete = $this->enOficina(datos: ['codigo' => 'ENB-K3A7UV', 'destinatario_nombre' => ' María ']);

        // El enlace al seguimiento lo agregó Franz el 18 de noviembre, con la página del seguimiento
        $this->assertSame(
            'Hola, María. Le escribimos de Encarbox: su paquete ENB-K3A7UV sigue en nuestra oficina desde el 11 de noviembre. '
            . 'Puede recogerlo de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a 17:00 y los domingos de 9:00 a 14:00, con este número de paquete y su celular. '
            . 'Si prefiere que se lo llevemos, responda a este mensaje. '
            . 'Puede ver su paquete aquí: https://encarbox.org/seguimiento/ENB-K3A7UV ¡Gracias!',
            PaquetesSinRecoger::mensaje($paquete),
        );
    }

    public function test_el_horario_del_mensaje_sale_del_horario_del_sitio(): void
    {
        config(['encarbox.sitio.horarios' => [
            ['dias' => 'Lunes a sábado', 'horas' => 'de 9:00 a 18:00'],
            ['dias' => 'Domingos', 'horas' => 'de 9:00 a 12:00'],
        ]]);

        $this->assertSame('de lunes a sábado de 9:00 a 18:00 y los domingos de 9:00 a 12:00', PaquetesSinRecoger::horario());
    }

    public function test_cumple_los_7_dias_como_la_columna_dias(): void
    {
        $seis = $this->enOficina('2026-11-12 00:00:00');
        $sieteDeNoche = $this->enOficina('2026-11-11 23:59:00');
        $ocho = $this->enOficina('2026-11-10 08:00:00');

        $this->assertSame(6, $seis->diasAlmacenaje());
        $this->assertSame(7, $sieteDeNoche->diasAlmacenaje());

        $this->assertFalse(PaquetesSinRecoger::lleva($seis));
        $this->assertTrue(PaquetesSinRecoger::lleva($sieteDeNoche));
        $this->assertTrue(PaquetesSinRecoger::lleva($ocho));

        // La consulta del menú y la del filtro cuentan lo mismo que la columna
        $this->assertEqualsCanonicalizing(
            [$sieteDeNoche->id, $ocho->id],
            PaquetesSinRecoger::filtrar(Package::query())->pluck('id')->all(),
        );
        $this->assertSame(2, PaquetesSinRecoger::cuantos());

        // A última hora del día siguiente, el de las 00:00 del 12 recién cumple
        Carbon::setTestNow('2026-11-18 23:59:59');
        $this->assertSame(2, PaquetesSinRecoger::cuantos());
        Carbon::setTestNow('2026-11-19 00:00:00');
        $this->assertSame(3, PaquetesSinRecoger::cuantos());
        $this->assertTrue(PaquetesSinRecoger::lleva($seis->fresh()));
    }

    public function test_solo_cuenta_los_que_esperan_en_la_oficina_y_a_los_que_falta_escribir(): void
    {
        $falta = $this->enOficina();
        $this->enOficina(columnas: ['domicilio' => true, 'domicilio_estado' => 'solicitado']);
        $this->enOficina(datos: ['estado' => 'entregado', 'fecha_entrega' => now()]);
        $this->enOficina(datos: ['estado' => 'abandonado']);
        $escrito = $this->enOficina(columnas: ['recordatorio_at' => now()->subDay(), 'recordatorio_por' => $this->caja->id]);

        $this->assertSame(1, PaquetesSinRecoger::cuantos());
        $this->assertTrue(PaquetesSinRecoger::falta($falta));
        $this->assertFalse(PaquetesSinRecoger::falta($escrito));
        $this->assertTrue(PaquetesSinRecoger::lleva($escrito));
    }

    public function test_el_numero_de_retiro_en_oficina_se_pone_rojo_y_vuelve_al_gris(): void
    {
        $this->actingAs($this->caja);

        $uno = $this->enOficina();
        $dos = $this->enOficina('2026-11-02 10:00:00');
        $this->enOficina('2026-11-17 10:00:00');

        $item = $this->itemOficina();
        $this->assertSame('2', $item->getBadge());
        $this->assertSame('danger', $item->getBadgeColor());
        $this->assertSame('2 paquetes llevan 7 días o más sin recoger: escríbeles por WhatsApp', $item->getBadgeTooltip());

        PaquetesSinRecoger::anotar($uno, $this->caja);
        $this->assertSame('1 paquete lleva 7 días o más sin recoger: escríbele por WhatsApp', $this->itemOficina()->getBadgeTooltip());

        // Escritos todos: el número gris de siempre, los tres que esperan en la oficina
        PaquetesSinRecoger::anotar($dos, $this->caja);
        $item = $this->itemOficina();
        $this->assertSame('3', $item->getBadge());
        $this->assertSame('gray', $item->getBadgeColor());
        $this->assertNull($item->getBadgeTooltip());
    }

    public function test_escribirle_muestra_el_mensaje_y_ya_le_escribi_anota_quien_y_cuando(): void
    {
        $this->actingAs($this->caja);
        $paquete = $this->enOficina(datos: ['codigo' => 'ENB-K3A7UV', 'destinatario_nombre' => 'María']);

        $pagina = Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionVisible('escribirle', $paquete)
            ->mountTableAction('escribirle', $paquete)
            ->assertSee('Para María, al 70000001. Lleva 7 días en la oficina.')
            ->assertSee('su paquete ENB-K3A7UV sigue en nuestra oficina desde el 11 de noviembre')
            ->assertSee('https://wa.me/59170000001?text=' . rawurlencode(PaquetesSinRecoger::mensaje($paquete)), false);

        // Los botones de la ventana, en el orden en que se usan
        $botones = $pagina->instance()->getMountedTableAction()->getVisibleModalFooterActions();
        $this->assertSame(['whatsapp', 'submit', 'cancel'], array_keys($botones));
        $this->assertSame('Escribirle por WhatsApp', $botones['whatsapp']->getLabel());
        $this->assertTrue($botones['whatsapp']->shouldOpenUrlInNewTab());
        $this->assertSame('Ya le escribí', $botones['submit']->getLabel());

        $pagina->callMountedTableAction()
            ->assertNotified('Anotado: le escribiste a María');

        $paquete->refresh();
        $this->assertEquals(now(), $paquete->recordatorio_at);
        $this->assertSame($this->caja->id, $paquete->recordatorio_por);
        $this->assertSame('Le escribió Caja de prueba el 18 de noviembre a las 09:00', PaquetesSinRecoger::escrito($paquete, conHora: true));
        $this->assertSame(0, PaquetesSinRecoger::cuantos());

        // Un solo recordatorio: ya no vuelve a ofrecerlo, y la lista dice quién le escribió
        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionHidden('escribirle', $paquete)
            ->assertSee('Le escribió Caja de prueba el 18 de noviembre');

        Carbon::setTestNow('2026-11-30 09:00:00');
        $this->assertFalse(PaquetesSinRecoger::falta($paquete->fresh()));
        $this->assertSame(0, PaquetesSinRecoger::cuantos());
    }

    public function test_antes_de_los_7_dias_no_se_ofrece(): void
    {
        $this->actingAs($this->caja);
        $nuevo = $this->enOficina('2026-11-12 18:00:00');

        Livewire::test(PaquetesEnOficina::class)->assertTableActionHidden('escribirle', $nuevo);

        // Ni llamando a anotar directamente
        $this->assertFalse(PaquetesSinRecoger::anotar($nuevo, $this->caja));
        $this->assertNull($nuevo->fresh()->recordatorio_at);
    }

    public function test_si_otra_persona_le_escribio_con_la_ventana_abierta_no_la_pisa(): void
    {
        $socio = $this->usuario('admin', ['name' => 'Socio']);
        $this->actingAs($this->caja);
        $paquete = $this->enOficina(datos: ['destinatario_nombre' => 'María']);

        $pagina = Livewire::test(PaquetesEnOficina::class)->mountTableAction('escribirle', $paquete);

        Carbon::setTestNow('2026-11-18 09:05:00');
        $this->assertTrue(PaquetesSinRecoger::anotar($paquete, $socio));

        // Si la ventana se vuelve a dibujar, ya dice quién le escribió y solo queda cerrarla
        $abierta = Livewire::test(PaquetesEnOficina::class)
            ->mountTableAction('escribirle', $paquete)
            ->assertSee('Le escribió Socio el 18 de noviembre a las 09:05. No hace falta escribirle otra vez.');
        $this->assertSame(['cancel'], array_keys($abierta->instance()->getMountedTableAction()->getVisibleModalFooterActions()));

        // Y si se toca "Ya le escribí" en la ventana de antes, no pisa a quien se adelantó
        $pagina->callMountedTableAction()
            ->assertNotified('No hizo falta anotarlo');

        $paquete->refresh();
        $this->assertSame($socio->id, $paquete->recordatorio_por);
        $this->assertSame('Le escribió Socio el 18 de noviembre a las 09:05', PaquetesSinRecoger::escrito($paquete, conHora: true));
    }

    public function test_avisa_si_pidio_no_recibir_avisos(): void
    {
        $this->actingAs($this->caja);
        $paquete = $this->enOficina();
        WhatsappBaja::create(['telefono' => '59170000001', 'origen' => 'boton']);

        Livewire::test(PaquetesEnOficina::class)
            ->mountTableAction('escribirle', $paquete)
            ->assertSee('Pidió no recibir avisos por WhatsApp');
    }

    public function test_el_filtro_7_dias_o_mas_y_el_boton_que_lo_pone(): void
    {
        $this->actingAs($this->caja);
        $falta = $this->enOficina();
        $escrito = $this->enOficina('2026-11-05 10:00:00', columnas: ['recordatorio_at' => now(), 'recordatorio_por' => $this->caja->id]);
        $nuevo = $this->enOficina('2026-11-17 10:00:00');

        $pagina = Livewire::test(PaquetesEnOficina::class)
            ->assertCanSeeTableRecords([$falta, $escrito, $nuevo])
            ->assertActionVisible('sin_recoger');

        // Su número es el del menú: a cuántos falta escribirles
        $this->assertSame(1, $pagina->instance()->getAction('sin_recoger')->getBadge());

        $pagina
            ->assertActionHasUrl('sin_recoger', PaquetesEnOficina::getUrl(['tableFilters' => ['sin_recoger' => ['isActive' => true]]]))
            ->filterTable('sin_recoger')
            ->assertCanSeeTableRecords([$falta, $escrito])
            ->assertCanNotSeeTableRecords([$nuevo])
            // Con el filtro puesto, el botón ya no hace falta
            ->assertActionHidden('sin_recoger');

        // Sin nadie a quien escribirle no aparece; en las otras secciones, nunca
        PaquetesSinRecoger::anotar($falta, $this->caja);
        Livewire::test(PaquetesEnOficina::class)->assertActionHidden('sin_recoger');
        $this->enOficina('2026-11-01 10:00:00');
        Livewire::test(PaquetesADomicilio::class)->assertActionHidden('sin_recoger');
    }

    public function test_en_el_celular_la_tarjeta_tambien_dice_quien_le_escribio(): void
    {
        $this->actingAs($this->caja);
        $_COOKIE[Pantalla::MARCA] = '1';
        $escrito = $this->enOficina(columnas: ['recordatorio_at' => now(), 'recordatorio_por' => $this->caja->id]);
        $falta = $this->enOficina(datos: ['destinatario_telefono' => '+59170000002']);

        Livewire::test(PaquetesEnOficina::class)
            ->assertSet('comoTarjetas', true)
            ->assertSee('Le escribió Caja de prueba el 18 de noviembre')
            ->assertTableActionVisible('escribirle', $falta)
            ->assertTableActionHidden('escribirle', $escrito);
    }

    public function test_el_detalle_dice_si_falta_o_quien_le_escribio(): void
    {
        $this->actingAs($this->caja);
        $paquete = $this->enOficina();

        Livewire::test(PaquetesEnOficina::class)
            ->mountTableAction('view', $paquete)
            ->assertSee('Todavía no se le escribió');

        PaquetesSinRecoger::anotar($paquete, $this->caja);

        Livewire::test(PaquetesEnOficina::class)
            ->mountTableAction('view', $paquete)
            ->assertSee('Le escribió Caja de prueba el 18 de noviembre a las 09:00');
    }

    public function test_el_repartidor_no_llega_a_la_lista(): void
    {
        $this->actingAs($this->usuario('repartidor'));
        $this->enOficina();

        $this->get(PaquetesEnOficina::getUrl())->assertForbidden();
    }

    public function test_el_numero_para_whatsapp(): void
    {
        $this->assertSame('59170000001', Telefono::paraWhatsapp('+59170000001'));
        // Uno viejo, guardado con los 8 dígitos
        $this->assertSame('59170000001', Telefono::paraWhatsapp('7000 0001'));
        $this->assertSame('5491123456789', Telefono::paraWhatsapp('+54 9 11 2345-6789'));
        $this->assertNull(Telefono::paraWhatsapp(''));
        $this->assertNull(Telefono::paraWhatsapp(null));

        $paquete = $this->enOficina(datos: ['destinatario_telefono' => '+59170000003']);
        $this->assertSame(
            'https://wa.me/59170000003?text=' . rawurlencode(PaquetesSinRecoger::mensaje($paquete)),
            PaquetesSinRecoger::enlace($paquete),
        );
    }
}
