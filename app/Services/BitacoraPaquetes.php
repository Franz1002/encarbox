<?php

namespace App\Services;

use App\Filament\Resources\PackageResource;
use App\Models\Bitacora;
use App\Models\Package;
use App\Support\Telefono;
use Illuminate\Support\Carbon;

/**
 * Los paquetes que un administrador edita o borra, en la bitácora (App\Models\Bitacora). Solo lo que se
 * hace con "Editar" (PackageResource\Pages\EditPackage): registrar, cobrar y entregar siguen su camino y
 * quedan en el libro de caja.
 */
final class BitacoraPaquetes
{
    /** Columna => cómo se llama en el formulario. */
    private const CAMPOS = [
        'estado' => 'Estado',
        'destinatario_nombre' => 'Destinatario',
        'destinatario_telefono' => 'Celular del destinatario',
        'destinatario_ci' => 'Carnet del destinatario',
        'remitente_nombre' => 'Remitente',
        'remitente_telefono' => 'Celular del remitente',
        'descripcion' => 'Descripción',
        'bultos' => 'Bultos',
        'ubicacion' => 'Casillero',
        'costo_almacenaje' => 'Tarifa de almacenaje',
        'estado_recepcion' => 'Estado al recibir',
        'fragil' => 'Frágil',
        'contiene_valores' => 'Contiene valores',
        'valor_declarado' => 'Valor declarado',
        'domicilio' => 'Entrega a domicilio',
        'domicilio_direccion' => 'Dirección',
        'domicilio_monto' => 'Monto del domicilio',
        'observaciones' => 'Observaciones',
    ];

    private const ESTADOS = [
        'pendiente' => 'Pendiente',
        'entregado' => 'Entregado',
        'abandonado' => 'Abandonado',
        'devuelto' => 'Devuelto al remitente',
        'en_camino' => 'En camino a otra sucursal',
        'enviado' => 'Enviado a otro lugar',
    ];

    /** Se acaba de guardar el formulario de "Editar": anota lo que cambió. */
    public static function editado(Package $paquete): void
    {
        Bitacora::sinFrenar(fn () => self::anotarCambios($paquete));
    }

    private static function anotarCambios(Package $paquete): void
    {
        // En el orden del formulario; lo que no está en la lista, al final
        $cambios = array_diff_key($paquete->getChanges(), ['updated_at' => true]);
        $cambios = array_intersect_key(array_replace(self::CAMPOS, $cambios), $cambios);

        if ($cambios === []) {
            return;
        }

        $antes = $paquete->getPrevious();
        $lineas = [];

        foreach ($cambios as $campo => $nuevo) {
            $lineas[] = Bitacora::cambio(
                self::CAMPOS[$campo] ?? ucfirst(str_replace('_', ' ', $campo)),
                self::valor($campo, $antes[$campo] ?? null),
                self::valor($campo, $nuevo),
            );
        }

        Bitacora::anotar('paquetes', 'Editó el paquete ' . $paquete->codigo, $paquete, $lineas);
    }

    /** Se borró desde "Editar": queda cómo era, porque el paquete ya no está para mirarlo. */
    public static function borrado(Package $paquete): void
    {
        Bitacora::sinFrenar(fn () => Bitacora::anotar('paquetes', 'Borró el paquete ' . $paquete->codigo, $paquete, [
            Bitacora::dato('Recibo', $paquete->lote),
            Bitacora::dato('Destinatario', $paquete->destinatario_nombre),
            Bitacora::dato('Celular del destinatario', Telefono::corto($paquete->destinatario_telefono)),
            Bitacora::dato('Estado', self::valor('estado', $paquete->estado)),
            Bitacora::dato('Registrado', $paquete->created_at ? Carbon::parse($paquete->created_at)->format('d/m/Y H:i') : null),
        ]));
    }

    /** Un valor como lo vería el personal: "Bs 3", "Sí", "Caja golpeada", "71234567". */
    private static function valor(string $campo, mixed $valor): mixed
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return match ($campo) {
            'estado' => self::ESTADOS[$valor] ?? $valor,
            'estado_recepcion' => PackageResource::ESTADOS_RECEPCION[$valor] ?? $valor,
            'fragil', 'contiene_valores', 'domicilio' => (bool) $valor,
            'costo_almacenaje', 'valor_declarado', 'domicilio_monto' => CobroDomicilio::bs((float) $valor),
            'destinatario_telefono', 'remitente_telefono' => Telefono::corto((string) $valor),
            default => $valor,
        };
    }
}
