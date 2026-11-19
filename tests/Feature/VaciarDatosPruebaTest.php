<?php

namespace Tests\Feature;

use App\Console\Commands\DatosVaciarPruebas;
use App\Filament\Resources\BitacoraResource;
use App\Models\Acceso;
use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\CierreCaja;
use App\Models\Impresion;
use App\Models\Incidencia;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\PosicionRepartidor;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\WhatsappBaja;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMensaje;
use App\Models\WhatsappVisto;
use App\Services\QrCobro;
use App\Services\Recojos;
use App\Services\TicketTermico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Dejar el sistema listo para atender (19 de noviembre de 2026): `datos:vaciar-pruebas` vacía los datos de prueba
 * del hosting una sola vez, con un respaldo recién hecho, y los paquetes de verdad empiezan en el #1001. Se quedan
 * las cuentas, el QR de cobro, los ajustes, los registros de seguridad y las sesiones.
 */
class VaciarDatosPruebaTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 07:10:00');
        Storage::fake('local');

        // El estado del respaldo, en una carpeta aparte (como en RespaldoTest)
        $this->carpeta = sys_get_temp_dir() . '/encarbox-vaciar-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->carpeta);
        config(['encarbox.respaldo.estado' => $this->carpeta . '/respaldo.json']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Lo que dejó el guion del respaldo: uno bueno, de hace $minutos (o uno que falló, sin ninguno bueno). */
    private function respaldo(int $minutos = 5, bool $bueno = true): void
    {
        $cuando = now()->subMinutes($minutos)->toIso8601String();

        File::put($this->carpeta . '/respaldo.json', json_encode([
            'ok' => $bueno,
            'fecha' => $cuando,
            'paso' => $bueno ? 'listo' : 'copiar la base de datos',
            'ultimo_bueno' => $bueno ? $cuando : '',
        ]));
    }

    /** Un poco de todo, como quedó el hosting después de una semana de pruebas. */
    private function datosDePrueba(): User
    {
        $admin = $this->usuario('admin', ['name' => 'Franz']);
        $repartidor = $this->usuario('repartidor', ['name' => 'Juan']);

        // Lo que se queda: el QR de cobro, un ajuste, el uso de los mapas, una distancia, los registros y una sesión
        Storage::disk('local')->put('cobro/qr-prueba.png', 'qr');
        Ajuste::guardar(QrCobro::CLAVE, ['archivo' => 'cobro/qr-prueba.png', 'mime' => 'image/png']);
        Ajuste::guardar('whatsapp.tipo_cambio', 6.96);
        DB::table('uso_servicios')->insert(['fecha' => '2026-11-19', 'servicio' => 'mapbox', 'cantidad' => 12]);
        DB::table('distancias_calle')->insert(['desde' => 'oficina', 'lat' => -17.4, 'lng' => -66.16, 'metros' => 4100, 'created_at' => now(), 'updated_at' => now()]);
        Acceso::anotar('ingreso', $admin, $admin->email);
        Bitacora::anotar('ajustes', 'Cambió el tipo de cambio');
        DB::table('sessions')->insert(['id' => 'sesion-de-franz', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        // Lo que se borra
        $uno = $this->paquete();
        $dos = $this->paquete([], ['domicilio_estado' => 'esperando_pago', 'domicilio_comprobante' => 'comprobantes/pago-1.jpg', 'domicilio_comprobante_at' => now()]);
        Storage::disk('local')->put('comprobantes/pago-1.jpg', str_repeat('x', 2048));

        Movimiento::create(['tipo' => 'almacenaje', 'monto' => 3, 'metodo' => 'efectivo', 'package_id' => $uno->id, 'codigo' => $uno->codigo, 'concepto' => 'Almacenaje', 'user_id' => $admin->id]);
        Movimiento::create(['tipo' => 'domicilio', 'monto' => 15, 'metodo' => 'qr', 'package_id' => $dos->id, 'codigo' => $dos->codigo, 'concepto' => 'Entrega a domicilio', 'user_id' => $admin->id]);
        CierreCaja::create(['user_id' => $admin->id, 'desde_id' => 0, 'hasta_id' => 2, 'movimientos' => 2]);

        WhatsappMensaje::create(['package_id' => $uno->id, 'direccion' => 'saliente', 'telefono' => '59170000001', 'tipo' => 'template', 'estado' => 'delivered']);
        WhatsappMensaje::create(['package_id' => $dos->id, 'direccion' => 'entrante', 'telefono' => '59170000001', 'tipo' => 'image', 'estado' => 'recibido']);
        WhatsappVisto::create(['telefono' => '59170000001', 'visto_at' => now()]);
        WhatsappBaja::create(['telefono' => '59170000002', 'package_id' => $uno->id, 'origen' => 'boton']);
        WhatsappConversation::create(['telefono' => '59170000003', 'fecha_ultimo_mensaje' => now()]);

        Recojos::programar(Vendedor::anotar('70000099', 'Tienda Sol'), '2026-11-20', $repartidor->id, null, $admin);

        $incidencia = Incidencia::create(['package_id' => $uno->id, 'codigo' => $uno->codigo, 'tipo' => 'danado', 'aviso' => 'destinatario', 'descripcion' => 'Llegó mojado', 'anotada_por' => $admin->id]);
        Storage::disk('local')->put("incidencias/{$incidencia->id}/foto-1.jpg", str_repeat('y', 2 * 1024 * 1024));

        Impresion::create(['descripcion' => 'Talones del recibo R-00001', 'datos' => base64_encode('ticket'), 'estado' => 'pendiente']);
        PosicionRepartidor::create(['user_id' => $repartidor->id, 'lat' => -17.39, 'lng' => -66.15]);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'Falla de prueba', 'failed_at' => now()]);

        return $admin;
    }

    /** Cuántas filas tiene cada tabla que se vacía. */
    private function cuantos(): array
    {
        return collect(DatosVaciarPruebas::TABLAS)->map(fn (string $nombre, string $tabla): int => DB::table($tabla)->count())->all();
    }

    private function vaciar(): void
    {
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])->assertSuccessful();
    }

    public function test_sin_confirmar_solo_muestra_lo_que_borraria(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $antes = $this->cuantos();

        $this->artisan('datos:vaciar-pruebas')
            ->expectsOutputToContain('Vaciar los datos de prueba de localhost (todavía no se borró nada)')
            ->expectsTable(['Se borraría', 'Cuánto'], [
                ['Paquetes', '2'],
                ['Recojos de vendedores', '1'],
                ['Vendedores', '1'],
                ['Incidencias', '1'],
                ['Movimientos de caja', '2'],
                ['Cierres de caja', '1'],
                ['Mensajes de WhatsApp', '2'],
                ['Conversaciones leídas', '1'],
                ['Bajas de WhatsApp', '1'],
                ['Conversaciones del WhatsApp viejo', '1'],
                ['Impresiones (tickets y talones)', '1'],
                ['Ubicaciones en vivo', '1'],
                ['Pendientes en la cola (avisos y rutas)', '1'],
                ['Fallidos de la cola', '1'],
                ['Comprobantes de pago (archivos)', '1 (2 KB)'],
                ['Fotos de incidencias (archivos)', '1 (2,0 MB)'],
            ])
            ->expectsOutputToContain('Se quedan las cuentas (2) con sus roles, el QR de cobro')
            ->expectsOutputToContain('El próximo paquete será el #1001 (recibo R-01001).')
            ->expectsOutputToContain('Respaldo: el último bueno es del 20 de noviembre a las 07:05 (hace 5 minutos): sirve.')
            ->expectsOutputToContain('php artisan datos:vaciar-pruebas --confirmar=localhost')
            ->assertSuccessful();

        $this->assertSame($antes, $this->cuantos());
        Storage::disk('local')->assertExists(['comprobantes/pago-1.jpg', 'cobro/qr-prueba.png']);
        $this->assertNull(Ajuste::query()->find(DatosVaciarPruebas::MARCA));
    }

    public function test_vacia_los_datos_de_prueba_y_deja_lo_demas(): void
    {
        $admin = $this->datosDePrueba();
        $this->respaldo();

        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])
            ->expectsOutputToContain('Listo: se vaciaron los datos de prueba.')
            ->expectsOutputToContain('El próximo paquete es el #1001 (recibo R-01001).')
            // En el Drive, solo lo de antes de vaciar: si la línea se corre otro día, lo de verdad se queda
            ->expectsOutputToContain('"drive-encarbox:Respaldos Encarbox/antes-de-atender" --exclude "cobro/**" --min-age "2026-11-20T07:10:00-04:00" --delete-empty-src-dirs')
            ->expectsOutputToContain('el sistema te pide el fondo inicial')
            ->assertSuccessful();

        // Todo lo de prueba, vacío
        $this->assertSame(array_fill_keys(array_keys(DatosVaciarPruebas::TABLAS), 0), $this->cuantos());
        $this->assertSame([], Storage::disk('local')->allFiles('comprobantes'));
        $this->assertSame([], Storage::disk('local')->allFiles('incidencias'));

        // Lo demás, como estaba
        $this->assertSame(2, User::query()->count());
        $this->assertTrue($admin->fresh()->hasRole('admin'));
        Storage::disk('local')->assertExists('cobro/qr-prueba.png');
        $this->assertSame('cobro/qr-prueba.png', Ajuste::obtener(QrCobro::CLAVE)['archivo']);
        $this->assertEquals(6.96, Ajuste::obtener('whatsapp.tipo_cambio'));
        $this->assertSame(1, DB::table('uso_servicios')->count());
        $this->assertSame(1, DB::table('distancias_calle')->count());
        $this->assertSame(1, Acceso::query()->count());
        $this->assertTrue(Bitacora::query()->where('descripcion', 'Cambió el tipo de cambio')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'sesion-de-franz')->exists());
    }

    public function test_el_primer_paquete_de_verdad_es_el_1001(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $this->vaciar();

        $primero = $this->paquete();

        // Ningún talón de prueba (REF-0001, REF-0002) abre un paquete de verdad
        $this->assertSame(1001, $primero->id);
        $this->assertSame('REF-1001', TicketTermico::qrDelTalon($primero));
        $this->assertSame(1002, $this->paquete()->id);
    }

    public function test_si_la_numeracion_ya_paso_del_1001_sigue_desde_ahi_sin_repetir(): void
    {
        $this->datosDePrueba();
        $this->respaldo();

        // Hubo paquetes de prueba hasta el 1500, y los últimos se borraron: su talón puede seguir pegado en algún lado
        DB::update("UPDATE sqlite_sequence SET seq = 1500 WHERE name = 'packages'");

        $this->artisan('datos:vaciar-pruebas')->expectsOutputToContain('El próximo paquete será el #1501 (recibo R-01501).');
        $this->vaciar();

        $this->assertSame(1501, $this->paquete()->id);
    }

    public function test_queda_en_la_bitacora_con_lo_que_se_borro(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $this->vaciar();

        $anotada = Bitacora::query()->where('area', 'sistema')->sole();
        $this->assertSame('Vació los datos de prueba', $anotada->descripcion);
        $this->assertNull($anotada->user_id);
        $this->assertSame([
            'Paquetes: 2',
            'Recojos de vendedores: 1',
            'Vendedores: 1',
            'Incidencias: 1',
            'Movimientos de caja: 2',
            'Cierres de caja: 1',
            'Mensajes de WhatsApp: 2',
            'Conversaciones leídas: 1',
            'Bajas de WhatsApp: 1',
            'Conversaciones del WhatsApp viejo: 1',
            'Impresiones (tickets y talones): 1',
            'Ubicaciones en vivo: 1',
            'Pendientes en la cola (avisos y rutas): 1',
            'Fallidos de la cola: 1',
            'Comprobantes de pago: 1 archivo',
            'Fotos de incidencias: 1 archivo',
            'Respaldo de antes: 20 de noviembre a las 07:05',
            'Próximo paquete: #1001',
        ], $anotada->lineas());

        // El superusuario la ve en Seguridad → Bitácora, en su propia área
        $super = $this->usuario('admin', ['name' => 'Superusuario']);
        $super->forceFill(['superusuario' => true])->save();

        $this->actingAs($super->fresh())
            ->get(BitacoraResource::getUrl())
            ->assertOk()
            ->assertSee(['Vació los datos de prueba', 'Paquetes: 2', 'Próximo paquete: #1001', 'Desde el servidor']);
    }

    public function test_es_de_una_sola_vez(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $this->vaciar();

        // Desde ahí, todo es de verdad
        Carbon::setTestNow('2026-11-20 09:30:00');
        $deVerdad = $this->paquete();
        $this->respaldo(2);

        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])
            ->expectsOutputToContain('Los datos de prueba ya se vaciaron el 20 de noviembre a las 07:10.')
            ->expectsOutputToContain('Este comando es para una sola vez')
            ->assertFailed();

        $this->artisan('datos:vaciar-pruebas')
            ->expectsOutputToContain('Los datos de prueba ya se vaciaron el 20 de noviembre a las 07:10.')
            ->assertFailed();

        $this->assertTrue(Package::query()->whereKey($deVerdad->id)->exists());
        $this->assertSame(1, Bitacora::query()->where('area', 'sistema')->count());
    }

    public function test_hay_que_escribir_donde_corre(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $antes = $this->cuantos();

        foreach (['encarbox.org', '', 'LOCALHOST.org'] as $escrito) {
            $this->artisan('datos:vaciar-pruebas', ['--confirmar' => $escrito])
                ->expectsOutputToContain('No se borró nada: hay que escribir dónde corre este sistema, --confirmar=localhost.')
                ->assertFailed();
        }

        $this->assertSame($antes, $this->cuantos());

        // En mayúsculas o con espacios, sí
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => ' LocalHost '])->assertSuccessful();
        $this->assertSame(0, Package::query()->count());
    }

    public function test_sin_un_respaldo_recien_hecho_no_borra_nada(): void
    {
        $this->datosDePrueba();
        $antes = $this->cuantos();

        // Sin ninguno
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])
            ->expectsOutputToContain('No se borró nada: hace falta un respaldo de los últimos 30 minutos.')
            ->expectsOutputToContain('Respaldo: todavía no hay ninguno bueno. Antes de vaciar, haz uno: bash scripts/hosting/respaldo-encarbox.sh')
            ->assertFailed();

        // Uno de anoche
        $this->respaldo(233);
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])
            ->expectsOutputToContain('Respaldo: el último bueno es del 20 de noviembre a las 03:17 (hace 3 horas). Antes de vaciar, haz uno')
            ->assertFailed();

        // El de recién falló: el bueno sigue siendo el de anoche
        File::put($this->carpeta . '/respaldo.json', json_encode([
            'ok' => false, 'fecha' => now()->subMinutes(2)->toIso8601String(), 'paso' => 'subir la base de datos al Drive',
            'ultimo_bueno' => now()->subMinutes(233)->toIso8601String(),
        ]));
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])->assertFailed();

        // Uno de hace 31 minutos, o uno "del futuro", tampoco
        $this->respaldo(31);
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])->assertFailed();
        $this->respaldo(-10);
        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])->assertFailed();

        $this->assertSame($antes, $this->cuantos());
        Storage::disk('local')->assertExists('comprobantes/pago-1.jpg');

        // Sin confirmar, avisa lo mismo, pero muestra todo
        $this->respaldo(233);
        $this->artisan('datos:vaciar-pruebas')
            ->expectsOutputToContain('Antes de vaciar, haz uno: bash scripts/hosting/respaldo-encarbox.sh')
            ->assertSuccessful();

        // Con uno de hace 30 minutos, sí
        $this->respaldo(30);
        $this->vaciar();
        $this->assertSame(0, Package::query()->count());
    }

    public function test_si_algo_falla_no_se_borra_nada_y_se_puede_volver_a_intentar(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $antes = $this->cuantos();

        // Lo último que hace es anotarlo en la bitácora: si eso falla, todo lo borrado vuelve
        $falla = true;
        Bitacora::creating(function () use (&$falla): void {
            if ($falla) {
                throw new RuntimeException('La bitácora no responde.');
            }
        });

        $this->artisan('datos:vaciar-pruebas', ['--confirmar' => 'localhost'])
            ->expectsOutputToContain('No se borró nada: La bitácora no responde.')
            ->assertFailed();

        $this->assertSame($antes, $this->cuantos());
        $this->assertNull(Ajuste::query()->find(DatosVaciarPruebas::MARCA));
        Storage::disk('local')->assertExists(['comprobantes/pago-1.jpg', "incidencias/" . Incidencia::query()->value('id') . '/foto-1.jpg']);

        $falla = false;
        $this->vaciar();

        $this->assertSame(0, Package::query()->count());
        $this->assertSame(1001, $this->paquete()->id);
    }

    public function test_la_caja_sigue_sin_poder_borrarse(): void
    {
        $this->datosDePrueba();
        $this->respaldo();
        $this->vaciar();

        // Esta fue la única excepción: el libro de caja y los cierres siguen sin cambiarse ni borrarse
        $movimiento = Movimiento::create(['tipo' => 'almacenaje', 'monto' => 3, 'metodo' => 'efectivo', 'concepto' => 'Almacenaje']);
        $cierre = CierreCaja::create(['desde_id' => 0, 'hasta_id' => $movimiento->id, 'movimientos' => 1]);

        $this->assertFalse($movimiento->delete());
        $this->assertFalse($cierre->delete());
        $this->assertTrue(Movimiento::query()->whereKey($movimiento->id)->exists());
        $this->assertTrue(CierreCaja::query()->whereKey($cierre->id)->exists());
    }
}
