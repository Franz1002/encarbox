<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Vendedor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * La página de una vendedora, de ejemplo, para grabar videos (22 de diciembre, a pedido de Franz): «Mis paquetes»,
 * pasando de «Entregados» a «En la oficina», y el aviso ámbar de los siete días. Es la misma página que abren ellas
 * (publico/vendedor.blade.php), con una tienda y clientes inventados: así el video muestra la de verdad, y si la página
 * cambia, esta también. La demo no servía: lleva una franja que dice «Demo» en todas las pantallas.
 *
 * Nada se guarda ni sale: los paquetes se arman en memoria, sin tocar la base (sus números son negativos: ninguno de
 * verdad los tiene), y public/js/simulador-vendedora.js no deja mandar formularios ni salir a WhatsApp.
 */
final class SimuladorVendedora
{
    public const TIENDA = 'Tienda Luna';

    /** Hace de enlace al armar la página; el controlador lo cambia por la dirección del simulador. */
    public const ENLACE = 'EjemploParaGrabar000';

    /**
     * Los paquetes: número, cliente, qué es, hace cuántos días lo dejó, y cómo va (a los tantos días de dejarlo se
     * entregó, o el estado de su domicilio). El de Luis Vargas lleva justo siete días: el del aviso ámbar.
     */
    private const PAQUETES = [
        ['ENB-K7R2MA', 'Daniela Rocha', 'Vestido azul, talla M', 1, 'oficina', null],
        ['ENB-P4X9TE', 'José Mamani', 'Zapatillas blancas', 1, 'oficina', null],
        ['ENB-H8C3WN', 'Carla Mendoza', 'Cartera negra', 1, 'domicilio', 'programado'],
        ['ENB-B5J7QD', 'Sofía Lima', 'Set de maquillaje', 2, 'domicilio', 'en_ruta'],
        ['ENB-R7E2GX', 'Luis Vargas', 'Mochila escolar', 7, 'oficina', null],
        ['ENB-M9F4ZK', 'Ana Rojas', 'Blusa roja', 3, 'entregado', 2],
        ['ENB-W6A5PC', 'Rosa Quispe', 'Perfume', 4, 'entregado', 1],
        ['ENB-D3N8YH', 'Marisol Flores', 'Chompa beige', 5, 'entregado', 2],
        ['ENB-T2V6LR', 'Pedro Gutiérrez', 'Audífonos', 6, 'entregado', 3],
        ['ENB-C8Q4JB', 'Valeria Soto', 'Conjunto deportivo', 8, 'entregado', 1],
        ['ENB-X5G9SU', 'Marco Aguilar', 'Casaca de jean', 9, 'entregado', 4],
    ];

    public static function vendedor(): Vendedor
    {
        return (new Vendedor())->forceFill(['id' => -1, 'nombre' => self::TIENDA, 'telefono' => '+59170000055', 'enlace' => self::ENLACE]);
    }

    /** Sin guardar, los más nuevos primero, como en la página de verdad. */
    public static function paquetes(): Collection
    {
        return collect(self::PAQUETES)->map(function (array $datos, int $i): Package {
            [$codigo, $cliente, $que, $dias, $va, $dato] = $datos;
            // A media mañana de ese día: a cualquier hora que se grabe, ya pasó
            $dejado = now()->subDays($dias)->setTime(10, 12 + $i * 3);

            return (new Package())->forceFill([
                'id' => -1 - $i,
                'codigo' => $codigo,
                'destinatario_nombre' => $cliente,
                'destinatario_telefono' => '+5917000' . (201 + $i) . '0',
                'descripcion' => $que,
                'estado' => $va === 'entregado' ? 'entregado' : 'pendiente',
                'domicilio' => $va === 'domicilio',
                'domicilio_estado' => $va === 'domicilio' ? $dato : null,
                'domicilio_pagado_at' => $va === 'domicilio' ? $dejado->copy()->addHours(2) : null,
                'fecha_entrega' => $va === 'entregado' ? $dejado->copy()->addDays($dato)->setTime(16, 5 + $i * 4) : null,
                'created_at' => $dejado,
                'updated_at' => $dejado,
            ])->setRelation('sucursal', null)->setRelation('sucursalOrigen', null);
        })->values();
    }

    public static function paquete(string $codigo): ?Package
    {
        return self::paquetes()->firstWhere('codigo', mb_strtoupper($codigo));
    }

    /** Lo que recibe la página (lo mismo que arma VendedorController::pagina con una de verdad). */
    public static function datos(): array
    {
        $paquetes = self::paquetes();

        return [
            'simulado' => true,
            'logoDeEjemplo' => asset('img/sitio/tienda-ejemplo.webp'),
            'vendedor' => self::vendedor(),
            'avisos' => [],
            'paquetes' => $paquetes,
            'resumen' => EnlaceVendedor::resumen($paquetes),
            'mesesAnteriores' => [now()->format('Y-m') => now()->locale('es')->isoFormat('MMMM')],
            'mesElegido' => null,
            'paquetesDelMes' => null,
            'pedidos' => collect(),
            'hayClientes' => false,
            'recojo' => ['pendiente' => null, 'cambiar' => false, 'recogido' => null],
            'diasRecojo' => PedirRecojo::dias(),
            'meses' => [self::mes($paquetes)],
        ];
    }

    /** El camino de uno, con «Le avisamos a su cliente», que en uno de verdad sale de los mensajes enviados. */
    public static function pasos(Package $p): array
    {
        $pasos = PaqueteDelVendedor::pasos($p);
        $recibido = $pasos[0];
        array_splice($pasos, 1, 0, [['titulo' => 'Le avisamos a su cliente', 'detalle' => $recibido['detalle'], 'estado' => 'hecho']]);

        return $pasos;
    }

    /** El buscador: por el nombre, el número o qué es. Null si es muy corto. */
    public static function buscar(string $texto): ?array
    {
        $plano = fn (string $t): string => Str::lower(Str::ascii($t));

        if (mb_strlen(trim($texto)) < 2) {
            return null;
        }

        $encontrados = self::paquetes()->filter(fn (Package $p): bool => str_contains(
            $plano("{$p->destinatario_nombre} {$p->codigo} {$p->descripcion}"),
            $plano(trim($texto)),
        ))->values();

        return ['paquetes' => $encontrados, 'total' => $encontrados->count()];
    }

    private static function mes(Collection $paquetes): array
    {
        $resumen = EnlaceVendedor::resumen($paquetes);

        return [
            'mes' => Carbon::now()->startOfMonth(),
            'dejados' => $paquetes->count(),
            'entregados' => $resumen['entregados'],
            'en_oficina' => $resumen['entregados'],
            'a_domicilio' => 0,
            'por_entregar' => $resumen['oficina'] + $resumen['domicilio'],
            'vencidos' => 0,
            'devueltos' => 0,
            'pagado' => 0,
            'pagados' => 0,
        ];
    }
}
