<?php

namespace Tests\Feature;

use App\Filament\Pages\MiRuta;
use App\Filament\Resources\AccesoResource\Pages\ListAccesos;
use App\Models\Acceso;
use App\Models\Package;
use App\Models\PosicionRepartidor;
use App\Models\User;
use App\Services\CobroDomicilio;
use App\Services\SeguimientoPaquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El seguimiento del paquete en la web (parte 5 del plan): sin cuenta, con el número de paquete y los últimos
 * 4 dígitos del celular. Que no muestre nada sin esos datos (ni montos, nombres o celulares del cliente con
 * ellos), el freno a quien prueba números, el registro de accesos, cada estado en palabras del cliente, el mapa
 * en camino y el enlace en los mensajes.
 */
class SeguimientoPaqueteTest extends TestCase
{
    use RefreshDatabase;

    private User $repartidor;

    protected function setUp(): void
    {
        parent::setUp();
        // Miércoles 18 de noviembre de 2026
        Carbon::setTestNow('2026-11-18 10:00:00');

        $this->repartidor = $this->usuario('repartidor', ['name' => 'Ana Pérez', 'celular' => '+59171112233']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un paquete de la cliente "Clienta Secreta", registrado el 11 de noviembre a las 10:30. */
    private function suyo(array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + [
            'codigo' => 'ENB-K3A7UV',
            'destinatario_nombre' => 'Clienta Secreta',
            'destinatario_telefono' => '+59171234567',
        ], ['created_at' => Carbon::parse('2026-11-11 10:30:00')] + $columnas);
    }

    /** Un domicilio ya pagado, en el estado que se pida. */
    private function domicilio(string $estado, array $columnas = []): Package
    {
        return $this->suyo([], $columnas + [
            'domicilio' => true,
            'domicilio_estado' => $estado,
            'domicilio_monto' => 15,
            'domicilio_almacenaje' => 3,
            'domicilio_pagado_at' => Carbon::parse('2026-11-17 16:30:00'),
            'domicilio_fecha' => '2026-11-19',
            'domicilio_lat' => -17.3801,
            'domicilio_lng' => -66.1502,
            'domicilio_direccion' => 'Calle Secreta 123',
            'domicilio_repartidor_id' => $this->repartidor->id,
        ]);
    }

    private function consultar(?string $codigo, ?string $digitos): TestResponse
    {
        return $this->post('/seguimiento', ['codigo' => $codigo, 'digitos' => $digitos]);
    }

    /** Lo que ve quien ya acertó los 4 dígitos. */
    private function ver(Package $paquete): TestResponse
    {
        $this->consultar($paquete->codigo, '4567')->assertRedirect('/seguimiento/' . $paquete->codigo);

        return $this->get('/seguimiento/' . $paquete->codigo)->assertOk();
    }

    public function test_sin_los_4_digitos_no_se_ve_nada_del_paquete(): void
    {
        $paquete = $this->domicilio('en_ruta');

        // El enlace de los mensajes trae el número escrito; falta el celular
        $this->get('/seguimiento/ENB-K3A7UV')
            ->assertOk()
            ->assertSee('value="ENB-K3A7UV"', false)
            ->assertSee('Últimos 4 dígitos de su celular')
            ->assertDontSee('En camino')
            ->assertDontSee('Clienta Secreta')
            ->assertDontSee('71234567')
            ->assertDontSee('Ana');

        $this->get('/seguimiento?paquete=enb-k3a7uv')->assertOk()->assertSee('value="ENB-K3A7UV"', false);

        // Ni el mapa en vivo, y un número que no existe se ve igual que uno que sí
        $this->get('/seguimiento/ENB-K3A7UV/en-vivo')->assertNotFound();
        $this->get('/seguimiento/ENB-ZZZZZZ')->assertOk()->assertSee('value="ENB-ZZZZZZ"', false);
        $this->assertNull($paquete->fresh()->recordatorio_at);
    }

    public function test_con_los_4_digitos_ve_su_paquete_sin_montos_ni_datos_del_cliente(): void
    {
        $paquete = $this->suyo();

        $respuesta = $this->ver($paquete)
            ->assertSee('Lo esperamos en la oficina')
            ->assertSee('Recibido en la oficina')
            ->assertSee('11 de noviembre, 10:30')
            ->assertSee('Desde el 11 de noviembre')
            ->assertSee(config('encarbox.sitio.direccion'))
            ->assertDontSee('Clienta Secreta')
            ->assertDontSee('71234567')
            ->assertDontSee('Bs ');

        // No queda guardado en el navegador ni en un buscador
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $respuesta->headers->get('X-Robots-Tag'));

        $this->assertDatabaseHas('accesos', ['tipo' => 'seguimiento', 'detalle' => 'Paquete ENB-K3A7UV', 'sospechoso' => false]);
    }

    /** «¿Dónde está mi paquete?» en el inicio (22 de diciembre, 1A): el mismo camino, y si hay un error sigue en el seguimiento. */
    public function test_el_inicio_lleva_el_formulario_del_seguimiento(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('¿Dónde está mi paquete?')
            ->assertSee('action="' . route('seguimiento.consultar') . '"', false)
            ->assertSee('name="codigo"', false)
            ->assertSee('name="digitos"', false);

        $this->from('/')->post('/seguimiento', ['codigo' => 'ENB-ZZZZZZ', 'digitos' => '1234'])
            ->assertRedirect(route('seguimiento'))
            ->assertSessionHasErrors('codigo');
    }

    public function test_una_pagina_abierta_hace_horas_no_muestra_el_error_en_ingles(): void
    {
        // En las pruebas Laravel no comprueba el token de los formularios: aquí sí, como en el hosting
        $this->app['env'] = 'local';

        $this->from('/')->post('/seguimiento', ['codigo' => 'ENB-K3A7UV', 'digitos' => '4567'])
            ->assertRedirect(route('seguimiento'))
            ->assertSessionHasErrors('digitos');
        $this->get('/seguimiento')->assertSee('value="ENB-K3A7UV"', false)->assertSee('La página estuvo abierta mucho rato');

        // Lo demás sigue igual: sin el token, no pasa
        $this->post('/vendedores/solicitud')->assertStatus(419);
    }

    public function test_el_numero_se_puede_escribir_como_sea(): void
    {
        $this->suyo();

        $this->consultar(' k3a7uv ', '4567')->assertRedirect('/seguimiento/ENB-K3A7UV');
        $this->consultar('enb k3a7uv', '45 67')->assertRedirect('/seguimiento/ENB-K3A7UV');
        // Una sola dirección por paquete
        $this->get('/seguimiento/enb-k3a7uv')->assertRedirect('/seguimiento/ENB-K3A7UV');
    }

    public function test_con_datos_equivocados_no_dice_si_el_paquete_existe_y_queda_anotado(): void
    {
        $this->suyo();
        $mensaje = 'No encontramos un paquete con esos datos. Revise el número de paquete y los últimos 4 dígitos del celular.';

        $this->consultar('ENB-K3A7UV', '0000')->assertRedirect('/seguimiento')->assertSessionHasErrors(['codigo' => $mensaje]);
        $this->consultar('ENB-ZZZZZZ', '4567')->assertRedirect('/seguimiento')->assertSessionHasErrors(['codigo' => $mensaje]);

        $this->get('/seguimiento/ENB-K3A7UV')->assertDontSee('Lo esperamos en la oficina');
        $this->assertSame(2, Acceso::query()->where('tipo', 'seguimiento_fallido')->count());
        $this->assertDatabaseHas('accesos', ['tipo' => 'seguimiento_fallido', 'detalle' => 'Paquete ENB-ZZZZZZ']);
    }

    public function test_lo_mal_escrito_no_cuenta_como_intento(): void
    {
        $this->consultar('ABC', '4567')->assertSessionHasErrors(['codigo' => 'Escriba el número de paquete como aparece en su mensaje: ENB- y 6 letras o números.']);
        $this->consultar('ENB-K3A7UV', '45')->assertSessionHasErrors(['digitos' => 'Escriba los últimos 4 dígitos de su celular.']);

        $this->assertSame(0, Acceso::query()->count());

        // Un campo mandado como lista no rompe nada
        $this->post('/seguimiento', ['codigo' => ['ENB-K3A7UV'], 'digitos' => ['4567']])->assertSessionHasErrors(['codigo', 'digitos']);
        $this->get('/seguimiento?paquete[]=ENB-K3A7UV')->assertOk();
    }

    public function test_diez_consultas_fallidas_frenan_la_conexion_quince_minutos(): void
    {
        $paquete = $this->suyo();

        foreach (range(1, SeguimientoPaquete::INTENTOS) as $intento) {
            $this->consultar('ENB-K3A7UV', '0000');
        }

        // Frenado: ni con los datos correctos, y se anota una sola vez aunque insista
        $this->consultar('ENB-K3A7UV', '4567')->assertRedirect('/seguimiento')
            ->assertSessionHasErrors(['codigo' => 'Hizo muchos intentos. Por seguridad, espere 15 minutos y vuelva a intentar.']);
        $this->consultar('ENB-K3A7UV', '4567');
        $this->assertSame(1, Acceso::query()->where('tipo', 'seguimiento_frenado')->where('sospechoso', true)->count());
        $this->assertFalse(SeguimientoPaquete::puedeVer($paquete));

        // Desde el quinto fallo seguido, cada uno es sospechoso y dice por qué
        $quinto = Acceso::query()->where('tipo', 'seguimiento_fallido')->orderBy('id')->skip(4)->first();
        $this->assertTrue($quinto->sospechoso);
        $this->assertSame('Paquete ENB-K3A7UV. Van 5 consultas fallidas seguidas desde esta conexión en la última hora.', $quinto->detalle);
        $this->assertFalse(Acceso::query()->where('tipo', 'seguimiento_fallido')->orderBy('id')->first()->sospechoso);

        // Pasado el freno, entra; y acertar después de tantos fallos es sospechoso
        Carbon::setTestNow('2026-11-18 10:16:00');
        $this->consultar('ENB-K3A7UV', '4567')->assertRedirect('/seguimiento/ENB-K3A7UV');
        $acierto = Acceso::query()->where('tipo', 'seguimiento')->first();
        $this->assertTrue($acierto->sospechoso);
        $this->assertSame('Paquete ENB-K3A7UV. Acertó después de 11 consultas fallidas seguidas desde esta conexión en la última hora.', $acierto->detalle);
    }

    /** Quien ya tiene un número y prueba los 4 dígitos desde muchas conexiones (23 de diciembre). */
    public function test_treinta_fallos_de_un_mismo_paquete_lo_frenan_hasta_manana_desde_cualquier_conexion(): void
    {
        $paquete = $this->suyo();
        $otro = $this->paquete(['codigo' => 'ENB-B2B2B2', 'destinatario_telefono' => '+59171234567']);
        $desde = fn (int $ip, string $codigo, string $digitos): TestResponse => $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$ip}"])->consultar($codigo, $digitos);

        // Nueve por conexión: ninguna llega a su propio freno
        foreach (range(0, SeguimientoPaquete::INTENTOS_PAQUETE - 1) as $i) {
            $this->assertFalse(SeguimientoPaquete::paqueteFrenado('ENB-K3A7UV'));
            $desde(1 + intdiv($i, 9), 'ENB-K3A7UV', '0000');
            // Uno que no existe se frena igual: el freno no dice cuáles son de verdad
            $desde(101 + intdiv($i, 9), 'ENB-ZZZZZZ', '0000');
        }

        $aviso = ['codigo' => 'Por seguridad, hoy no se puede consultar este número de paquete aquí. Escríbanos por WhatsApp y le decimos cómo va, o vuelva a intentar mañana.'];
        $desde(50, 'ENB-K3A7UV', '4567')->assertRedirect('/seguimiento')->assertSessionHasErrors($aviso);
        $desde(51, 'ENB-ZZZZZZ', '4567')->assertSessionHasErrors($aviso);
        $this->assertFalse(SeguimientoPaquete::puedeVer($paquete));

        // Una vez por número, con la conexión de quien probaba; el dueño que llega después no queda como sospechoso
        $frenos = Acceso::query()->where('tipo', 'seguimiento_frenado')->orderBy('id')->get();
        $this->assertSame(['10.0.0.4', '10.0.0.104'], $frenos->pluck('ip')->all());
        $this->assertStringStartsWith('Paquete ENB-K3A7UV. 30 consultas fallidas hoy', $frenos[0]->detalle);
        $this->assertSame(0, Acceso::query()->where('ip', '10.0.0.50')->count());

        // Los demás paquetes se consultan como siempre
        $desde(50, 'ENB-B2B2B2', '4567')->assertRedirect('/seguimiento/ENB-B2B2B2');
        $this->assertTrue(SeguimientoPaquete::puedeVer($otro));

        // Al día siguiente, también
        Carbon::setTestNow('2026-11-19 00:01:00');
        $desde(50, 'ENB-K3A7UV', '4567')->assertRedirect('/seguimiento/ENB-K3A7UV');
    }

    public function test_quien_ya_abrio_su_paquete_lo_sigue_viendo_aunque_lo_frenen(): void
    {
        $this->suyo();
        $this->consultar('ENB-K3A7UV', '4567')->assertRedirect('/seguimiento/ENB-K3A7UV');

        foreach (range(1, SeguimientoPaquete::INTENTOS_PAQUETE) as $i) {
            SeguimientoPaquete::falloDelPaquete('ENB-K3A7UV');
        }

        $this->assertTrue(SeguimientoPaquete::paqueteFrenado('ENB-K3A7UV'));
        $this->get('/seguimiento/ENB-K3A7UV')->assertOk()->assertSee('Lo esperamos en la oficina');
    }

    public function test_los_fallos_del_seguimiento_no_se_suman_a_los_del_inicio_de_sesion(): void
    {
        $this->suyo();

        foreach (range(1, 6) as $intento) {
            $this->consultar('ENB-K3A7UV', '0000');
        }

        $this->assertSame(0, Acceso::fallosRecientes('127.0.0.1'));
        $this->assertSame(6, Acceso::fallosRecientes('127.0.0.1', ['seguimiento_fallido', 'seguimiento_frenado'], 'seguimiento'));
    }

    public function test_cada_estado_en_palabras_del_cliente(): void
    {
        $estado = fn (Package $p): array => SeguimientoPaquete::estado($p->fresh());

        $programado = $estado($this->domicilio('programado'));
        $this->assertSame('Pago confirmado', $programado['titulo']);
        $this->assertSame('Lo entregaremos el jueves 19 de noviembre en la dirección que nos indicó.', $programado['texto']);
        $this->assertSame(['Recibido en la oficina', 'Pago confirmado', 'En camino', 'Entregado'], array_column($programado['pasos'], 'titulo'));
        $this->assertSame(['hecho', 'hecho', 'falta', 'falta'], array_column($programado['pasos'], 'estado'));
        $this->assertSame('17 de noviembre, 16:30', $programado['pasos'][1]['detalle']);
        $this->assertSame('El jueves 19 de noviembre', $programado['pasos'][2]['detalle']);
        $this->assertFalse($programado['mapa']);
        Package::query()->delete();

        // Un cobro vencido se ve igual que uno que espera el pago: al cliente no se le habla de plazos
        foreach (['esperando_pago', 'vencido'] as $cobro) {
            $pago = $estado($this->domicilio($cobro, ['domicilio_pagado_at' => null]));
            $this->assertSame('Esperando su pago', $pago['titulo']);
            $this->assertStringNotContainsString('venc', json_encode($pago, JSON_UNESCAPED_UNICODE));
            // Antes del pago el día de entrega es tentativo: no se dice
            $this->assertStringNotContainsString('19 de noviembre', json_encode($pago, JSON_UNESCAPED_UNICODE));
            Package::query()->delete();
        }

        $comprobante = $estado($this->domicilio('esperando_pago', ['domicilio_pagado_at' => null, 'domicilio_comprobante_at' => now()]));
        $this->assertSame('Revisando su pago', $comprobante['titulo']);
        Package::query()->delete();

        $porCobrar = $estado($this->domicilio('solicitado', ['domicilio_pagado_at' => null]));
        $this->assertSame('Preparando su entrega', $porCobrar['titulo']);
        $this->assertStringNotContainsString('19 de noviembre', json_encode($porCobrar, JSON_UNESCAPED_UNICODE));
        Package::query()->delete();

        // Tocó "Quiero domicilio" y todavía no mandó su ubicación: el paquete aún no está marcado como domicilio
        $ubicacion = $estado($this->suyo([], ['domicilio_estado' => 'esperando_ubicacion']));
        $this->assertSame('Falta su ubicación', $ubicacion['titulo']);
        Package::query()->delete();

        $noEstaba = $estado($this->domicilio('no_estaba'));
        $this->assertSame('No lo encontramos', $noEstaba['titulo']);
        $this->assertSame('aviso', $noEstaba['pasos'][2]['estado']);
        $this->assertNull($noEstaba['actualizar']);
        Package::query()->delete();

        $entregado = $estado($this->suyo(['estado' => 'entregado', 'fecha_entrega' => Carbon::parse('2026-11-17 15:20:00')]));
        $this->assertSame('Entregado', $entregado['titulo']);
        $this->assertSame('Se entregó en nuestra oficina el 17 de noviembre a las 15:20.', $entregado['texto']);
        $this->assertSame(['hecho', 'hecho', 'hecho'], array_column($entregado['pasos'], 'estado'));
        Package::query()->delete();

        $llevado = $this->domicilio('entregado', ['domicilio_en_ruta_at' => Carbon::parse('2026-11-17 09:40:00')]);
        $llevado->forceFill(['estado' => 'entregado', 'fecha_entrega' => Carbon::parse('2026-11-17 11:05:00')])->save();
        $aDomicilio = $estado($llevado);
        $this->assertSame('Lo entregamos el 17 de noviembre a las 11:05.', $aDomicilio['texto']);
        $this->assertSame('17 de noviembre, 09:40', $aDomicilio['pasos'][2]['detalle']);
        Package::query()->delete();

        // Un domicilio viejo, cargado a mano, sin la hora del pago: igual fue a domicilio
        $aMano = $this->domicilio('entregado', ['domicilio_pagado_at' => null]);
        $aMano->forceFill(['estado' => 'entregado', 'fecha_entrega' => Carbon::parse('2026-11-17 11:05:00')])->save();
        $this->assertSame('Lo entregamos el 17 de noviembre a las 11:05.', $estado($aMano)['texto']);
        $this->assertCount(4, $estado($aMano)['pasos']);
        Package::query()->delete();

        $abandonado = $estado($this->suyo(['estado' => 'abandonado']));
        $this->assertSame('Pasó el plazo de custodia', $abandonado['titulo']);
    }

    public function test_en_camino_muestra_a_quien_lo_lleva_el_mapa_y_se_actualiza(): void
    {
        $paquete = $this->domicilio('en_ruta', ['domicilio_en_ruta_at' => Carbon::parse('2026-11-18 09:40:00')]);
        PosicionRepartidor::query()->insert([
            'user_id' => $this->repartidor->id, 'lat' => -17.3912, 'lng' => -66.1571, 'exactitud' => 15,
            'created_at' => now()->subMinutes(2), 'updated_at' => now()->subMinutes(2),
        ]);

        $this->ver($paquete)
            ->assertSee('En camino')
            ->assertSee('Ana lo está llevando a la dirección que nos indicó.')
            ->assertSee('Desde las 09:40')
            ->assertSee('Llamar a Ana')
            ->assertSee('tel:+59171112233', false)
            ->assertSee('https://wa.me/59171112233', false)
            ->assertSee('js/mapa-encarbox.js', false)
            // Sin la dirección escrita ni el apellido de quien lo lleva
            ->assertDontSee('Calle Secreta')
            ->assertDontSee('Pérez')
            ->assertDontSee('Bs ');

        $vivo = $this->get('/seguimiento/ENB-K3A7UV/en-vivo')->assertOk()->json();
        $this->assertSame(SeguimientoPaquete::SEGUNDOS_EN_RUTA, $vivo['actualizar']);
        $this->assertSame(['lat' => -17.3801, 'lng' => -66.1502], $vivo['destino']);
        $this->assertSame(-17.3912, $vivo['repartidor']['lat']);
        $this->assertSame(120, $vivo['repartidor']['hace']);
        $this->assertSame('09:58', $vivo['repartidor']['hora']);

        // Al entregarlo cambia la versión: la página abierta se recarga sola
        $paquete->forceFill(['estado' => 'entregado', 'fecha_entrega' => now()])->save();
        $despues = $this->get('/seguimiento/ENB-K3A7UV/en-vivo')->json();
        $this->assertNotSame($vivo['version'], $despues['version']);
        $this->assertNull($despues['repartidor']);
        $this->assertNull($despues['actualizar']);
    }

    public function test_una_ubicacion_de_hace_mas_de_12_horas_ya_no_se_muestra(): void
    {
        $this->domicilio('en_ruta');
        PosicionRepartidor::query()->insert([
            'user_id' => $this->repartidor->id, 'lat' => -17.3912, 'lng' => -66.1571, 'exactitud' => 15,
            'created_at' => now()->subHours(13), 'updated_at' => now()->subHours(13),
        ]);

        $this->ver(Package::query()->first())->assertSee('Todavía no vemos dónde va');
        $vivo = $this->get('/seguimiento/ENB-K3A7UV/en-vivo')->json();
        $this->assertNull($vivo['repartidor']);
        $this->assertNotNull($vivo['destino']);
    }

    public function test_el_mapa_va_solo_mientras_va_en_camino(): void
    {
        $this->ver($this->domicilio('programado'))
            ->assertSee('Pago confirmado')
            ->assertDontSee('js/mapa-encarbox.js', false);

        $vivo = $this->get('/seguimiento/ENB-K3A7UV/en-vivo')->json();
        $this->assertNull($vivo['destino']);
        $this->assertNull($vivo['repartidor']);
        $this->assertSame(SeguimientoPaquete::SEGUNDOS_PREPARANDO, $vivo['actualizar']);
    }

    public function test_salir_a_ruta_anota_la_hora(): void
    {
        $paquete = $this->domicilio('programado', ['domicilio_fecha' => '2026-11-18']);
        $this->actingAs($this->repartidor);

        Livewire::test(MiRuta::class)->call('salirARuta');

        $paquete->refresh();
        $this->assertSame('en_ruta', $paquete->domicilio_estado);
        $this->assertSame('2026-11-18 10:00:00', (string) $paquete->domicilio_en_ruta_at);
    }

    public function test_el_pago_confirmado_lleva_el_enlace(): void
    {
        $paquete = $this->domicilio('programado');

        $this->assertStringContainsString(
            "en la dirección que nos indicó.\n\nPuede seguir su paquete aquí: http://localhost/seguimiento/ENB-K3A7UV\n\n",
            CobroDomicilio::mensajePagoConfirmado($paquete),
        );
    }

    public function test_el_registro_de_accesos_muestra_las_consultas_de_la_web(): void
    {
        $this->suyo();
        $this->consultar('ENB-K3A7UV', '4567');
        $this->consultar('ENB-K3A7UV', '0000');

        $super = $this->usuario('admin');
        $super->forceFill(['superusuario' => true])->save();
        $this->actingAs($super->fresh());

        Livewire::test(ListAccesos::class)
            ->assertSee('Consultó un paquete en la web')
            ->assertSee('Seguimiento: datos equivocados')
            ->assertSee('Seguimiento en la web')
            ->assertSee('Paquete ENB-K3A7UV');
    }
}
