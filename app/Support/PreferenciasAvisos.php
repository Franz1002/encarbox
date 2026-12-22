<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Qué avisos quiere cada persona (desde el 23 de noviembre, a pedido de Franz, con las opciones recomendadas): por
 * grupos, la campana y el celular por separado, y si la campana suena. Se elige en "Mi cuenta". Sin elegir, todo
 * encendido, como hasta entonces.
 *
 * Los grupos, con los tipos de aviso de cada uno (AvisosPanel::TIPOS):
 * - domicilios: el pedido nuevo o repetido, el comprobante y el cobro por vencer o vencido (los que también van al
 *   celular, AvisosCelular::TIPOS);
 * - mensajes: los mensajes de clientes que el sistema no atiende solo;
 * - impresora: la impresora desconectada o trabada en Windows y los tickets que no salieron o vencieron.
 * Al celular van los de domicilios y, desde el 30 de noviembre, los mensajes: los demás son solo de la campana.
 *
 * Es de la persona sobre su propia cuenta: se guarda sin pasar por la bitácora (como OpcionesRegistro).
 */
final class PreferenciasAvisos
{
    public const GRUPOS = [
        'domicilios' => ['pedido', 'otra_vez', 'comprobante', 'por_vencer', 'vencido'],
        'mensajes' => ['mensaje'],
        'impresora' => ['impresora', 'ticket_fallido', 'ticket_vencido', 'impresora_windows'],
        // Desde el 27 de noviembre: alguien pidió ser vendedor desde el sitio (App\Services\SolicitudesVendedor), y un
        // vendedor pidió un recojo desde su enlace, lo cambió o lo canceló (App\Services\PedirRecojo). Y desde el 22 de
        // diciembre, lo que pide sobre un paquete (App\Services\SolicitudesPaquete)
        'vendedores' => ['solicitud_vendedor', 'recojo_pedido', 'recojo_cancelado', 'solicitud_paquete'],
        // Desde el 3 de diciembre: un error del sistema, solo al superusuario (App\Services\ErroresSistema)
        'sistema' => ['error_sistema'],
        // Desde el 3 de diciembre: una calificación de 1 o 2 estrellas, a los administradores (App\Services\Calificaciones)
        'calificaciones' => ['calificacion_mala'],
    ];

    /** Los grupos que también pueden ir al celular. */
    public const AL_CELULAR = ['domicilios', 'mensajes'];

    /**
     * Lo que eligió (o todo encendido).
     *
     * @return array{campana: array<string, bool>, celular: array<string, bool>, sonido: bool}
     */
    public static function de(?User $usuario): array
    {
        $guardado = is_array($usuario?->preferencias_avisos) ? $usuario->preferencias_avisos : [];
        $campana = [];
        $celular = [];

        foreach (array_keys(self::GRUPOS) as $grupo) {
            $campana[$grupo] = (bool) ($guardado['campana'][$grupo] ?? true);
        }

        foreach (self::AL_CELULAR as $grupo) {
            $celular[$grupo] = (bool) ($guardado['celular'][$grupo] ?? true);
        }

        return ['campana' => $campana, 'celular' => $celular, 'sonido' => (bool) ($guardado['sonido'] ?? true)];
    }

    /** El grupo de un tipo de aviso, o null si no es de ninguno (ese aviso le llega a todos, como antes). */
    public static function grupoDe(string $tipo): ?string
    {
        foreach (self::GRUPOS as $grupo => $tipos) {
            if (in_array($tipo, $tipos, true)) {
                return $grupo;
            }
        }

        return null;
    }

    /** ¿Esta persona quiere este aviso en la campana ($donde = "campana") o en el celular ("celular")? */
    public static function quiere(User $usuario, string $donde, string $tipo): bool
    {
        $grupo = self::grupoDe($tipo);

        if ($grupo === null) {
            return true;
        }

        return self::de($usuario)[$donde][$grupo] ?? ($donde === 'campana');
    }

    /**
     * Solo los que quieren ese aviso ahí.
     *
     * @param  Collection<int, User>  $usuarios
     * @return Collection<int, User>
     */
    public static function filtrar(Collection $usuarios, string $donde, string $tipo): Collection
    {
        return $usuarios->filter(fn (User $usuario): bool => self::quiere($usuario, $donde, $tipo))->values();
    }

    /**
     * Guarda lo elegido. Llega como en el formulario: casillas sueltas; lo que no venga queda como estaba.
     *
     * @param  array{campana?: array<string, mixed>, celular?: array<string, mixed>, sonido?: mixed}  $elegido
     */
    public static function guardar(User $usuario, array $elegido): void
    {
        $actual = self::de($usuario);

        foreach (['campana', 'celular'] as $donde) {
            foreach (array_keys($actual[$donde]) as $grupo) {
                if (array_key_exists($grupo, (array) ($elegido[$donde] ?? []))) {
                    $actual[$donde][$grupo] = (bool) $elegido[$donde][$grupo];
                }
            }
        }

        if (array_key_exists('sonido', $elegido)) {
            $actual['sonido'] = (bool) $elegido['sonido'];
        }

        // Sin eventos: es una preferencia de la persona sobre su propia cuenta, no un cambio de sus datos
        $usuario->forceFill(['preferencias_avisos' => $actual])->saveQuietly();
    }
}
