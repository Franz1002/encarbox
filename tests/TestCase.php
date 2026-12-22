<?php

namespace Tests;

use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Las pruebas borran y vuelven a crear todas las tablas en cada corrida. Por eso solo corren con la
     * base SQLite en memoria que pide phpunit.xml: si por algún motivo apuntan a otra (una configuración
     * guardada en caché, un .env distinto), se detienen antes de tocar nada.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $conexion = (string) $app['config']->get('database.default');
        $base = $app['config']->get("database.connections.{$conexion}.database");

        if ($conexion !== 'sqlite' || $base !== ':memory:') {
            $cual = $conexion === 'sqlite' ? "el archivo SQLite \"{$base}\"" : "la conexión \"{$conexion}\"";

            throw new RuntimeException(
                "Las pruebas se detuvieron sin tocar nada: tienen que usar la base de prueba (SQLite en memoria) y estaban por usar {$cual}. "
                . 'Revisa que phpunit.xml esté igual que en GitHub (git status) y vuelve a intentarlo.'
            );
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Ninguna prueba sale a internet (Meta, openrouteservice): lo que no esté simulado con Http::fake falla
        Http::preventStrayRequests();

        // Livewire guarda en memoria los guiones (@assets) de las páginas que dibuja y los pega en la próxima
        // página completa que se pide. En el servidor cada pedido empieza de cero; aquí, sin esto, el mapa de
        // una prueba aparecía en la página de la siguiente (el seguimiento en la web)
        Livewire::flushState();

        // La tarifa sola del paro (encarbox.almacenaje_una_tarifa_hasta) cambiaría las cuentas del almacenaje de las
        // pruebas que caen en esos días: las pruebas van con la regla de siempre, y AlmacenajeParoTest la prueba aparte
        config(['encarbox.almacenaje_una_tarifa_hasta' => null]);

        // Los adornos de Navidad y Año Nuevo dependen del día en que corre la prueba: sin ellos, y FiestasTest los prueba
        config(['encarbox.fiestas' => []]);

        // Lo mismo con una promoción del recojo, si hubiera: RecojoGratisTest
        config(['encarbox.sitio.recojo_promocion' => null]);

        // Las sucursales activas se leen una vez por pedido y quedan en memoria: una prueba que activa Quillacollo se la
        // dejaba activa a la siguiente (22 de diciembre)
        \App\Services\Sucursales::enPanel(false);
    }

    /** Una cuenta activa (salvo que se pida otra cosa) con su rol: admin o cajero. */
    protected function usuario(string $rol = 'admin', array $datos = []): User
    {
        $usuario = User::factory()->create($datos + ['activo' => true]);
        $usuario->assignRole($rol);

        // Como en el sistema (V4): caja y los repartidores son de una sucursal, la principal si no se dice otra; un
        // administrador sin sucursal es el general
        if ($rol !== 'admin' && ! array_key_exists('sucursal_id', $datos)) {
            $usuario->forceFill(['sucursal_id' => \App\Models\Sucursal::query()->where('principal', true)->value('id')])->saveQuietly();
        }

        // Como la lee el sistema al iniciar sesión: con los valores que pone la base
        return $usuario->fresh();
    }

    /**
     * Un paquete pendiente, con lo mínimo para registrarlo. $columnas son las que no están en $fillable
     * (las del domicilio y su cobro): se guardan con forceFill, como en el sistema.
     */
    protected function paquete(array $datos = [], array $columnas = []): Package
    {
        $paquete = Package::create($datos + [
            'remitente_nombre' => 'Tienda de prueba',
            'remitente_telefono' => '+59170000099',
            'destinatario_nombre' => 'Cliente de prueba',
            'destinatario_telefono' => '+59170000001',
            'descripcion' => 'Caja chica',
            'costo_almacenaje' => 3,
            'registrado_por' => $datos['registrado_por'] ?? User::query()->value('id') ?? $this->usuario('admin')->id,
        ]);

        if ($columnas !== []) {
            $paquete->forceFill($columnas)->save();
        }

        return $paquete->fresh();
    }
}
