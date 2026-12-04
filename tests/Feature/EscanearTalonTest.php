<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Http\Middleware\CabecerasSeguridad;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Services\TicketTermico;
use App\Support\CodigoEscaneado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Escanear el talón en Entregar paquete: con la cámara ("Escanear", que llama a escaneado()) o con un lector USB,
 * que escribe en el buscador. Sirven el QR del talón (REF-0457) y el del ticket (ENB-K3A7UV). Cada uno encuentra
 * solo lo que puede abrir, y para entregar se sigue pidiendo el celular del destinatario.
 */
class EscanearTalonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Lo que dice el QR del talón de un paquete, el mismo que imprime TicketTermico: "REF-0457". */
    private function talon(Package $paquete): string
    {
        return TicketTermico::qrDelTalon($paquete);
    }

    /** Un domicilio pagado y en camino, de un repartidor. */
    private function enRuta(User $repartidor, string $telefono, ?string $codigo = null): Package
    {
        return $this->paquete(array_filter(['destinatario_telefono' => $telefono, 'codigo' => $codigo]), [
            'domicilio' => true,
            'domicilio_estado' => 'en_ruta',
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now(),
            'almacenaje_pagado' => 3,
            'domicilio_fecha' => now()->toDateString(),
            'domicilio_repartidor_id' => $repartidor->id,
            'domicilio_repartidor' => $repartidor->name,
        ]);
    }

    public function test_la_camara_lee_el_talon_y_abre_el_paquete(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $pantalla = Livewire::test(EntregaPaquete::class)
            ->call('escaneado', $this->talon($paquete))
            ->assertReturned(['ok' => true])
            ->assertSet('busqueda', $this->talon($paquete))
            ->assertNotNotified();

        $this->assertSame($paquete->id, $pantalla->get('paquete')?->id);
    }

    public function test_la_camara_lee_el_ticket_del_destinatario(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $pantalla = Livewire::test(EntregaPaquete::class)
            ->call('escaneado', $paquete->codigo)
            ->assertReturned(['ok' => true])
            ->assertSet('busqueda', $paquete->codigo);

        $this->assertSame($paquete->id, $pantalla->get('paquete')?->id);
    }

    public function test_la_camara_lee_el_ticket_con_el_enlace_del_seguimiento(): void
    {
        // Desde el 3 de diciembre el QR del ticket es el enlace del seguimiento, para que el cliente abra el sitio
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();
        $qr = $paquete->qrDelTicket();

        $this->assertSame(url('/seguimiento/' . $paquete->codigo), $qr);

        $pantalla = Livewire::test(EntregaPaquete::class)
            ->call('escaneado', $qr)
            ->assertReturned(['ok' => true])
            ->assertSet('busqueda', $paquete->codigo);

        $this->assertSame($paquete->id, $pantalla->get('paquete')?->id);
    }

    public function test_el_ticket_del_destinatario_no_dice_el_casillero(): void
    {
        // Desde el 4 de diciembre, a pedido de Franz: el ticket es para el cliente, el casillero es de la oficina
        $paquete = $this->paquete(['ubicacion' => 'MOSTRADORX']);

        $html = view('pdf.ticket', ['package' => $paquete, 'qrBase64' => ''])->render();

        $this->assertStringContainsString($paquete->codigo, $html);
        $this->assertStringNotContainsString('Ubicación', $html);
        $this->assertStringNotContainsString('MOSTRADORX', $html);
    }

    public function test_un_qr_que_no_es_de_encarbox_no_cambia_nada(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $abierto = $this->paquete();

        // Con un paquete ya abierto y el celular a medio escribir: el QR de otra cosa no lo cierra ni borra nada
        $pantalla = Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $abierto->id)
            ->set('telefonoVerificacion', '7000')
            ->call('escaneado', 'https://encarbox.org/v/Ab3dEf7hJk9mNp2qRs4t')
            ->assertReturned(['ok' => false])
            ->assertSet('busqueda', $abierto->codigo)
            ->assertSet('telefonoVerificacion', '7000')
            ->assertNotNotified();

        $this->assertSame($abierto->id, $pantalla->get('paquete')?->id);
        // Ni se vuelve a dibujar la página: la cámara sigue mirando y no hay nada que cambiar
        $this->assertArrayNotHasKey('html', $pantalla->effects);
        $this->assertArrayHasKey('html', $pantalla->call('escaneado', $abierto->codigo)->effects);

        // El QR de otro negocio, aunque diga "REF" y el número de un paquete en el medio, tampoco: la cámara lee el QR
        // entero, y el del talón dice solo "REF-0457"
        Livewire::test(EntregaPaquete::class)
            ->call('escaneado', 'PEDIDO-' . $this->talon($abierto))
            ->assertReturned(['ok' => false])
            ->call('escaneado', 'https://tienda.example/p?' . $this->talon($abierto))
            ->assertReturned(['ok' => false])
            ->assertSet('paquete', null)
            ->assertNotNotified();

        // Lo que no es texto (un pedido armado a mano) tampoco
        Livewire::test(EntregaPaquete::class)
            ->call('escaneado', ['REF-0001'])
            ->assertReturned(['ok' => false])
            ->call('escaneado')
            ->assertReturned(['ok' => false])
            ->assertSet('paquete', null);
    }

    public function test_un_talon_o_un_ticket_que_no_existe_lo_avisa(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $this->paquete();

        // Es de Encarbox (la cámara se cierra), pero no hay ese paquete: el aviso de siempre
        Livewire::test(EntregaPaquete::class)
            ->call('escaneado', 'REF-9999')
            ->assertReturned(['ok' => true])
            ->assertSet('paquete', null)
            ->assertNotified('No se encontró ningún paquete con ese código');

        Livewire::test(EntregaPaquete::class)
            ->call('escaneado', 'ENB-ZZZZZZ')
            ->assertReturned(['ok' => true])
            ->assertSet('paquete', null)
            ->assertNotified('No se encontró ningún paquete con ese código');
    }

    public function test_un_lector_usb_con_otro_teclado_tambien_sirve(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();
        $numero = substr($this->talon($paquete), 4); // "0457"
        $codigo = substr($paquete->codigo, 4);       // "K3A7UV"

        // Lo que escribe el lector, seguido de Enter. Con la página recién abierta, el buscador ya dice "ENB-"
        $leidos = [
            "REF'{$numero}" => $this->talon($paquete),
            "REF?{$numero}" => $this->talon($paquete),
            "ENB-REF-{$numero}" => $this->talon($paquete),
            "ENB-REF'{$numero}" => $this->talon($paquete),
            "ENB'{$codigo}" => $paquete->codigo,
            "ENB-ENB-{$codigo}" => $paquete->codigo,
            "ENB-ENB'{$codigo}" => $paquete->codigo,
            strtolower($paquete->codigo) => $paquete->codigo,
        ];

        foreach ($leidos as $leido => $queda) {
            $pantalla = Livewire::test(EntregaPaquete::class)
                ->set('busqueda', $leido)
                ->call('buscar')
                ->assertSet('busqueda', $queda)
                ->assertNotNotified();

            $this->assertSame($paquete->id, $pantalla->get('paquete')?->id, "No encontró el paquete con «{$leido}»");
        }
    }

    public function test_lo_del_lector_con_la_ventana_abierta_llega_como_dato_de_buscar(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $leido = $this->paquete();
        $otro = $this->paquete(['destinatario_telefono' => '+59170000002']);

        // Con la ventana de "Escanear" abierta, lo que escribe el lector va como dato: gana a lo que diga el buscador
        // (la respuesta de una lectura de la cámara que estaba en camino lo pudo cambiar)
        $pantalla = Livewire::test(EntregaPaquete::class)
            ->set('busqueda', $otro->codigo)
            ->call('buscar', "REF'" . substr($this->talon($leido), 4))
            ->assertSet('busqueda', $this->talon($leido));
        $this->assertSame($leido->id, $pantalla->get('paquete')?->id);

        // Lo que no es texto no cambia nada: se busca lo que dice el buscador
        $pantalla = Livewire::test(EntregaPaquete::class)
            ->set('busqueda', $otro->codigo)
            ->call('buscar', ['REF-0001']);
        $this->assertSame($otro->id, $pantalla->get('paquete')?->id);
    }

    public function test_los_botones_de_la_ventana_no_esperan_al_servidor(): void
    {
        $this->actingAs($this->usuario('cajero'));

        // Filament deshabilita sus botones mientras la página espera al servidor: con la red colgada, "Cancelar" no
        // respondía. Los de la ventana llevan su propio wire:loading, que no los deshabilita
        $html = $this->get(EntregaPaquete::getUrl())->assertOk()->getContent();
        $ventana = substr($html, strpos($html, 'class="ebe-botones"'));
        $ventana = substr($ventana, 0, strpos($ventana, '</div>'));

        $this->assertSame(4, substr_count($ventana, 'wire:loading.attr="data-cargando"'));
        $this->assertStringNotContainsString('wire:loading.attr="disabled"', $ventana);
    }

    public function test_con_el_lector_usb_se_escanea_un_paquete_detras_de_otro(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $primero = $this->paquete();
        $segundo = $this->paquete(['destinatario_telefono' => '+59170000002']);

        // Después de buscar, el cursor queda al final del número: el lector escribe el siguiente pegado a ese
        $pantalla = Livewire::test(EntregaPaquete::class)
            ->set('busqueda', 'ENB-' . $primero->codigo)
            ->call('buscar')
            ->assertSet('busqueda', $primero->codigo);
        $this->assertSame($primero->id, $pantalla->get('paquete')?->id);

        $pantalla->set('busqueda', $primero->codigo . $this->talon($segundo))
            ->call('buscar')
            ->assertSet('busqueda', $this->talon($segundo))
            ->assertNotNotified();
        $this->assertSame($segundo->id, $pantalla->get('paquete')?->id);

        // Y talón tras talón
        $pantalla->set('busqueda', $this->talon($segundo) . $this->talon($primero))
            ->call('buscar')
            ->assertSet('busqueda', $this->talon($primero));
        $this->assertSame($primero->id, $pantalla->get('paquete')?->id);
    }

    public function test_un_numero_de_paquete_con_ref_adentro_no_se_confunde_con_un_talon(): void
    {
        $this->actingAs($this->usuario('cajero'));

        // El paquete 234, y otro cuyo número es "ENB-REF234"
        $elDoscientos = $this->paquete(['destinatario_telefono' => '+59170000002']);
        DB::table('packages')->where('id', $elDoscientos->id)->update(['id' => 234]);
        $conRef = $this->paquete(['codigo' => 'ENB-REF234']);

        $pantalla = Livewire::test(EntregaPaquete::class)
            ->set('busqueda', 'ENB-REF234')
            ->call('buscar');
        $this->assertSame($conRef->id, $pantalla->get('paquete')?->id);

        $pantalla = Livewire::test(EntregaPaquete::class)->call('escaneado', 'ENB-REF234');
        $this->assertSame($conRef->id, $pantalla->get('paquete')?->id);

        // El talón del 234 sí es el 234
        $pantalla = Livewire::test(EntregaPaquete::class)->call('escaneado', 'REF-0234');
        $this->assertSame(234, $pantalla->get('paquete')?->id);
    }

    public function test_al_escribir_se_sugiere_el_numero_y_con_el_talon_no(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete(['codigo' => 'ENB-K3A7UV']);

        // Un número a medias: lo sugiere, con el ENB- adelante. Lo escrito queda como se escribió hasta buscar: si el
        // servidor lo cambiara mientras se escribe, su respuesta borraba las letras escritas mientras tanto (28 de
        // noviembre). Al buscar, queda bien escrito, también si lleva "REF" adentro
        $pantalla = Livewire::test(EntregaPaquete::class)->set('busqueda', 'k3a');
        $pantalla->assertSet('busqueda', 'k3a');
        $this->assertSame([$paquete->id], $pantalla->instance()->sugerencias->pluck('id')->all());

        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', 'k3a7uv')
            ->assertSet('busqueda', 'k3a7uv')
            ->call('buscar')
            ->assertSet('busqueda', 'ENB-K3A7UV');
        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', 'k3ref2')
            ->call('buscar')
            ->assertSet('busqueda', 'ENB-K3REF2');

        // El talón no es un número de paquete: no hay nada que sugerir, y queda como se escribió hasta buscar
        $pantalla = Livewire::test(EntregaPaquete::class)->set('busqueda', "REF'0457");
        $pantalla->assertSet('busqueda', "REF'0457");
        $this->assertCount(0, $pantalla->instance()->sugerencias);

        // Un número de paquete que lleva "REF" y cifras sí se sugiere (antes, cualquier "REF" escondía las sugerencias)
        $conRef = $this->paquete(['codigo' => 'ENB-REF2AB', 'destinatario_telefono' => '+59170000002']);
        $pantalla = Livewire::test(EntregaPaquete::class)->set('busqueda', 'ENB-REF2');
        $this->assertSame([$conRef->id], $pantalla->instance()->sugerencias->pluck('id')->all());
    }

    public function test_el_repartidor_solo_encuentra_lo_suyo_al_escanear(): void
    {
        $repartidor = $this->usuario('repartidor', ['name' => 'Repartidor uno']);
        $otro = $this->usuario('repartidor', ['name' => 'Repartidor dos']);
        $mio = $this->enRuta($repartidor, '+59170000001');
        $ajeno = $this->enRuta($otro, '+59170000002');
        $deOficina = $this->paquete(['destinatario_telefono' => '+59170000003']);

        $this->actingAs($repartidor);

        // El de otro repartidor y uno de la oficina, ni con el talón ni con el ticket
        foreach ([$this->talon($ajeno), $ajeno->codigo, $this->talon($deOficina), $deOficina->codigo] as $leido) {
            Livewire::test(EntregaPaquete::class)
                ->call('escaneado', $leido)
                ->assertSet('paquete', null)
                ->assertNotified('No se encontró ningún paquete con ese código');
        }

        $pantalla = Livewire::test(EntregaPaquete::class)->call('escaneado', $this->talon($mio));
        $this->assertSame($mio->id, $pantalla->get('paquete')?->id);
    }

    public function test_al_repartidor_solo_se_le_sugieren_sus_paquetes(): void
    {
        $repartidor = $this->usuario('repartidor', ['name' => 'Repartidor uno']);
        $otro = $this->usuario('repartidor', ['name' => 'Repartidor dos']);
        $this->paquete(['codigo' => 'ENB-AB2CDE', 'destinatario_telefono' => '+59170000003']);
        $this->enRuta($otro, '+59170000002', 'ENB-AB2CDF');
        $mio = $this->enRuta($repartidor, '+59170000001', 'ENB-AB2CDG');

        $this->actingAs($repartidor);

        // Las sugerencias muestran el número y el nombre del destinatario: solo de lo suyo
        $pantalla = Livewire::test(EntregaPaquete::class)->set('busqueda', 'ENB-AB2');
        $this->assertSame([$mio->id], $pantalla->instance()->sugerencias->pluck('id')->all());
    }

    public function test_escanear_no_reemplaza_el_celular_del_destinatario(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        // Ni el talón (pegado al paquete) ni el ticket (que trae quien lo retira) llenan ni se saltan el celular
        foreach ([$this->talon($paquete), $paquete->codigo] as $qr) {
            Livewire::test(EntregaPaquete::class)
                ->call('escaneado', $qr)
                ->assertSet('telefonoVerificacion', '')
                ->set('cobroConfirmado', true)
                ->call('confirmarEntrega')
                ->assertNotified('El celular no coincide con el registrado. Verifica antes de entregar.');

            Livewire::test(EntregaPaquete::class)
                ->call('escaneado', $qr)
                ->set('telefonoVerificacion', '70000009')
                ->set('cobroConfirmado', true)
                ->call('confirmarEntrega')
                ->assertNotified('El celular no coincide con el registrado. Verifica antes de entregar.');

            $this->assertSame('pendiente', $paquete->fresh()->estado);
        }

        // Con el suyo, sí
        Livewire::test(EntregaPaquete::class)
            ->call('escaneado', $this->talon($paquete))
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
    }

    public function test_al_escanear_otro_paquete_se_borra_lo_escrito_del_anterior(): void
    {
        $this->actingAs($this->usuario('cajero'));
        // Dos paquetes de la misma destinataria: el segundo lleva 8 días (otro monto de almacenaje)
        $primero = $this->paquete();
        $segundo = $this->paquete([], ['created_at' => now()->subDays(8)]);

        // Con la cámara y con el lector USB (pegado al número anterior): el celular y el "ya cobré" del primero no
        // pasan al segundo, que se cobraría sin que nadie lo confirme
        $caminos = [
            fn ($pantalla) => $pantalla->call('escaneado', $this->talon($segundo)),
            fn ($pantalla) => $pantalla->set('busqueda', $primero->codigo . $this->talon($segundo))->call('buscar'),
        ];

        foreach ($caminos as $leerElSegundo) {
            $pantalla = Livewire::test(EntregaPaquete::class)
                ->call('escaneado', $primero->codigo)
                ->set('telefonoVerificacion', '70000001')
                ->set('cobroConfirmado', true);

            $leerElSegundo($pantalla)
                ->assertSet('telefonoVerificacion', '')
                ->assertSet('cobroConfirmado', false);
            $this->assertSame($segundo->id, $pantalla->get('paquete')?->id);

            $pantalla->call('confirmarEntrega');
            $this->assertSame('pendiente', $segundo->fresh()->estado);
        }

        $this->assertSame(0, Movimiento::count());
    }

    public function test_el_qr_del_talon_es_el_numero_interno_y_la_camara_lo_entiende(): void
    {
        // Lo que imprime TicketTermico en el talón: no cambia, y a propósito no lleva el código de retiro
        $paquete = $this->paquete();
        DB::table('packages')->where('id', $paquete->id)->update(['id' => 457]);
        $paquete = Package::findOrFail(457);

        $this->assertSame('REF-0457', TicketTermico::qrDelTalon($paquete));
        $this->assertStringNotContainsString($paquete->codigo, TicketTermico::qrDelTalon($paquete));
        $this->assertSame(['referencia' => 457, 'texto' => 'REF-0457'], CodigoEscaneado::leerQr(TicketTermico::qrDelTalon($paquete)));

        $grande = $this->paquete(['destinatario_telefono' => '+59170000002']);
        DB::table('packages')->where('id', $grande->id)->update(['id' => 12345]);
        $this->assertSame('REF-12345', TicketTermico::qrDelTalon(Package::findOrFail(12345)));
    }

    public function test_el_talon_dibujado_lleva_ese_qr_y_no_el_codigo_de_retiro(): void
    {
        $regular = (string) config('encarbox.fuente_regular');
        $negrita = (string) config('encarbox.fuente_negrita');

        // Sin GD con sus fuentes, TicketTermico imprime el talón solo de texto, sin QR (talonTexto): no hay nada que mirar
        if (! function_exists('imagettftext') || ! is_file($regular) || ! is_file($negrita)) {
            $this->markTestSkipped('Sin GD con FreeType o sin las fuentes del talón, se imprime sin QR.');
        }

        // El talón como se manda a la térmica, dibujado sin imprimir (sus métodos son privados)
        $paquete = $this->paquete(['ubicacion' => 'B1']);
        $clase = new \ReflectionClass(TicketTermico::class);
        $ticket = $clase->newInstanceWithoutConstructor();
        $ruta = $clase->getMethod('imagenTalon')->invoke($ticket, $paquete, 1, 1, $regular, $negrita);
        $talon = imagecreatefrompng($ruta);
        @unlink($ruta);

        // Un QR dibujado igual que el del talón (copiarQr), sobre blanco
        $tam = $clase->getConstant('PX_QR');
        $qr = function (string $contenido) use ($clase, $ticket, $tam) {
            $imagen = imagecreatetruecolor($tam, $tam);
            imagefill($imagen, 0, 0, imagecolorallocate($imagen, 255, 255, 255));
            $clase->getMethod('copiarQr')->invoke($ticket, $imagen, $contenido, 0, 0, $tam);

            return $imagen;
        };

        // Va a la derecha del talón: se busca a qué alto
        $x = $clase->getConstant('PX_ANCHO') - $clase->getConstant('PX_MARGEN') - $tam;
        $this->assertTrue($this->contiene($talon, $qr(TicketTermico::qrDelTalon($paquete)), $x), 'El QR del talón no es el de qrDelTalon');
        $this->assertFalse($this->contiene($talon, $qr($paquete->codigo), $x), 'El talón lleva el código de retiro en el QR');
    }

    /** Si $parte está, píxel por píxel, dentro de $imagen en la columna $x (a cualquier alto). */
    private function contiene($imagen, $parte, int $x): bool
    {
        $ancho = imagesx($parte);
        $alto = imagesy($parte);

        for ($y = 0; $y + $alto <= imagesy($imagen); $y++) {
            for ($j = 0; $j < $alto; $j++) {
                for ($i = 0; $i < $ancho; $i++) {
                    if ((imagecolorat($imagen, $x + $i, $y + $j) & 0xFFFFFF) !== (imagecolorat($parte, $i, $j) & 0xFFFFFF)) {
                        continue 3;
                    }
                }
            }

            return true;
        }

        return false;
    }

    public function test_el_buscador_manda_lo_escrito_junto_con_el_enter(): void
    {
        $this->actingAs($this->usuario('cajero'));

        // Un lector USB escribe todo y da Enter en un instante. Con wire:model.live.debounce, "buscar" salía antes que
        // lo escrito (con el buscador en "ENB-") y lo escrito llegaba después y cerraba el paquete. Con wire:model, lo
        // escrito queda en la página al instante y va con el Enter; la espera de 200 ms es solo para las sugerencias
        $this->get(EntregaPaquete::getUrl())
            ->assertOk()
            ->assertSee('wire:model="busqueda"', false)
            ->assertSee('wire:keydown.enter="buscar"', false)
            ->assertSee('$wire.$commit()', false)
            ->assertDontSee('wire:model.live.debounce.200ms="busqueda"', false);
    }

    public function test_la_pantalla_trae_el_boton_la_ventana_y_la_biblioteca(): void
    {
        foreach (['cajero', 'admin', 'repartidor'] as $rol) {
            $this->actingAs($this->usuario($rol));

            $this->get(EntregaPaquete::getUrl())
                ->assertOk()
                // El botón (que avisa a la ventana) con su nombre, y después la ventana
                ->assertSeeInOrder(["\$dispatch('eb-escanear')", 'Escanear', 'Escanear el talón'])
                ->assertSee('js/escanear-talon.js', false)
                ->assertSee('css/escanear-talon.css', false)
                ->assertSee('qr-scanner.min.js', false)
                // La cámara solo funciona si el sitio la deja pedir para sí mismo (App\Http\Middleware\CabecerasSeguridad)
                ->assertHeader('Permissions-Policy', CabecerasSeguridad::PERMISOS);
        }

        $this->assertStringContainsString('camera=(self)', CabecerasSeguridad::PERMISOS);

        // La biblioteca va en el sistema, con su licencia: no se pide a otro sitio
        foreach (['qr-scanner.min.js', 'qr-scanner-worker.min.js', 'qr-scanner-LICENCIA.txt'] as $archivo) {
            $this->assertFileExists(public_path('vendor/qr-scanner/' . $archivo));
        }
    }
}
