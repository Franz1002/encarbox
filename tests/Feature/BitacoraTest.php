<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\IniciarSesion;
use App\Filament\Pages\Auth\MiCuenta;
use App\Filament\Resources\BitacoraResource;
use App\Filament\Resources\BitacoraResource\Pages\ListBitacora;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\User;
use App\Services\BloqueoCuentas;
use App\Services\CobroDomicilio;
use App\Services\QrCobro;
use App\Services\TarifaDomicilio;
use App\Services\UsoMapas;
use App\Services\WhatsApp\CostosWhatsapp;
use App\Support\OpcionesRegistro;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La bitácora (plan de seguridad del 17 de noviembre; App\Models\Bitacora): quién cambió qué en las cuentas,
 * los paquetes, los cobros y los ajustes. Solo la ve el superusuario, nunca guarda una contraseña, nadie la
 * cambia y se guarda un año.
 */
class BitacoraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 20:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function superusuario(): User
    {
        $super = $this->usuario('admin', ['name' => 'Franz', 'email' => 'franz@ejemplo.invalid']);
        $super->forceFill(['superusuario' => true])->save();
        // Marcarlo también queda anotado (desde el servidor): las pruebas empiezan con la bitácora vacía
        Bitacora::query()->toBase()->delete();

        return $super->fresh();
    }

    private function ana(array $datos = []): User
    {
        return $this->usuario('cajero', $datos + ['name' => 'Ana Pérez', 'email' => 'ana@ejemplo.invalid', 'celular' => '+59171234567']);
    }

    /** Todo lo anotado, para buscar algo que no debería estar (una contraseña). */
    private function todoLoAnotado(): string
    {
        return (string) json_encode(Bitacora::query()->toBase()->get(), JSON_UNESCAPED_UNICODE);
    }

    public function test_crear_una_cuenta_queda_anotada_sin_la_contrasena(): void
    {
        $socio = $this->usuario('admin', ['name' => 'Socio']);
        $this->actingAs($socio);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Ana Pérez',
                'email' => 'ana@ejemplo.invalid',
                'celular' => '7123 4567',
                'password' => 'una-clave-larga',
                'rol' => 'cajero',
                'activo' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $anotada = Bitacora::query()->sole();
        $this->assertSame('cuentas', $anotada->area);
        $this->assertSame('Creó la cuenta de Ana Pérez', $anotada->descripcion);
        $this->assertSame($socio->id, $anotada->user_id);
        // Desde el 21 de diciembre (V4), también su sucursal
        $this->assertSame(['Correo: ana@ejemplo.invalid', 'Celular: 71234567', 'Rol: Caja', 'Sucursal: Cochabamba', 'Cuenta: activa'], $anotada->lineas());
        $this->assertTrue($anotada->sujeto->is(User::where('email', 'ana@ejemplo.invalid')->sole()));
        $this->assertStringNotContainsString('una-clave-larga', $this->todoLoAnotado());
    }

    public function test_editar_una_cuenta_anota_lo_que_cambio_y_el_rol_aparte(): void
    {
        $this->actingAs($this->usuario('admin', ['name' => 'Socio']));
        $ana = $this->ana();

        Livewire::test(EditUser::class, ['record' => $ana->getRouteKey()])
            ->fillForm(['name' => 'Ana María Pérez', 'celular' => '76543210', 'rol' => 'repartidor', 'password' => 'otra-clave-larga'])
            ->call('save')
            ->assertHasNoFormErrors();

        [$cuenta, $rol] = Bitacora::query()->orderBy('id')->get()->all();

        $this->assertSame('Editó la cuenta de Ana María Pérez', $cuenta->descripcion);
        $this->assertSame(['Nombre: Ana Pérez → Ana María Pérez', 'Celular: 71234567 → 76543210', 'Contraseña: cambiada'], $cuenta->lineas());
        $this->assertSame('Cambió el rol de Ana María Pérez', $rol->descripcion);
        $this->assertSame(['Rol: Caja → Repartidor'], $rol->lineas());

        // La contraseña no queda en ningún lado, ni cifrada
        $this->assertStringNotContainsString('otra-clave-larga', $this->todoLoAnotado());
        $this->assertStringNotContainsString($ana->fresh()->password, $this->todoLoAnotado());

        // Guardar sin cambiar nada no anota nada
        Livewire::test(EditUser::class, ['record' => $ana->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, Bitacora::count());
    }

    public function test_desactivar_y_activar_una_cuenta(): void
    {
        $this->actingAs($this->usuario('admin'));
        $ana = $this->ana();

        Livewire::test(ListUsers::class)->callTableAction('alternar', $ana);
        Livewire::test(ListUsers::class)->callTableAction('alternar', $ana->fresh());

        $this->assertSame(
            ['Desactivó la cuenta de Ana Pérez', 'Activó la cuenta de Ana Pérez'],
            Bitacora::query()->orderBy('id')->pluck('descripcion')->all(),
        );
    }

    public function test_cambiar_su_propia_contrasena_en_mi_cuenta(): void
    {
        $ana = $this->ana(['password' => 'la-clave-de-antes']);
        $this->actingAs($ana);

        Livewire::test(MiCuenta::class)
            ->fillForm(['actual' => 'la-clave-de-antes', 'password' => 'la-clave-de-ahora', 'passwordConfirmation' => 'la-clave-de-ahora'])
            ->call('save')
            ->assertHasNoFormErrors();

        $anotada = Bitacora::query()->sole();
        $this->assertSame('Cambió su contraseña', $anotada->descripcion);
        $this->assertSame($ana->id, $anotada->user_id);
        $this->assertSame([], $anotada->lineas());
        $this->assertStringNotContainsString('la-clave-de-ahora', $this->todoLoAnotado());
    }

    public function test_quitar_un_bloqueo_queda_anotado(): void
    {
        $super = $this->superusuario();
        $ana = $this->ana();

        foreach (range(1, BloqueoCuentas::INTENTOS) as $vez) {
            BloqueoCuentas::fallo('ana@ejemplo.invalid');
        }

        $this->actingAs($super);
        Livewire::test(ListUsers::class)->callTableAction('quitarBloqueo', $ana);

        $anotada = Bitacora::query()->sole();
        $this->assertSame('Quitó el bloqueo de la cuenta de Ana Pérez', $anotada->descripcion);
        $this->assertSame($super->id, $anotada->user_id);
    }

    public function test_desde_el_servidor_queda_sin_persona(): void
    {
        $this->usuario('admin', ['name' => 'Franz', 'email' => 'franz@ejemplo.invalid']);

        $this->artisan('usuario:superusuario', ['correo' => 'franz@ejemplo.invalid'])->assertSuccessful();

        $anotada = Bitacora::query()->sole();
        $this->assertSame('Marcó a Franz como superusuario', $anotada->descripcion);
        $this->assertNull($anotada->user_id);
        $this->assertSame(['Superusuario: No → Sí'], $anotada->lineas());
    }

    public function test_lo_que_no_es_un_cambio_de_sus_datos_no_se_anota(): void
    {
        $ana = $this->ana();
        $this->actingAs($ana);

        // El "Recordarme" de antes y lo que marcó al registrar no son cambios de su cuenta
        $ana->forceFill(['remember_token' => Str::random(60)])->save();
        OpcionesRegistro::recordar($ana, ['imprimir' => false, 'whatsapp' => true]);

        $this->assertSame(0, Bitacora::count());
    }

    public function test_volver_a_cifrar_la_contrasena_al_entrar_no_es_un_cambio(): void
    {
        $ana = $this->ana(['password' => 'la-clave-de-ana']);
        $cifrada = $ana->password;

        // Más vueltas que con las que se cifró: al entrar, Laravel la vuelve a cifrar
        config(['hashing.bcrypt.rounds' => 5]);
        Hash::forgetDrivers();

        Livewire::test(IniciarSesion::class)
            ->fillForm(['email' => 'ana@ejemplo.invalid', 'password' => 'la-clave-de-ana'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertNotSame($cifrada, $ana->fresh()->password);
        $this->assertSame(0, Bitacora::count());
    }

    public function test_editar_un_paquete_anota_lo_que_cambio(): void
    {
        $this->actingAs($this->usuario('admin', ['name' => 'Socio']));
        $paquete = $this->paquete(['ubicacion' => 'B-12', 'bultos' => 1, 'estado_recepcion' => 'buen_estado', 'estado' => 'pendiente']);

        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])
            ->fillForm(['ubicacion' => 'C-3', 'costo_almacenaje' => 5, 'estado' => 'abandonado'])
            ->call('save')
            ->assertHasNoFormErrors();

        $anotada = Bitacora::query()->sole();
        $this->assertSame('paquetes', $anotada->area);
        $this->assertSame('Editó el paquete ' . $paquete->codigo, $anotada->descripcion);
        $this->assertSame(
            ['Estado: Pendiente → Abandonado', 'Casillero: B-12 → C-3', 'Tarifa de almacenaje: Bs 3 → Bs 5'],
            $anotada->lineas(),
        );
        $this->assertTrue($anotada->sujeto->is($paquete));
    }

    public function test_borrar_un_paquete_guarda_como_era(): void
    {
        $this->actingAs($this->usuario('admin'));
        $paquete = $this->paquete(['ubicacion' => 'B-12', 'bultos' => 1, 'estado_recepcion' => 'buen_estado', 'estado' => 'pendiente']);

        Livewire::test(EditPackage::class, ['record' => $paquete->getRouteKey()])->callAction('delete');

        $this->assertModelMissing($paquete);
        $anotada = Bitacora::query()->sole();
        $this->assertSame('Borró el paquete ' . $paquete->codigo, $anotada->descripcion);
        $this->assertContains('Destinatario: Cliente de prueba', $anotada->lineas());
        $this->assertContains('Estado: Pendiente', $anotada->lineas());
    }

    public function test_confirmar_un_pago_y_quitar_un_domicilio(): void
    {
        $caja = $this->usuario('cajero', ['name' => 'Caja']);
        $this->actingAs($caja);
        $domicilio = ['domicilio' => true, 'domicilio_estado' => 'solicitado', 'domicilio_lat' => -17.40, 'domicilio_lng' => -66.15];

        $pagado = $this->paquete([], $domicilio);
        CobroDomicilio::cobrar($pagado, 15);
        $this->assertTrue(CobroDomicilio::confirmarPago($pagado->fresh(), Carbon::parse('2026-11-18'), 'Comprobante 123'));

        $quitado = $this->paquete([], $domicilio);
        $this->assertTrue(CobroDomicilio::quitar($quitado));

        [$pago, $quitar] = Bitacora::query()->orderBy('id')->get()->all();

        $this->assertSame('Confirmó el pago del domicilio de ' . $pagado->codigo, $pago->descripcion);
        $this->assertSame(['Monto: Bs 18', 'Entrega: miércoles 18 de noviembre', 'Comprobante: Comprobante 123'], $pago->lineas());
        $this->assertSame($caja->id, $pago->user_id);

        $this->assertSame('Quitó el domicilio de ' . $quitado->codigo, $quitar->descripcion);
        $this->assertSame(['Estaba: Por cobrar'], $quitar->lineas());
    }

    public function test_los_ajustes_quedan_anotados_solo_si_cambian(): void
    {
        $this->actingAs($this->usuario('admin'));

        // Guardar lo mismo no es un cambio
        TarifaDomicilio::guardar(TarifaDomicilio::config());
        UsoMapas::encender(true);
        UsoMapas::girar(true);
        CostosWhatsapp::guardarTipoDeCambio(CostosWhatsapp::CAMBIO_INICIAL);
        $this->assertSame(0, Bitacora::count());

        $tarifa = TarifaDomicilio::config();
        $tarifa['tramos'][1]['precio'] = 22;
        TarifaDomicilio::guardar($tarifa);
        UsoMapas::encender(false);
        UsoMapas::girar(false);
        CostosWhatsapp::guardarTipoDeCambio(7);

        $anotadas = Bitacora::query()->orderBy('id')->get();
        $this->assertSame(
            ['Cambió la tarifa del domicilio', 'Apagó el mapa de Mapbox', 'Apagó el giro del mapa', 'Cambió el tipo de cambio del dólar'],
            $anotadas->pluck('descripcion')->all(),
        );
        $this->assertSame([
            'Antes: De 0 a 4 km: Bs 15 · De 4 a 8 km: Bs 20 · De 8 a 12 km: Bs 25 · Más de 12 km: a coordinar',
            'Ahora: De 0 a 4 km: Bs 15 · De 4 a 8 km: Bs 22 · De 8 a 12 km: Bs 25 · Más de 12 km: a coordinar',
        ], $anotadas[0]->lineas());
        $this->assertSame(['Bs por dólar: 6,96 → 7,00'], $anotadas[3]->lineas());
        $this->assertSame(['ajustes'], $anotadas->pluck('area')->unique()->values()->all());
    }

    public function test_el_qr_de_cobro(): void
    {
        Storage::fake('local');
        $this->actingAs($this->usuario('admin'));

        QrCobro::guardar(UploadedFile::fake()->image('qr.png', 400, 400), Carbon::parse('2026-11-30'), 'Socio');
        QrCobro::cambiarVencimiento(null);
        QrCobro::cambiarVencimiento(null);
        QrCobro::guardar(UploadedFile::fake()->image('otro.png', 400, 400));

        $anotadas = Bitacora::query()->orderBy('id')->get();
        $this->assertSame(
            ['Subió el QR de cobro', 'Cambió el vencimiento del QR de cobro', 'Cambió el QR de cobro'],
            $anotadas->pluck('descripcion')->all(),
        );
        $this->assertSame(['Vence: 30 de noviembre'], $anotadas[0]->lineas());
        $this->assertSame(['Vence: 30 de noviembre → sin fecha'], $anotadas[1]->lineas());
        $this->assertSame(['Vence: sin fecha'], $anotadas[2]->lineas());
    }

    public function test_si_la_bitacora_falla_igual_se_guarda_el_cambio(): void
    {
        // Anotar nunca frena el trabajo: el error queda en el registro del sistema y se sigue
        Exceptions::fake();
        $this->actingAs($this->usuario('admin'));
        $ana = $this->ana();
        Schema::drop('bitacora');

        Livewire::test(EditUser::class, ['record' => $ana->getRouteKey()])
            ->fillForm(['name' => 'Ana María Pérez'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Ana María Pérez', $ana->fresh()->name);
        Exceptions::assertReported(QueryException::class);
    }

    public function test_solo_el_superusuario_ve_la_bitacora(): void
    {
        $this->actingAs($this->superusuario())->get(BitacoraResource::getUrl())->assertOk()->assertSee('Bitácora');

        foreach (['admin', 'cajero', 'repartidor'] as $rol) {
            $this->actingAs($this->usuario($rol))->get(BitacoraResource::getUrl())->assertForbidden();
            $this->assertFalse(BitacoraResource::canViewAny(), "El rol {$rol} no debería ver la bitácora");
        }
    }

    public function test_la_lista_muestra_quien_y_lo_que_cambio_y_filtra(): void
    {
        $super = $this->superusuario();
        $socio = $this->usuario('admin', ['name' => 'Socio']);

        $this->actingAs($socio);
        $cuenta = Bitacora::anotar('cuentas', 'Editó la cuenta de Ana Pérez', null, [Bitacora::cambio('Celular', '71234567', '76543210')]);
        $ajuste = Bitacora::create(['area' => 'ajustes', 'descripcion' => 'Apagó el mapa de Mapbox']);

        $this->actingAs($super);

        Livewire::test(ListBitacora::class)
            ->assertCanSeeTableRecords([$cuenta, $ajuste])
            ->assertSee(['Editó la cuenta de Ana Pérez', 'Celular: 71234567 → 76543210', 'Socio', 'Desde el servidor'])
            ->filterTable('area', 'ajustes')
            ->assertCanSeeTableRecords([$ajuste])
            ->assertCanNotSeeTableRecords([$cuenta]);

        Livewire::test(ListBitacora::class)
            ->searchTable('Mapbox')
            ->assertCanSeeTableRecords([$ajuste])
            ->assertCanNotSeeTableRecords([$cuenta]);

        Livewire::test(ListBitacora::class)
            ->searchTable('Socio')
            ->assertCanSeeTableRecords([$cuenta])
            ->assertCanNotSeeTableRecords([$ajuste]);
    }

    public function test_la_bitacora_no_se_cambia_ni_se_borra(): void
    {
        $anotada = Bitacora::create(['area' => 'ajustes', 'descripcion' => 'Apagó el mapa de Mapbox']);

        try {
            $anotada->update(['descripcion' => 'Nada']);
            $this->fail('La bitácora no se debería poder cambiar');
        } catch (AuthorizationException) {
        }

        try {
            $anotada->delete();
            $this->fail('La bitácora no se debería poder borrar');
        } catch (AuthorizationException) {
        }

        $this->assertDatabaseHas('bitacora', ['id' => $anotada->id, 'descripcion' => 'Apagó el mapa de Mapbox']);
    }

    public function test_se_guarda_un_ano(): void
    {
        Carbon::setTestNow('2025-11-16 10:00:00');
        $vieja = Bitacora::create(['area' => 'ajustes', 'descripcion' => 'Apagó el mapa de Mapbox']);
        Carbon::setTestNow('2025-11-18 10:00:00');
        $deHaceCasiUnAno = Bitacora::create(['area' => 'ajustes', 'descripcion' => 'Encendió el mapa de Mapbox']);
        Carbon::setTestNow('2026-11-17 20:00:00');

        $this->assertSame(1, Bitacora::olvidarViejos());

        $this->assertModelMissing($vieja);
        $this->assertModelExists($deHaceCasiUnAno);
    }
}
