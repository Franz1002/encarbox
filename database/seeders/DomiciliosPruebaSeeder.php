<?php

namespace Database\Seeders;

use App\Models\Package;
use App\Models\User;
use App\Services\TarifaDomicilio;
use Illuminate\Database\Seeder;

/**
 * 20 domicilios de prueba en calles reales de Cochabamba, para probar el mapa.
 *
 * Cargar o recargar:  php artisan db:seed --class=DomiciliosPruebaSeeder
 * Borrarlos:          php artisan tinker --execute='App\Models\Package::where("observaciones", "PRUEBA MAPA")->delete();'
 */
class DomiciliosPruebaSeeder extends Seeder
{
    public const MARCA = 'PRUEBA MAPA';

    /** [destinatario, dirección, lat, lng, día (hoy, manana o sin fecha), estado del domicilio] */
    private const DOMICILIOS = [
        ['María Fernández', 'Recoleta, Pasaje Portales. Casa de rejas verdes.', -17.37558, -66.15243, 'hoy', 'en_ruta'],
        ['Jorge Salinas', 'Queru Queru Central, Avenida Julio Rodríguez Morales. Edificio de 4 pisos, depto 2B.', -17.37015, -66.15343, 'hoy', 'en_ruta'],
        ['Lucía Pérez', 'Santa Ana de Cala Cala, Avenida Libertador Simón Bolívar. Portón café, timbre de abajo.', -17.36898, -66.16373, 'hoy', 'programado'],
        ['Pedro Gutiérrez', 'Tupuraya, Calle Mariano Méndez. Frente a la tienda de barrio.', -17.37292, -66.14053, 'hoy', 'programado'],
        ['Ana Choque', 'Sarco Central, Calle Apurimak. Casa amarilla de dos pisos.', -17.37881, -66.18164, 'hoy', 'programado'],
        ['Carlos Mamani', 'Hipódromo Sud, Calle Zoilo Linares. A media cuadra de la cancha.', -17.39764, -66.18364, 'hoy', 'programado'],
        ['Rosa Quispe', 'Urbanización Muyurina Incacollo, Calle Ricardo Martínez. Condominio, casa 12.', -17.38386, -66.14337, 'hoy', 'entregado'],
        ['Diego Rocha', 'Aranjuez, Pasaje La Brisa. Puerta de vidrio, preguntar por Diego.', -17.37093, -66.14706, 'hoy', 'entregado'],
        ['Elena Vargas', 'Jaihuayco, Calle Colomi. Pasaje sin salida, última casa.', -17.41355, -66.16625, 'hoy', 'no_estaba'],
        ['Hugo Torrez', 'Temporal Central, Calle Vicente Rojo. Al lado de la farmacia.', -17.35841, -66.16207, 'hoy', 'solicitado'],
        ['Silvia Rojas', 'Cerro Verde Central, Calle Raza de Bronce. Casa con jardín, perro bravo.', -17.41605, -66.14463, 'hoy', 'esperando_pago'],
        ['Marco Antezana', 'Sacaba, Calle Beneméritos de la Patria. Cerca de la plaza principal.', -17.40354, -66.04036, 'hoy', 'solicitado'],
        ['Gabriela Zurita', 'Calampampa Mayorazgo, Avenida Calampampa. Casa de ladrillo visto.', -17.36468, -66.17179, 'manana', 'programado'],
        ['Fernando Arce', 'Pacata Central, Calle Senobio Gallardo. Edificio blanco, piso 3.', -17.3718, -66.12516, 'manana', 'programado'],
        ['Valeria Montaño', 'Valle Hermoso, Calle Melchor Paz. Frente al colegio.', -17.42581, -66.12667, 'manana', 'solicitado'],
        ['Óscar Villarroel', 'Villa Lacma, Calle San Cipriano. Tienda de abarrotes Don Óscar.', -17.43358, -66.15706, 'manana', 'esperando_pago'],
        ['Daniela Camacho', 'Sebastian Pagador I, Calle Huari. Portón negro con buzón.', -17.43716, -66.11769, 'manana', 'programado'],
        ['Luis Guzmán', 'Quillacollo, Calle Sucre. A una cuadra de la plaza.', -17.3979, -66.28135, 'manana', 'solicitado'],
        ['Paola Méndez', 'Zona Hipódromo, preguntar en la tienda de la esquina.', null, null, null, null],
        ['Raúl Céspedes', 'Avenida América casi Libertador, edificio azul, piso 5.', null, null, null, null],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('Esto es solo para pruebas: no se carga en producción.');

            return;
        }

        // Un paquete real sirve de modelo, así los campos obligatorios quedan con valores válidos.
        $modelo = Package::where('estado', 'pendiente')->latest('id')->first() ?? Package::latest('id')->first();

        if (! $modelo) {
            $this->command->error('Registra primero un paquete normal: sirve de modelo para los de prueba.');

            return;
        }

        $borrados = Package::where('observaciones', self::MARCA)->delete();
        $usuarios = User::orderBy('id')->pluck('id')->all();
        $hoy = now('America/La_Paz')->startOfDay();
        $manana = $hoy->copy()->addDay();
        if ($manana->isSunday()) {
            $manana->addDay();
        }

        // Sin eventos: no se envían avisos ni se crean movimientos de caja.
        Package::withoutEvents(function () use ($modelo, $usuarios, $hoy, $manana) {
            foreach (self::DOMICILIOS as $i => [$nombre, $direccion, $lat, $lng, $dia, $estado]) {
                $entregado = $estado === 'entregado';
                $conRepartidor = in_array($estado, ['en_ruta', 'programado', 'entregado', 'no_estaba'], true);
                $repartidor = $conRepartidor && $usuarios ? $usuarios[$i % count($usuarios)] : null;
                $precio = $lat !== null ? (TarifaDomicilio::sugerir($lat, $lng)['precio'] ?? 20) : 15;

                $paquete = $modelo->replicate();
                $paquete->forceFill([
                    'codigo' => Package::generarCodigo(),
                    'remitente_nombre' => 'Tienda de prueba',
                    'destinatario_nombre' => $nombre,
                    'descripcion' => 'Paquete de prueba',
                    'observaciones' => self::MARCA,
                    'domicilio' => true,
                    'domicilio_direccion' => $direccion,
                    'domicilio_lat' => $lat,
                    'domicilio_lng' => $lng,
                    'domicilio_estado' => $estado,
                    'domicilio_fecha' => match ($dia) {
                        'hoy' => $hoy->toDateString(),
                        'manana' => $manana->toDateString(),
                        default => null,
                    },
                    'domicilio_monto' => $estado === 'solicitado' ? null : $precio,
                    'domicilio_repartidor' => null,
                    'domicilio_repartidor_id' => $repartidor,
                    'estado' => $entregado ? 'entregado' : 'pendiente',
                    'entregado_por' => $entregado ? $repartidor : null,
                    'retirado_por' => $entregado ? $nombre : null,
                    'fecha_entrega' => $entregado
                        ? $hoy->copy()->setTime(10 + $i % 3, 15 * ($i % 4))->setTimezone(config('app.timezone'))
                        : null,
                    'created_at' => now()->subDays(1 + $i % 4),
                    'updated_at' => now(),
                ]);
                $paquete->save();
            }
        });

        $this->command->info('Listo: ' . count(self::DOMICILIOS) . ' domicilios de prueba (se borraron ' . $borrados . ' anteriores).');
    }
}