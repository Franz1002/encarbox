<?php

namespace App\Services;

use App\Models\Casillero;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Las sucursales (V4, 21 de diciembre, a pedido de Franz). Lo decidido ese día, con las opciones recomendadas:
 *
 * - Una sola fuente: la dirección, la ubicación, los celulares y el horario de la oficina salen de la tabla
 *   `sucursales`, no de config/encarbox.php. Mientras todo el sistema trabaja con una sola oficina, al arrancar se
 *   toma la principal (Cochabamba) y se pone en config (aplicarAConfig): los unos 60 lugares que leen
 *   config('encarbox.sitio'), config('encarbox.oficina') y config('encarbox.negocio') siguen igual, pero lo que se
 *   cambia en el panel les llega sin tocar código. En el paso siguiente de la V4 cada lugar va a leer la sucursal de su
 *   paquete. Lo que queda en config es solo el valor con el que arranca si la tabla todavía no existe (antes de
 *   migrar, o en las pruebas).
 * - El horario se carga por tramos (días, abre y cierra) y la frase del sitio y el texto corto del ticket se arman
 *   solos (frase, corto). El ticket quedó parejo: «Lun-Vie 9-19 · Sab 9-17 · Dom 9-14».
 * - La cambia el administrador (Administración → Sucursales), con la bitácora.
 */
final class Sucursales
{
    /** El orden de la semana y cómo se escribe cada día: en la frase (plural) y en el ticket (sin acentos). */
    public const DIAS = [
        'Monday' => ['lunes', 'Lun'],
        'Tuesday' => ['martes', 'Mar'],
        'Wednesday' => ['miércoles', 'Mie'],
        'Thursday' => ['jueves', 'Jue'],
        'Friday' => ['viernes', 'Vie'],
        'Saturday' => ['sábados', 'Sab'],
        'Sunday' => ['domingos', 'Dom'],
    ];

    /** Lo que entra en una línea del ticket térmico. */
    public const LARGO_TICKET = 48;

    private static ?Sucursal $principal = null;

    private static bool $leida = false;

    /** La sucursal principal (Cochabamba), leída una vez por pedido. Sin la tabla (antes de migrar), null. */
    public static function principal(): ?Sucursal
    {
        if (! self::$leida) {
            self::$leida = true;

            try {
                self::$principal = Sucursal::query()->where('principal', true)->first();
            } catch (Throwable) {
                // La tabla todavía no existe (antes de `migrate`, o al arrancar las pruebas): queda lo de config
                self::$principal = null;
            }
        }

        return self::$principal;
    }

    /** ¿El pedido es del panel? Lo marca App\Http\Middleware\PanelPorSucursal (también en los de Livewire). */
    private static bool $enPanel = false;

    /** La sucursal que se filtra en este pedido, ya calculada (por cuenta). */
    private static array $filtros = [];

    /** Las sucursales activas, leídas una vez por pedido. */
    private static ?array $activas = null;

    /** Marca si el pedido es del panel; devuelve cómo estaba, para volver a dejarlo así. */
    public static function enPanel(bool $si): bool
    {
        $antes = self::$enPanel;
        self::$forzada = null;
        self::$enPanel = $si;
        self::$filtros = [];
        self::$activas = null;

        return $antes;
    }

    /**
     * La sucursal cuyos paquetes ve quien está en el panel (V4, parte 4b, 21 de diciembre; Franz eligió 1A): caja y un
     * administrador de sucursal, la suya; el administrador general, la que eligió en el selector (null, «Todas»). El
     * repartidor no se filtra: lleva paquetes de cualquier sucursal (lo eligió Franz) y ya ve solo lo que le asignan.
     * Fuera del panel (el seguimiento web, la página del vendedor, WhatsApp, la cola) no se filtra nada.
     */
    public static function filtro(): ?int
    {
        $usuario = auth()->user();

        if (! self::$enPanel || ! $usuario instanceof User) {
            return null;
        }

        // Dentro de conOficina, esa: si no, desde Cochabamba no se vería lo que ya ocupa el mueble de Quillacollo al
        // elegirle un casillero a lo que viaja para allá (App\Services\Traslados)
        if (self::$forzada !== null) {
            return self::$forzada;
        }

        $clave = $usuario->getKey();

        if (! array_key_exists($clave, self::$filtros)) {
            self::$filtros[$clave] = match (true) {
                $usuario->hasRole(Permisos::REPARTIDOR) => null,
                $usuario->sucursal_id !== null => (int) $usuario->sucursal_id,
                // El general: la que eligió, si sigue activa
                $usuario->sucursal_vista_id !== null && array_key_exists((int) $usuario->sucursal_vista_id, self::activas()) => (int) $usuario->sucursal_vista_id,
                default => null,
            };
        }

        return self::$filtros[$clave];
    }

    /** Se olvida lo calculado (al cambiar el selector). */
    public static function olvidarFiltro(): void
    {
        self::$filtros = [];
        self::$activas = null;
    }

    /**
     * Las sucursales activas, la principal primero.
     *
     * @return array<int, string> id => nombre
     */
    public static function activas(): array
    {
        return self::$activas ??= Sucursal::query()->where('activa', true)->orderByDesc('principal')->orderBy('id')->pluck('nombre', 'id')->all();
    }

    /**
     * La caja que se mira y se cierra (V4, parte 4c: una caja por sucursal, lo pidió Franz): la de quien la abre, o la
     * que eligió el general arriba. El general en «Todas», con una sola sucursal activa, la principal; con varias, null:
     * la pantalla le pide que elija una (no se suma ni se cierra la plata de dos oficinas a la vez).
     */
    public static function deLaCaja(): ?int
    {
        return self::deLaOficina();
    }

    /** La oficina con la que se trabaja un momento a propósito (conOficina). */
    private static ?int $forzada = null;

    /**
     * La oficina de la que se habla: su caja (V4, 4c), su mueble de casilleros y su inventario (4d). La de quien está
     * en el panel, o la que eligió el general arriba; el general en «Todas», con una sola sucursal activa, la principal;
     * con varias, null (la pantalla pide elegir una). Dentro de conOficina, la que se pidió.
     */
    public static function deLaOficina(): ?int
    {
        if (self::$forzada !== null) {
            return self::$forzada;
        }

        $filtro = self::filtro();

        if ($filtro !== null) {
            return $filtro;
        }

        $usuario = auth()->user();

        if ($usuario instanceof User && $usuario->sucursal_id !== null) {
            return (int) $usuario->sucursal_id;
        }

        return self::hayVarias() ? null : self::idPrincipal();
    }

    /**
     * Hace algo con otra oficina (V4, 4d): el registro del general que eligió la sucursal en el formulario, y el
     * traslado, que elige un casillero libre de la oficina de destino. Al terminar, vuelve a la de antes.
     *
     * @template T
     * @param  callable(): T  $hacer
     * @return T
     */
    public static function conOficina(?int $sucursal, callable $hacer): mixed
    {
        $antes = self::$forzada;
        self::$forzada = $sucursal;

        try {
            return $hacer();
        } finally {
            self::$forzada = $antes;
        }
    }

    /** El número de la principal, leído de la base (no de lo que se leyó al arrancar). */
    public static function idPrincipal(): ?int
    {
        $id = Sucursal::query()->where('principal', true)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** ¿Hay más de una sucursal atendiendo? Recién ahí aparecen el selector y el nombre de la sucursal arriba. */
    public static function hayVarias(): bool
    {
        return count(self::activas()) > 1;
    }

    /** ¿El registro tiene que preguntar la sucursal? Solo al general mirando «Todas», con más de una activa (3A). */
    public static function pideElegir(): bool
    {
        return self::$enPanel && Permisos::esAdminGeneral() && self::filtro() === null && self::hayVarias();
    }

    /**
     * La sucursal de un paquete nuevo que no la dice: la que filtra quien registra; si no, la de su cuenta; si no (el
     * general en «Todas», WhatsApp, la tienda), la principal.
     */
    public static function paraRegistrar(): ?int
    {
        $usuario = auth()->user();

        return self::filtro()
            ?? ($usuario instanceof User && $usuario->sucursal_id !== null ? (int) $usuario->sucursal_id : null)
            ?? self::idPrincipal();
    }

    /**
     * Las cuentas sin sucursal que no son de un administrador pasan a la principal (V4, parte 4a). Lo corrió la migración
     * `add_sucursal_to_users_table` con las cuentas de ese día: los administradores quedaron en «Todas» (el general) y
     * caja y los repartidores en Cochabamba. Devuelve cuántas cambió.
     */
    public static function asignarCuentas(): int
    {
        $principal = DB::table('sucursales')->where('principal', true)->value('id');

        if ($principal === null) {
            return 0;
        }

        $administradores = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', Permisos::ADMIN)
            ->where('model_has_roles.model_type', User::class)
            ->pluck('model_has_roles.model_id');

        return DB::table('users')
            ->whereNull('sucursal_id')
            ->whereNotIn('id', $administradores)
            ->update(['sucursal_id' => $principal]);
    }

    /**
     * Le da a una sucursal el mismo mueble de casilleros que la principal, con sus ajustes y el automático encendido
     * (V4, parte 4d, 21 de diciembre; Franz: «ya están haciendo las etiquetas igual que en Cochabamba, tiene que
     * funcionar automático como en Cochabamba»). Desde ahí es suyo: se cambia aparte, si agregan otro mueble. No hace
     * nada si la sucursal ya tiene casilleros o si es la principal. Devuelve cuántos casilleros copió.
     */
    public static function copiarMueble(int $destino): int
    {
        $principal = self::idPrincipal();

        if ($principal === null || $destino === $principal
            || Casillero::withoutGlobalScope(Casillero::FILTRO_SUCURSAL)->where('sucursal_id', $destino)->exists()) {
            return 0;
        }

        $copiados = 0;

        DB::transaction(function () use ($principal, $destino, &$copiados): void {
            // Los casilleros y los otros lugares, como están: sin las marcas de «Está lleno», que son de aquel mueble
            $modelo = Casillero::withoutGlobalScope(Casillero::FILTRO_SUCURSAL)->where('sucursal_id', $principal)->get();

            foreach ($modelo as $casillero) {
                $copia = $casillero->replicate(['llena_con', 'llena_at', 'llena_por', 'sucursal_id']);
                $copia->sucursal_id = $destino;
                $copia->save();
                $copiados++;
            }

            // Sus ajustes (lugares, orden de las filas, tarifas y el automático), como una copia propia
            $ajustes = \App\Models\Ajuste::obtener(\App\Services\Casilleros::AJUSTE);

            if (is_array($ajustes)) {
                \App\Models\Ajuste::guardar(\App\Services\Casilleros::AJUSTE . '.' . $destino, $ajustes);
            }
        });

        return $copiados;
    }

    /** Las sucursales para elegir en una lista (Usuarios), la principal primero. */
    public static function opciones(): array
    {
        return Sucursal::query()->orderByDesc('principal')->orderBy('id')->pluck('nombre', 'id')->all();
    }

    /** «Todas» o el nombre de la sucursal de una cuenta. */
    public static function nombreDe(?int $sucursalId): string
    {
        return $sucursalId === null ? 'Todas' : (string) (self::activas()[$sucursalId] ?? Sucursal::query()->whereKey($sucursalId)->value('nombre') ?? 'Sucursal borrada');
    }

    /** Después de guardar una sucursal: se vuelve a leer y, si es la principal, se aplica al momento. */
    public static function olvidar(): void
    {
        self::$principal = null;
        self::$leida = false;
        self::aplicarAConfig();
    }

    /**
     * Pone los datos de la principal donde el sistema los busca (config). Lo llama AppServiceProvider al arrancar.
     * Un dato vacío en la sucursal deja el de config.
     */
    public static function aplicarAConfig(): void
    {
        $sucursal = self::principal();

        if ($sucursal === null) {
            return;
        }

        $valores = array_filter(self::paraConfig($sucursal), fn ($valor): bool => $valor !== null && $valor !== '' && $valor !== []);

        config($valores);
    }

    /**
     * Hace $hacer con la dirección, el horario y los celulares de la sucursal $sucursalId puestos donde el sistema los
     * busca (config), y después deja los de antes. Para lo que se le dice a un cliente de un paquete (5a, 21 de
     * diciembre): el aviso de un paquete de Quillacollo dice la dirección de Quillacollo. Sin sucursal, de la principal
     * o una que no existe, deja los de siempre. Un dato vacío en la sucursal deja el de config, como aplicarAConfig.
     */
    public static function conDatosDe(?int $sucursalId, callable $hacer): mixed
    {
        $sucursal = $sucursalId !== null && $sucursalId !== self::idPrincipal() ? Sucursal::query()->find($sucursalId) : null;

        if ($sucursal === null) {
            return $hacer();
        }

        $valores = array_filter(self::paraConfig($sucursal), fn ($valor): bool => $valor !== null && $valor !== '' && $valor !== []);
        $antes = collect(array_keys($valores))->mapWithKeys(fn (string $clave): array => [$clave => config($clave)])->all();

        config($valores);

        try {
            return $hacer();
        } finally {
            config($antes);
        }
    }

    /**
     * El celular de consultas que se le da al cliente, como se escribe aquí: «62208746». El WhatsApp de atención de la
     * oficina (sitio.whatsapp, con el 591 adelante) o, si no hay, el primer celular. Dentro de conDatosDe, el de esa
     * sucursal.
     */
    public static function celularConsultas(): string
    {
        $whatsapp = preg_replace('/\D/', '', (string) config('encarbox.sitio.whatsapp'));

        if ($whatsapp !== '') {
            return str_starts_with($whatsapp, '591') && strlen($whatsapp) === 11 ? substr($whatsapp, 3) : $whatsapp;
        }

        return (string) (((array) config('encarbox.sitio.telefonos', []))[0] ?? '');
    }

    /**
     * Lo que la sucursal pone en config, con las mismas formas de antes.
     *
     * @return array<string, mixed>
     */
    public static function paraConfig(Sucursal $sucursal): array
    {
        $telefonos = array_values(array_filter((array) $sucursal->telefonos, fn ($t): bool => filled($t)));
        $horarios = (array) $sucursal->horarios;
        $ubicada = $sucursal->lat !== null && $sucursal->lng !== null;

        return [
            'encarbox.sitio.direccion' => $sucursal->direccion,
            'encarbox.sitio.horario' => $horarios !== [] ? self::frase($horarios) : null,
            'encarbox.sitio.horarios' => $horarios !== [] ? self::paraElSitio($horarios) : null,
            'encarbox.sitio.whatsapp' => filled($sucursal->whatsapp) ? Telefono::paraWhatsapp($sucursal->whatsapp) : null,
            'encarbox.sitio.telefonos' => $telefonos,
            'encarbox.sitio.mapa_url' => $ubicada ? self::mapaUrl($sucursal->lat, $sucursal->lng) : null,
            'encarbox.negocio.direccion' => $sucursal->direccion_ticket,
            'encarbox.negocio.direccion_corta' => $sucursal->direccion_corta,
            'encarbox.negocio.horario' => $horarios !== [] ? self::corto($horarios) : null,
            'encarbox.negocio.celular' => $telefonos[0] ?? null,
            'encarbox.oficina.lat' => $ubicada ? $sucursal->lat : null,
            'encarbox.oficina.lng' => $ubicada ? $sucursal->lng : null,
        ];
    }

    /** La dirección de Google Maps que abre el pin de la oficina (la misma forma que tenía config). */
    public static function mapaUrl(float $lat, float $lng): string
    {
        return 'https://www.google.com/maps/search/?api=1&query=' . self::numero($lat) . ',' . self::numero($lng);
    }

    /**
     * El horario en una frase, sin punto final (va dentro de oraciones): «Lunes a viernes de 9:00 a 19:00, sábados de
     * 9:00 a 17:00 y domingos de 9:00 a 14:00».
     */
    public static function frase(array $horarios): string
    {
        $partes = [];

        foreach (self::ordenados($horarios) as $i => $tramo) {
            $dias = self::dias($tramo['semana']);
            $partes[] = ($i === 0 ? mb_strtoupper(mb_substr($dias, 0, 1)) . mb_substr($dias, 1) : $dias) . ' ' . self::horas($tramo);
        }

        return self::unir($partes);
    }

    /** El horario corto del ticket y los PDF, en una línea: «Lun-Vie 9-19 · Sab 9-17 · Dom 9-14». */
    public static function corto(array $horarios): string
    {
        return collect(self::ordenados($horarios))
            ->map(fn (array $tramo): string => self::diasCortos($tramo['semana']) . ' ' . self::horaCorta($tramo['abre']) . '-' . self::horaCorta($tramo['cierra']))
            ->implode(' · ');
    }

    /**
     * Los tramos como los usa el sitio y App\Support\Horario (config('encarbox.sitio.horarios')): con «dias» y «horas»
     * escritos para mostrarlos en líneas.
     *
     * @return list<array{dias: string, horas: string, semana: list<string>, abre: string, cierra: string}>
     */
    public static function paraElSitio(array $horarios): array
    {
        return array_map(function (array $tramo): array {
            $dias = self::dias($tramo['semana']);

            return [
                'dias' => mb_strtoupper(mb_substr($dias, 0, 1)) . mb_substr($dias, 1),
                'horas' => self::horas($tramo),
                'semana' => array_values($tramo['semana']),
                'abre' => $tramo['abre'],
                'cierra' => $tramo['cierra'],
            ];
        }, self::ordenados($horarios));
    }

    /**
     * Lo que está mal en unos tramos, en palabras para el personal; vacío si están bien. Cada tramo con al menos un día y
     * que cierre después de abrir; un mismo día no puede tener dos tramos que se pisen; el texto del ticket tiene que
     * entrar en una línea.
     *
     * @return list<string>
     */
    public static function problemas(array $horarios): array
    {
        $problemas = [];
        $porDia = [];

        foreach (array_values($horarios) as $i => $tramo) {
            $numero = 'El tramo ' . ($i + 1);
            $semana = array_values(array_intersect(array_keys(self::DIAS), (array) ($tramo['semana'] ?? [])));
            $abre = (string) ($tramo['abre'] ?? '');
            $cierra = (string) ($tramo['cierra'] ?? '');

            if ($semana === []) {
                $problemas[] = $numero . ' no tiene días.';

                continue;
            }

            if (! preg_match('/^\d{2}:\d{2}$/', $abre) || ! preg_match('/^\d{2}:\d{2}$/', $cierra) || $cierra <= $abre) {
                $problemas[] = $numero . ' tiene que cerrar después de abrir.';

                continue;
            }

            foreach ($semana as $dia) {
                foreach ($porDia[$dia] ?? [] as [$otroAbre, $otroCierra]) {
                    if ($abre < $otroCierra && $otroAbre < $cierra) {
                        $problemas[] = 'Los ' . self::DIAS[$dia][0] . ' tienen dos tramos que se pisan.';

                        break 2;
                    }
                }

                $porDia[$dia][] = [$abre, $cierra];
            }
        }

        if ($problemas === [] && $horarios !== [] && mb_strlen(self::corto($horarios)) > self::LARGO_TICKET) {
            $problemas[] = 'El horario no entra en una línea del ticket (' . self::LARGO_TICKET . ' letras): junta días en un mismo tramo.';
        }

        return array_values(array_unique($problemas));
    }

    /** Los tramos de más temprano en la semana a más tarde, con sus días en orden y solo los que existen. */
    private static function ordenados(array $horarios): array
    {
        $orden = array_flip(array_keys(self::DIAS));

        $tramos = array_values(array_filter(array_map(function ($tramo) use ($orden): ?array {
            $semana = array_values(array_filter((array) ($tramo['semana'] ?? []), fn ($dia): bool => isset($orden[$dia])));
            usort($semana, fn (string $a, string $b): int => $orden[$a] <=> $orden[$b]);

            return $semana === [] ? null : ['semana' => $semana, 'abre' => (string) $tramo['abre'], 'cierra' => (string) $tramo['cierra']];
        }, $horarios)));

        usort($tramos, fn (array $a, array $b): int => [$orden[$a['semana'][0]], $a['abre']] <=> [$orden[$b['semana'][0]], $b['abre']]);

        return $tramos;
    }

    /** «lunes a viernes», «sábados», «lunes, miércoles y viernes». */
    private static function dias(array $semana): string
    {
        $grupos = self::seguidos($semana);

        // Días salteados: uno por uno, sin rangos («lunes, miércoles, viernes y sábados»), que se lee sin dudas
        if (count($grupos) > 1) {
            return self::unir(array_map(fn (string $dia): string => self::DIAS[$dia][0], $semana));
        }

        return self::unir(array_map(function (array $grupo): string {
            $primero = $grupo[0];
            $ultimo = end($grupo);

            if (count($grupo) === 1) {
                return self::DIAS[$primero][0];
            }

            // En un rango, el día va en singular: «lunes a sábado»
            return self::singular($primero) . ' a ' . self::singular($ultimo);
        }, $grupos));
    }

    /** «Lun-Vie», «Sab», «Lun,Mie». */
    private static function diasCortos(array $semana): string
    {
        return implode(',', array_map(
            fn (array $grupo): string => count($grupo) === 1 ? self::DIAS[$grupo[0]][1] : self::DIAS[$grupo[0]][1] . '-' . self::DIAS[end($grupo)][1],
            self::seguidos($semana),
        ));
    }

    /** Los días en grupos de días seguidos: [lunes, martes, miércoles], [viernes]. */
    private static function seguidos(array $semana): array
    {
        $orden = array_keys(self::DIAS);
        $grupos = [];

        foreach ($semana as $dia) {
            $i = array_search($dia, $orden, true);
            $ultimoGrupo = array_key_last($grupos);

            if ($ultimoGrupo !== null && array_search(end($grupos[$ultimoGrupo]), $orden, true) === $i - 1) {
                $grupos[$ultimoGrupo][] = $dia;
            } else {
                $grupos[] = [$dia];
            }
        }

        return $grupos;
    }

    /** El día en singular, para los rangos: «sábado», «domingo» (lunes a viernes no cambian). */
    private static function singular(string $dia): string
    {
        return match ($dia) {
            'Saturday' => 'sábado',
            'Sunday' => 'domingo',
            default => self::DIAS[$dia][0],
        };
    }

    /** «de 9:00 a 19:00». */
    private static function horas(array $tramo): string
    {
        return 'de ' . self::hora($tramo['abre']) . ' a ' . self::hora($tramo['cierra']);
    }

    /** «09:00» → «9:00». */
    private static function hora(string $hora): string
    {
        return ltrim(substr($hora, 0, 2), '0') === '' ? '0' . substr($hora, 2) : ltrim(substr($hora, 0, 2), '0') . substr($hora, 2);
    }

    /** «09:00» → «9»; «09:30» → «9:30». */
    private static function horaCorta(string $hora): string
    {
        $hora = self::hora($hora);

        return str_ends_with($hora, ':00') ? substr($hora, 0, -3) : $hora;
    }

    /** «a», «a y b», «a, b y c». */
    private static function unir(array $partes): string
    {
        if (count($partes) <= 1) {
            return (string) ($partes[0] ?? '');
        }

        $ultima = array_pop($partes);

        return implode(', ', $partes) . ' y ' . $ultima;
    }

    /** -17.391183 como «-17.391183», sin ceros de más. */
    private static function numero(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 7, '.', ''), '0'), '.');
    }
}
