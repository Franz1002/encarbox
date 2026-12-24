<?php

namespace App\Support;

use App\Models\Package;
use App\Models\User;
use App\Services\CobroDomicilio;
use Illuminate\Database\Eloquent\Builder;

/**
 * Qué puede hacer cada rol. Es la tabla de permisos que confirmó Franz el 17 de noviembre de 2026
 * (documento del proyecto `claude/plan-seguridad-pruebas-y-mejoras.md`):
 *
 *                                                  Admin   Caja                          Repartidor
 *   Registrar paquetes y entregar en la oficina     sí      sí                            no
 *   Cobrar domicilios y confirmar pagos             sí      sí                            no
 *   Asignar repartidor                              sí      sí, con el pago comprobado    no
 *   Mi ruta y entregar a domicilio                  sí      no                            solo lo suyo
 *   Caja: libro, reporte por fecha y cierre         sí      sí (el libro, solo verlo)     no
 *   Caja ahora: cuánto tendría que haber (desde     sí      sí (anotar el cambio, no)     no
 *   el 2 de dic.)
 *   Inicio: el resumen del negocio, igual para      sí      sí                            no
 *   los dos (desde el 2 de dic.)
 *   Conversaciones de WhatsApp                      sí      sí                            no
 *   Usuarios                                        sí      no                            no
 *   Zonas y precios, QR de cobro, Uso de mapas,     sí      ver, sin cambiar              no
 *   Costos de WhatsApp
 *   Reporte de domicilios (desde el 18 de nov.)     sí      no                            no
 *   Anotar una incidencia (desde el 18 de nov.)     sí      sí                            en sus paquetes
 *   Incidencias: la lista y las fotos               sí      sí                            no
 *   Resolver una incidencia                         sí      no                            no
 *   Casilleros: verlos, «Está lleno» y cambiar      sí      sí                            no
 *   un paquete de casillero (desde el 19 de nov.)
 *   Armar los casilleros y sus ajustes              sí      ver, sin cambiar              no
 *   Impresora: si está conectada, sus tickets y     sí      sí                            no
 *   sus avisos (desde el 20 de nov.)
 *
 * El superusuario es un administrador que, además, nadie más puede cambiar (mira User::protegidaPara).
 * Una pantalla nueva pregunta aquí (Permisos::puede) en vez de preguntar por el nombre del rol: así la
 * tabla vive en un solo lugar.
 */
final class Permisos
{
    public const ADMIN = 'admin';

    public const CAJA = 'cajero';

    public const REPARTIDOR = 'repartidor';

    /** Los roles, con el nombre que ve el personal. */
    public const ROLES = [
        self::ADMIN => 'Administrador',
        self::CAJA => 'Caja',
        self::REPARTIDOR => 'Repartidor',
    ];

    /** Registrar paquetes, verlos en Paquetes y entregarlos en la oficina. */
    public const REGISTRAR = 'registrar';

    /** Cobrar domicilios, enviar el cobro, confirmar pagos y quitar el domicilio. */
    public const COBRAR = 'cobrar';

    /** Asignar repartidor. Caja, solo con el pago comprobado (puedeAsignar). */
    public const ASIGNAR = 'asignar';

    /** Mi ruta, salir a ruta, "no estaba" y entregar a domicilio. El repartidor, solo lo suyo. */
    public const REPARTIR = 'repartir';

    /** El Mapa de domicilios, con los domicilios de todos. */
    public const VER_DOMICILIOS = 'ver_domicilios';

    /** El libro de caja, el reporte por fecha y el cierre de caja. */
    public const VER_CAJA = 'ver_caja';

    public const CONVERSACIONES = 'conversaciones';

    public const USUARIOS = 'usuarios';

    /** Mirar Zonas y precios, QR de cobro, Uso de mapas y Costos de WhatsApp. */
    public const VER_AJUSTES = 'ver_ajustes';

    /** Cambiar lo de esas cuatro pantallas y, desde el 2 de diciembre, anotar el cambio de la caja en «Caja ahora». */
    public const CAMBIAR_AJUSTES = 'cambiar_ajustes';

    /** El reporte de domicilios: compara a los repartidores entre sí (lo decidió Franz el 18 de noviembre). */
    public const VER_REPORTES = 'ver_reportes';

    /**
     * Anotar un problema con un paquete (App\Services\Incidencias). Lo decidió Franz el 18 de noviembre: anotan
     * todos; el repartidor, solo en sus paquetes (puedeAnotarIncidencia).
     */
    public const ANOTAR_INCIDENCIAS = 'anotar_incidencias';

    /** La lista de Incidencias y sus fotos. */
    public const VER_INCIDENCIAS = 'ver_incidencias';

    /** Escribir cómo se resolvió una incidencia (cerrarla) y volver a abrirla: solo los administradores. */
    public const RESOLVER_INCIDENCIAS = 'resolver_incidencias';

    /**
     * La pantalla Casilleros, "Está lleno", "Tiene lugar" y "Cambiar casillero" (App\Services\Casilleros): lo hace quien
     * está en el mostrador, varias veces al día.
     */
    public const CASILLEROS = 'casilleros';

    /** Armar el mueble y sus ajustes (filas, columnas, lugares, orden, "No usar"): cambia casi nunca. */
    public const ARMAR_CASILLEROS = 'armar_casilleros';

    /**
     * La página "Impresora", su ícono arriba y sus avisos en la campana (App\Services\ColaImpresion): si la PC de la
     * oficina está conectada, los tickets que no salieron, "Volver a imprimir" y "Quitar". Lo eligió Franz el 20 de
     * noviembre: los que registran e imprimen.
     */
    public const IMPRESORA = 'impresora';

    /**
     * «Caja ahora» (App\Services\CajaAhora): cuánta plata tendría que haber en este momento, en efectivo y por QR.
     * Administradores y caja. El 2 de diciembre Franz la eligió primero solo para administradores (para que quien
     * cierra la caja contara sin saber cuánto debería haber) y ese mismo día, al pedir que Inicio sea igual para
     * todos, la abrió también a caja: el mismo dato ya está en Inicio y en el libro de caja. Anotar el cambio sigue
     * siendo de administradores (CAMBIAR_AJUSTES).
     */
    public const CAJA_AHORA = 'caja_ahora';

    /**
     * El «Resumen del negocio» de Inicio (App\Services\ResumenNegocio): los paquetes, los ingresos, lo que hizo cada
     * uno y lo que hay que atender, con el filtro de período. Hasta el 2 de diciembre era solo de administradores y
     * caja veía nada más que su turno; ese día Franz pidió que todos vean lo mismo. El repartidor no tiene Inicio.
     */
    public const VER_RESUMEN = 'ver_resumen';

    /** Anotar una salida de la caja, un gasto o un retiro (V4, parte 4c, 21 de diciembre; Franz eligió 2A). */
    public const SALIDAS = 'salidas';

    /** El sorteo con ruleta del live (App\Services\Sorteos, 24 de diciembre): administradores y caja. */
    public const SORTEO = 'sorteo';

    /** Administración → Sucursales (V4, 21 de diciembre): la dirección, la ubicación, los celulares y el horario. */
    public const SUCURSALES = 'sucursales';

    /**
     * Lo de toda la empresa, que solo cambia el administrador general (V4, parte 4a, 21 de diciembre; lo eligió Franz):
     * un administrador de una sucursal (con sucursal en su cuenta) hace todo lo del día a día, pero no Usuarios, ni
     * cambiar Sucursales, ni los ajustes de empresa (zonas, QR de cobro, promociones, costos, respuestas rápidas y el
     * cambio de «Caja ahora»): esos los ve sin cambiarlos, como caja (VER_AJUSTES).
     */
    private const SOLO_GENERAL = [self::USUARIOS, self::CAMBIAR_AJUSTES, self::SUCURSALES];

    private const TABLA = [
        self::REGISTRAR => [self::ADMIN, self::CAJA],
        self::COBRAR => [self::ADMIN, self::CAJA],
        self::ASIGNAR => [self::ADMIN, self::CAJA],
        self::REPARTIR => [self::ADMIN, self::REPARTIDOR],
        self::VER_DOMICILIOS => [self::ADMIN, self::CAJA],
        self::VER_CAJA => [self::ADMIN, self::CAJA],
        self::CONVERSACIONES => [self::ADMIN, self::CAJA],
        self::USUARIOS => [self::ADMIN],
        self::VER_AJUSTES => [self::ADMIN, self::CAJA],
        self::CAMBIAR_AJUSTES => [self::ADMIN],
        self::VER_REPORTES => [self::ADMIN],
        self::ANOTAR_INCIDENCIAS => [self::ADMIN, self::CAJA, self::REPARTIDOR],
        self::VER_INCIDENCIAS => [self::ADMIN, self::CAJA],
        self::RESOLVER_INCIDENCIAS => [self::ADMIN],
        self::CASILLEROS => [self::ADMIN, self::CAJA],
        self::ARMAR_CASILLEROS => [self::ADMIN],
        self::IMPRESORA => [self::ADMIN, self::CAJA],
        self::CAJA_AHORA => [self::ADMIN, self::CAJA],
        self::VER_RESUMEN => [self::ADMIN, self::CAJA],
        self::SUCURSALES => [self::ADMIN],
        self::SALIDAS => [self::ADMIN, self::CAJA],
        self::SORTEO => [self::ADMIN, self::CAJA],
    ];

    /** ¿Esta persona (sin decir quién, la de la sesión) puede hacer esto? Una cuenta desactivada, nada. */
    public static function puede(string $accion, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        if (! $usuario instanceof User || ! $usuario->activo) {
            return false;
        }

        if (in_array($accion, self::SOLO_GENERAL, true) && $usuario->sucursal_id !== null) {
            return false;
        }

        return $usuario->hasAnyRole(self::TABLA[$accion] ?? []);
    }

    /**
     * El administrador general: el de «Todas» (sin sucursal en su cuenta). Ve y cambia lo de todas las sucursales. Uno
     * con sucursal es el administrador de esa sucursal (V4, parte 4a).
     */
    public static function esAdminGeneral(?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        return self::esAdmin($usuario) && $usuario->sucursal_id === null;
    }

    /** El superusuario (la cuenta de Franz): el único que ve la bitácora y el registro de accesos y quita bloqueos. */
    public static function esSuperusuario(?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        return $usuario instanceof User && (bool) $usuario->activo && (bool) $usuario->superusuario;
    }

    public static function esAdmin(?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        return $usuario instanceof User && (bool) $usuario->activo && $usuario->hasRole(self::ADMIN);
    }

    /**
     * ¿Puede asignar (o quitar) el repartidor de este domicilio? El administrador, siempre que esté
     * pendiente; caja, solo cuando el pago ya está comprobado (la tabla: "con el pago comprobado").
     */
    public static function puedeAsignar(Package $paquete, ?User $usuario = null): bool
    {
        if (! self::puede(self::ASIGNAR, $usuario)) {
            return false;
        }

        return self::esAdmin($usuario) || CobroDomicilio::pagado($paquete);
    }

    /**
     * ¿Puede entregar este domicilio? El administrador, cualquiera; el repartidor, solo los suyos que ya
     * están pagados y listos para salir o en camino.
     */
    public static function puedeRepartir(Package $paquete, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        if (! self::puede(self::REPARTIR, $usuario)) {
            return false;
        }

        if (self::esAdmin($usuario)) {
            return true;
        }

        return (int) $paquete->domicilio_repartidor_id === (int) $usuario->id
            && in_array((string) $paquete->domicilio_estado, EstadoDomicilio::EN_RUTA, true);
    }

    /**
     * ¿Puede entregarlo cobrando en la puerta (efectivo o QR)? Un domicilio con el cobro enviado y sin pagar
     * (CobroDomicilio::seCobraEnLaPuerta): el administrador, cualquiera; el repartidor, solo los que le asignaron.
     * Caja no reparte.
     */
    public static function puedeCobrarEnLaPuerta(Package $paquete, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        if (! self::puede(self::REPARTIR, $usuario) || ! CobroDomicilio::seCobraEnLaPuerta($paquete)) {
            return false;
        }

        return self::esAdmin($usuario) || (int) $paquete->domicilio_repartidor_id === (int) $usuario?->id;
    }

    /**
     * ¿Puede anotar una incidencia de este paquete? Administradores y caja, en cualquiera (son quienes ven
     * Paquetes); el repartidor, solo en los que lleva o llevó (los de su Mi ruta).
     */
    public static function puedeAnotarIncidencia(Package $paquete, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        if (! self::puede(self::ANOTAR_INCIDENCIAS, $usuario)) {
            return false;
        }

        if (self::puede(self::REGISTRAR, $usuario)) {
            return true;
        }

        return $paquete->domicilio_repartidor_id !== null
            && (int) $paquete->domicilio_repartidor_id === (int) $usuario->id;
    }

    /** Quienes pueden llevar un domicilio: los administradores y los repartidores con la cuenta activa. */
    public static function repartidores(): Builder
    {
        return self::quienesPueden(self::REPARTIR)->orderBy('name');
    }

    /** Las cuentas activas que pueden hacer esto. Por ejemplo, quienes cobran: les llegan los avisos al celular. */
    public static function quienesPueden(string $accion): Builder
    {
        return User::query()
            ->where('activo', true)
            ->whereHas('roles', fn (Builder $q) => $q->whereIn('name', self::TABLA[$accion] ?? []))
            // Lo de toda la empresa, solo el general (como puede())
            ->when(in_array($accion, self::SOLO_GENERAL, true), fn (Builder $q) => $q->whereNull('sucursal_id'));
    }
}
