<?php

namespace App\Services\WhatsApp;

use App\Models\Ajuste;
use App\Models\WhatsappMensaje;
use App\Support\MotivoWhatsapp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cuánto se le debe a Meta por WhatsApp y cuánto queda del límite diario, para la pantalla
 * "Costos y límite". Así los socios no tienen que entrar al Administrador de WhatsApp ni correr
 * comandos en el servidor.
 *
 * Meta cobra cada plantilla entregada fuera de la conversación que abrió el cliente. Hay dos cuentas:
 * - la de Meta (CloudApi::costosDeMeta), que es la que vale, aunque Meta avisa que es aproximada
 *   y llega con unas horas de atraso;
 * - la del sistema, con lo que Meta avisa de cada mensaje (whatsapp_mensajes.cobrado) y la tarifa
 *   de config/encarbox.php. Es al instante y sirve cuando Meta no responde.
 *
 * Lo que se le pide a Meta queda guardado unos minutos: estas pantallas se abren seguido.
 */
class CostosWhatsapp
{
    /** El cambio oficial. Los socios ponen en la pantalla el que les cobra el banco. */
    public const CAMBIO_INICIAL = 6.96;

    private const CLAVE_CAMBIO = 'whatsapp.tipo_cambio';

    private const MINUTOS_EN_CACHE = 10;

    /** Con qué límite se cuenta si Meta no responde: el de una cuenta sin verificar. */
    public const LIMITE_SIN_VERIFICAR = 250;

    /** Bolivianos por dólar, para mostrar el gasto en Bs. */
    public static function tipoDeCambio(): float
    {
        $cambio = (float) Ajuste::obtener(self::CLAVE_CAMBIO, self::CAMBIO_INICIAL);

        return $cambio > 0 ? $cambio : self::CAMBIO_INICIAL;
    }

    public static function guardarTipoDeCambio(float $cambio): void
    {
        Ajuste::guardar(self::CLAVE_CAMBIO, round($cambio, 2));
    }

    /**
     * El gasto de un mes. "usd" es lo que Meta va a cobrar a la tarjeta por ese mes.
     *
     * @return array{mes: Carbon, usd: float, bs: float, pagadas: int, gratis: int, en_camino: int, fallidas: int, de_meta: bool, por_dia: array<int, array{dia: int, pagadas: int, gratis: int, usd: float}>, por_categoria: array<string, array{cantidad: int, usd: float}>}
     */
    public static function delMes(Carbon $mes): array
    {
        $desde = $mes->copy()->startOfMonth();
        $hasta = $mes->copy()->endOfMonth();

        $propio = self::segunElSistema($desde, $hasta);
        $meta = self::segunMeta($desde, $hasta);

        // La cifra de Meta manda cuando ya tiene registrado al menos lo que el sistema vio entregarse.
        // Si va atrasada (tarda unas horas), se muestra la del sistema para no decir menos de lo que es
        $usaMeta = $meta !== null && $meta['pagadas'] >= $propio['pagadas'];
        $usd = $usaMeta ? $meta['usd'] : $propio['usd'];

        return [
            'mes' => $desde,
            'usd' => $usd,
            'bs' => round($usd * self::tipoDeCambio(), 2),
            'pagadas' => $usaMeta ? $meta['pagadas'] : $propio['pagadas'],
            'gratis' => $usaMeta ? $meta['gratis'] : $propio['gratis'],
            'en_camino' => $propio['en_camino'],
            'fallidas' => $propio['fallidas'],
            'de_meta' => $usaMeta,
            // El gráfico sale de la misma cuenta que el total: si no, arriba diría una cosa y abajo otra
            'por_dia' => $usaMeta ? array_replace($propio['por_dia'], $meta['por_dia']) : $propio['por_dia'],
            'por_categoria' => $propio['por_categoria'],
        ];
    }

    /**
     * Uso del límite: a cuántas personas distintas se les escribió primero en las últimas 24 horas,
     * de cuántas permite Meta.
     *
     * @return array{usadas: int, limite: ?int, sin_limite: bool, porcentaje: int, de_meta: bool}
     */
    public static function limite(): array
    {
        $desde = now()->subDay();

        // Cuentan las plantillas que no se dieron por gratis: las gratis fueron a alguien que escribió primero
        $entrantes = self::entrantes($desde, now());

        $usadas = self::plantillas($desde, now())
            ->filter(fn (WhatsappMensaje $m): bool => $m->estado !== 'failed' && self::sePaga($m, $entrantes))
            ->pluck('telefono')
            ->unique()
            ->count();

        $nivel = self::numero()['limite'] ?? null;
        $sinLimite = $nivel === 'TIER_UNLIMITED';
        $limite = $sinLimite ? null : (self::personasDe($nivel) ?? self::LIMITE_SIN_VERIFICAR);

        return [
            'usadas' => $usadas,
            'limite' => $limite,
            'sin_limite' => $sinLimite,
            'porcentaje' => $limite ? (int) min(100, round($usadas * 100 / $limite)) : 0,
            'de_meta' => $nivel !== null,
        ];
    }

    /**
     * Cómo está el número según Meta, o null si Meta no respondió.
     *
     * @return array{numero: ?string, nombre: ?string, calidad: ?string, conectado: bool, limite: ?string}|null
     */
    public static function numero(): ?array
    {
        return self::deMeta('numero', function (): array {
            $d = app(CloudApi::class)->datosDelNumero();

            return [
                'numero' => $d['display_phone_number'] ?? null,
                'nombre' => $d['verified_name'] ?? null,
                'calidad' => $d['quality_rating'] ?? null,
                'conectado' => ($d['status'] ?? null) === 'CONNECTED',
                'limite' => $d['whatsapp_business_manager_messaging_limit'] ?? null,
            ];
        });
    }

    /**
     * Las plantillas que usa el sistema, con su estado y su categoría en Meta. Importa la categoría:
     * si Meta pasa una de "utilidad" a "marketing", cada envío cuesta unas seis veces más.
     *
     * @return array<int, array{nombre: string, para: string, estado: ?string, categoria: ?string, bien: bool}>|null
     */
    public static function plantillasDelSistema(): ?array
    {
        $deMeta = self::deMeta('plantillas', fn (): array => collect(app(CloudApi::class)->plantillasDeMeta())
            ->map(fn (array $p): array => [
                'nombre' => (string) ($p['name'] ?? ''),
                'estado' => $p['status'] ?? null,
                'categoria' => $p['category'] ?? null,
            ])->all());

        if ($deMeta === null) {
            return null;
        }

        $config = config('encarbox.whatsapp_plantillas');

        return collect([
            [$config['aviso_con_pdf'], 'Aviso al destinatario, con el ticket'],
            [$config['aviso_solo_texto'], 'Aviso al destinatario, solo texto (por si falla el PDF)'],
            [$config['comprobante_remitente'], 'Comprobante del remitente'],
        ])->map(function (array $fila) use ($deMeta): array {
            [$nombre, $para] = $fila;
            $p = collect($deMeta)->firstWhere('nombre', $nombre);

            return [
                'nombre' => $nombre,
                'para' => $para,
                'estado' => $p['estado'] ?? null,
                'categoria' => $p['categoria'] ?? null,
                'bien' => ($p['estado'] ?? null) === 'APPROVED' && ($p['categoria'] ?? null) === 'UTILITY',
            ];
        })->all();
    }

    /**
     * Los mensajes que no llegaron en los últimos días, agrupados por motivo.
     *
     * @return Collection<int, array{motivo: string, cantidad: int}>
     */
    public static function fallidos(int $dias = 7): Collection
    {
        return WhatsappMensaje::where('direccion', 'saliente')
            ->where('estado', 'failed')
            ->where('created_at', '>=', now()->subDays($dias))
            ->get()
            ->groupBy(fn (WhatsappMensaje $m): string => MotivoWhatsapp::deNoLlegar(null, $m, 'El cliente'))
            ->map(fn (Collection $grupo, string $motivo): array => ['motivo' => $motivo, 'cantidad' => $grupo->count()])
            ->sortByDesc('cantidad')
            ->values();
    }

    /** Para el botón "Actualizar": la próxima consulta le pregunta de nuevo a Meta. */
    public static function olvidarLoDeMeta(): void
    {
        foreach (Cache::get('whatsapp.meta.claves', []) as $clave) {
            Cache::forget($clave);
        }

        Cache::forget('whatsapp.meta.claves');
        Cache::forget('whatsapp.meta.desde');
    }

    /** La hora de la consulta a Meta más antigua que se está mostrando, o null si no hay ninguna. */
    public static function ultimaConsulta(): ?Carbon
    {
        $momento = Cache::get('whatsapp.meta.desde');

        return $momento ? Carbon::createFromTimestamp((int) $momento, config('app.timezone')) : null;
    }

    /** "TIER_250" → 250, "TIER_2K" → 2000, "TIER_100K" → 100000. */
    public static function personasDe(?string $nivel): ?int
    {
        if (! $nivel || preg_match('/^TIER_(\d+)(K?)$/', $nivel, $partes) !== 1) {
            return null;
        }

        return (int) $partes[1] * ($partes[2] === 'K' ? 1000 : 1);
    }

    /** La cuenta del sistema: con lo que Meta avisó de cada mensaje y la tarifa de la configuración. */
    private static function segunElSistema(Carbon $desde, Carbon $hasta): array
    {
        $tarifas = (array) config('encarbox.whatsapp_tarifas');
        $entrantes = self::entrantes($desde, $hasta);

        $resumen = ['usd' => 0.0, 'pagadas' => 0, 'gratis' => 0, 'en_camino' => 0, 'fallidas' => 0, 'por_dia' => [], 'por_categoria' => []];

        foreach (range(1, $desde->daysInMonth) as $dia) {
            $resumen['por_dia'][$dia] = ['dia' => $dia, 'pagadas' => 0, 'gratis' => 0, 'usd' => 0.0];
        }

        foreach (self::plantillas($desde, $hasta) as $m) {
            if ($m->estado === 'failed') {
                $resumen['fallidas']++;

                continue;
            }

            // "sent": Meta lo aceptó pero todavía no confirmó la entrega. No se cobra hasta que se entrega
            if ($m->estado === 'sent') {
                $resumen['en_camino']++;

                continue;
            }

            $dia = $m->created_at->day;

            if (! self::sePaga($m, $entrantes)) {
                $resumen['gratis']++;
                $resumen['por_dia'][$dia]['gratis']++;

                continue;
            }

            $categoria = $m->categoria ?: 'utility';
            $precio = (float) ($tarifas[$categoria] ?? $tarifas['utility'] ?? 0);

            $resumen['pagadas']++;
            $resumen['usd'] += $precio;
            $resumen['por_dia'][$dia]['pagadas']++;
            $resumen['por_dia'][$dia]['usd'] += $precio;
            $resumen['por_categoria'][$categoria]['cantidad'] = ($resumen['por_categoria'][$categoria]['cantidad'] ?? 0) + 1;
            $resumen['por_categoria'][$categoria]['usd'] = ($resumen['por_categoria'][$categoria]['usd'] ?? 0) + $precio;
        }

        $resumen['usd'] = round($resumen['usd'], 4);

        return $resumen;
    }

    /** La cuenta de Meta para ese rango, o null si Meta no respondió. */
    private static function segunMeta(Carbon $desde, Carbon $hasta): ?array
    {
        // Meta no acepta un final en el futuro
        $fin = $hasta->isFuture() ? now() : $hasta;

        if ($desde->isFuture()) {
            return null;
        }

        return self::deMeta('costos.' . $desde->format('Y-m'), function () use ($desde, $fin): array {
            $usd = 0.0;
            $pagadas = 0;
            $gratis = 0;
            $porDia = [];

            foreach (range(1, $desde->daysInMonth) as $dia) {
                $porDia[$dia] = ['dia' => $dia, 'pagadas' => 0, 'gratis' => 0, 'usd' => 0.0];
            }

            foreach (app(CloudApi::class)->costosDeMeta($desde->getTimestamp(), $fin->getTimestamp()) as $punto) {
                $cantidad = (int) ($punto['volume'] ?? 0);
                $costo = (float) ($punto['cost'] ?? 0);

                // Meta parte los días por la hora universal: un mensaje de la noche (desde las 20:00 de
                // Bolivia) puede figurar en el día siguiente. Para un gráfico por día alcanza
                $momento = isset($punto['start']) ? Carbon::createFromTimestamp((int) $punto['start'], 'UTC') : null;
                $dia = $momento && $momento->format('Y-m') === $desde->format('Y-m') ? $momento->day : null;

                if (($punto['pricing_type'] ?? 'REGULAR') === 'REGULAR') {
                    $usd += $costo;
                    $pagadas += $cantidad;

                    if ($dia) {
                        $porDia[$dia]['pagadas'] += $cantidad;
                        $porDia[$dia]['usd'] += $costo;
                    }

                    continue;
                }

                // Gratis. La categoría "service" son las respuestas a lo que escribe el cliente, no plantillas:
                // esas no entran en la cuenta de plantillas
                if (mb_strtoupper((string) ($punto['pricing_category'] ?? '')) !== 'SERVICE') {
                    $gratis += $cantidad;

                    if ($dia) {
                        $porDia[$dia]['gratis'] += $cantidad;
                    }
                }
            }

            return ['usd' => round($usd, 4), 'pagadas' => $pagadas, 'gratis' => $gratis, 'por_dia' => $porDia];
        });
    }

    /** Las plantillas enviadas en un rango. */
    private static function plantillas(Carbon $desde, Carbon $hasta): Collection
    {
        return WhatsappMensaje::where('direccion', 'saliente')
            ->where('tipo', 'template')
            ->whereBetween('created_at', [$desde, $hasta])
            ->orderBy('id')
            ->get(['id', 'telefono', 'estado', 'cobrado', 'categoria', 'created_at']);
    }

    /**
     * Cuándo escribió cada celular, desde un día antes del rango: sirve para saber si una plantilla
     * salió con la conversación abierta por el cliente (ahí Meta no la cobra).
     *
     * @return array<string, array<int, int>> celular → momentos (timestamp)
     */
    private static function entrantes(Carbon $desde, Carbon $hasta): array
    {
        return WhatsappMensaje::where('direccion', 'entrante')
            ->whereBetween('created_at', [$desde->copy()->subDay(), $hasta])
            ->get(['telefono', 'created_at'])
            ->groupBy('telefono')
            ->map(fn (Collection $grupo): array => $grupo->map(fn (WhatsappMensaje $m): int => $m->created_at->getTimestamp())->all())
            ->all();
    }

    /**
     * ¿Meta cobra esta plantilla? Si ya lo avisó, vale lo que dijo. Si no (mensajes anteriores a este
     * módulo, o el aviso todavía no llegó), se deduce: es gratis si esa persona había escrito en las
     * 24 horas anteriores.
     */
    private static function sePaga(WhatsappMensaje $m, array $entrantes): bool
    {
        if ($m->cobrado !== null) {
            return (bool) $m->cobrado;
        }

        $enviado = $m->created_at->getTimestamp();

        foreach ($entrantes[$m->telefono] ?? [] as $momento) {
            if ($momento <= $enviado && $momento > $enviado - Conversaciones::HORAS_DE_VENTANA * 3600) {
                return false;
            }
        }

        return true;
    }

    /**
     * Una consulta a Meta guardada unos minutos. Si Meta falla devuelve null y la pantalla sigue con
     * lo que sabe el sistema: el motivo queda en el registro con "WhatsApp:".
     */
    private static function deMeta(string $que, callable $consulta): mixed
    {
        if (! config('encarbox.whatsapp_api_enabled')) {
            return null;
        }

        $clave = 'whatsapp.meta.' . $que;

        if (($guardado = Cache::get($clave)) !== null) {
            return $guardado['datos'];
        }

        // Se anota qué se guardó, para poder borrarlo con "Actualizar"
        Cache::put('whatsapp.meta.claves', array_values(array_unique([...Cache::get('whatsapp.meta.claves', []), $clave])), now()->addHour());

        try {
            $datos = $consulta();
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo consultar a Meta (' . $que . '): ' . Str::limit(preg_replace('/\s+/', ' ', $e->getMessage()), 160));

            // El fallo también se recuerda un minuto: si Meta está caído, la pantalla no espera en cada carga
            Cache::put($clave, ['datos' => null], now()->addMinute());

            return null;
        }

        Cache::put($clave, ['datos' => $datos], now()->addMinutes(self::MINUTOS_EN_CACHE));

        if (! Cache::has('whatsapp.meta.desde')) {
            Cache::put('whatsapp.meta.desde', now()->getTimestamp(), now()->addMinutes(self::MINUTOS_EN_CACHE));
        }

        return $datos;
    }
}
