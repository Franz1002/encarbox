<?php

namespace App\Services\WhatsApp;

use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\AvisoDestinatario;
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
 * Meta cobra cada plantilla entregada. Hay dos cuentas:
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
        $antes = self::tipoDeCambio();
        $nuevo = round($cambio, 2);
        Ajuste::guardar(self::CLAVE_CAMBIO, $nuevo);

        if (abs($antes - $nuevo) >= 0.005) {
            Bitacora::anotar('ajustes', 'Cambió el tipo de cambio del dólar', null, [
                Bitacora::cambio('Bs por dólar', number_format($antes, 2, ',', ''), number_format($nuevo, 2, ',', '')),
            ]);
        }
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
     * El detalle de un día (28 de noviembre, a pedido de Franz: «registré 45, ¿cuánto me costó?»): el total, qué se
     * pagó por tipo de plantilla, por recibo, lo gratis y por qué, lo que no llegó y lo que dice Meta de ese día.
     *
     * Se cobra cada plantilla entregada (lo que Meta avisó de cada una, whatsapp_mensajes.cobrado; sin aviso todavía,
     * se cuenta como pagada, como en el mes). Lo que todavía no se entregó («sent») se cobra recién al entregarse: va
     * aparte, «en camino». Lo que falló no se cobra. Las respuestas dentro de las 24 horas y lo que llega, gratis.
     *
     * @return array{dia: Carbon, hoy: bool, usd: float, bs: float, pagadas: int, gratis: int, en_camino: int, fallidas: int, por_tipo: array<int, array>, por_recibo: array<int, array>, gratis_detalle: array<int, array>, fallidos: array<int, array>, meta: ?array}
     */
    public static function delDia(Carbon $dia): array
    {
        $desde = $dia->copy()->startOfDay();
        $hasta = $dia->copy()->endOfDay();
        $tarifas = (array) config('encarbox.whatsapp_tarifas');
        $cambio = self::tipoDeCambio();
        $avisos = AvisoDestinatario::plantillas();
        $comprobante = (string) config('encarbox.whatsapp_plantillas.comprobante_remitente');

        $salientes = WhatsappMensaje::query()
            ->with('package:id,codigo,lote,remitente_nombre')
            ->where('direccion', 'saliente')
            ->whereBetween('created_at', [$desde, $hasta])
            ->orderBy('id')
            ->get();

        $porTipo = [];
        $porRecibo = [];
        $fallidos = [];
        $pagadas = 0;
        $gratisPlantillas = 0;
        $enCamino = 0;
        $usd = 0.0;

        foreach ($salientes->where('tipo', 'template') as $m) {
            [$clave, $nombre, $detalle] = match (true) {
                // También las de antes, con otro nombre («aviso_paquete», con el número de prueba de Meta)
                in_array($m->plantilla, $avisos, true) || str_starts_with((string) $m->plantilla, 'aviso_paquete') => ['aviso', 'Avisos de paquete', 'Uno por paquete, al destinatario'],
                $m->plantilla === $comprobante => ['comprobante', 'Comprobantes al remitente', 'Uno por recibo, si se marcó «WhatsApp»'],
                default => ['otra:' . $m->plantilla, 'Plantilla ' . $m->plantilla, 'Otra plantilla'],
            };

            $lote = $m->package?->lote;
            $recibo = &$porRecibo[$lote ?? ''];
            $recibo ??= [
                'lote' => $lote,
                'remitente' => $m->package?->remitente_nombre,
                'avisos_pagados' => 0, 'avisos_gratis' => 0, 'fallidos' => 0, 'en_camino' => 0,
                'comprobante' => null, 'usd' => 0.0,
            ];

            if ($m->estado === 'failed') {
                $recibo['fallidos']++;
                $fallidos[] = [
                    'que' => $clave === 'comprobante' ? 'Comprobante' : ($clave === 'aviso' ? 'Aviso' : $nombre),
                    'lote' => $lote,
                    'codigo' => $m->package?->codigo,
                    'motivo' => MotivoWhatsapp::deNoLlegar(null, $m, $clave === 'comprobante' ? 'El remitente' : 'El destinatario'),
                ];
                unset($recibo);

                continue;
            }

            if ($m->estado === 'sent') {
                $enCamino++;
                $recibo['en_camino']++;
                unset($recibo);

                continue;
            }

            $paga = self::sePaga($m);
            $precio = $paga ? (float) ($tarifas[$m->categoria ?: 'utility'] ?? $tarifas['utility'] ?? 0) : 0.0;

            if ($clave === 'comprobante') {
                $recibo['comprobante'] = $paga ? 'pagado' : 'gratis';
            } elseif ($clave === 'aviso') {
                $recibo[$paga ? 'avisos_pagados' : 'avisos_gratis']++;
            }

            if (! $paga) {
                $gratisPlantillas++;
                unset($recibo);

                continue;
            }

            $recibo['usd'] += $precio;
            unset($recibo);

            $pagadas++;
            $usd += $precio;
            $tipo = &$porTipo[$clave];
            $tipo ??= ['nombre' => $nombre, 'detalle' => $detalle, 'cantidad' => 0, 'usd' => 0.0];
            $tipo['cantidad']++;
            $tipo['usd'] += $precio;
            unset($tipo);
        }

        // Cuántos paquetes tiene cada recibo, para decirlo junto al recibo
        $lotes = array_values(array_filter(array_keys($porRecibo)));
        $paquetes = $lotes === [] ? [] : Package::query()
            ->whereIn('lote', $lotes)
            ->selectRaw('lote, COUNT(*) as n')
            ->groupBy('lote')
            ->pluck('n', 'lote')
            ->all();

        $conBs = fn (float $monto): array => ['usd' => round($monto, 4), 'bs' => round($monto * $cambio, 2)];

        $respuestas = $salientes->where('tipo', '!=', 'template')->where('estado', '!=', 'failed')->count();
        $llegaron = WhatsappMensaje::query()
            ->where('direccion', 'entrante')
            ->whereBetween('created_at', [$desde, $hasta])
            ->count();
        $fallidas = count($fallidos) + $salientes->where('tipo', '!=', 'template')->where('estado', 'failed')->count();

        return [
            'dia' => $desde,
            'hoy' => $desde->isToday(),
            'pagadas' => $pagadas,
            'gratis' => $gratisPlantillas + $respuestas + $llegaron,
            'en_camino' => $enCamino,
            'fallidas' => $fallidas,
            ...$conBs($usd),
            'por_tipo' => collect($porTipo)
                ->sortBy(fn (array $t, string $clave): int => ['aviso' => 0, 'comprobante' => 1][$clave] ?? 2)
                ->map(fn (array $t): array => [...$t, ...$conBs($t['usd'])])
                ->values()
                ->all(),
            'por_recibo' => collect($porRecibo)
                ->sortBy(fn (array $r): string => $r['lote'] ?? 'zzz')
                ->map(fn (array $r): array => [...$r, 'paquetes' => (int) ($paquetes[$r['lote']] ?? 0), ...$conBs($r['usd'])])
                ->values()
                ->all(),
            'gratis_detalle' => array_values(array_filter([
                $gratisPlantillas > 0 ? ['cantidad' => $gratisPlantillas, 'que' => $gratisPlantillas === 1 ? 'Plantilla que Meta no cobró' : 'Plantillas que Meta no cobró', 'porque' => 'El cliente había escrito en las 24 horas anteriores.'] : null,
                $respuestas > 0 ? ['cantidad' => $respuestas, 'que' => 'Respuestas dentro de las 24 horas', 'porque' => 'Cobros con el QR, botones, pedidos de ubicación y lo que escribió el personal.'] : null,
                $llegaron > 0 ? ['cantidad' => $llegaron, 'que' => $llegaron === 1 ? 'Mensaje que llegó de un cliente' : 'Mensajes que llegaron de clientes', 'porque' => 'Todo lo que llega es gratis.'] : null,
            ])),
            'fallidos' => $fallidos,
            'meta' => self::segunMetaDelDia($desde),
        ];
    }

    /**
     * Lo que dice Meta de un día. Meta cuenta los días por la hora universal: el suyo va de las 20:00 del día anterior
     * a las 20:00 de este, en Bolivia. Para comparar, el sistema cuenta lo suyo en ese mismo lapso. Null si Meta no
     * responde (o el envío por WhatsApp está apagado).
     *
     * @return array{pagadas: int, usd: float, sistema: int, desde: Carbon, hasta: Carbon}|null
     */
    private static function segunMetaDelDia(Carbon $dia): ?array
    {
        $inicio = Carbon::parse($dia->toDateString(), 'UTC')->startOfDay();
        $fin = $inicio->copy()->addDay();
        $finConsulta = $fin->isFuture() ? now() : $fin;

        if ($inicio->isFuture()) {
            return null;
        }

        $meta = self::deMeta('dia.v1.' . $dia->toDateString(), function () use ($inicio, $finConsulta): array {
            $pagadas = 0;
            $usd = 0.0;

            foreach (app(CloudApi::class)->costosDeMeta($inicio->getTimestamp(), $finConsulta->getTimestamp()) as $punto) {
                if (($punto['pricing_type'] ?? 'REGULAR') === 'REGULAR') {
                    $pagadas += (int) ($punto['volume'] ?? 0);
                    $usd += (float) ($punto['cost'] ?? 0);
                }
            }

            return ['pagadas' => $pagadas, 'usd' => round($usd, 4)];
        });

        if ($meta === null) {
            return null;
        }

        $zona = config('app.timezone');
        $sistema = self::plantillas($inicio->copy()->setTimezone($zona), $fin->copy()->setTimezone($zona)->subSecond())
            ->filter(fn (WhatsappMensaje $m): bool => ! in_array($m->estado, ['failed', 'sent'], true) && self::sePaga($m))
            ->count();

        return [
            'pagadas' => $meta['pagadas'],
            'usd' => $meta['usd'],
            'sistema' => $sistema,
            'desde' => $inicio->copy()->setTimezone($zona),
            'hasta' => $fin->copy()->setTimezone($zona),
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

        // Cuentan las plantillas que Meta no dio por gratis
        $usadas = self::plantillas($desde, now())
            ->filter(fn (WhatsappMensaje $m): bool => $m->estado !== 'failed' && self::sePaga($m))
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
     * Todas desde el 23 de diciembre (a pedido de Franz: solo se veían tres, y ninguna de las nuevas). «primera»: la que
     * sale para ese mensaje, o sea la primera aprobada, en el mismo orden que AvisosWhatsapp; las demás son de respaldo.
     *
     * @return array<int, array{nombre: string, para: string, estado: ?string, categoria: ?string, bien: bool, primera: bool}>|null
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

        $deMeta = collect($deMeta)->keyBy('nombre');
        $config = config('encarbox.whatsapp_plantillas');

        // Por mensaje, la que se prueba primero arriba. Una vacía en la configuración no se usa nunca: no se muestra
        $grupos = [
            [
                'aviso_imagen_sucursal' => 'Aviso al destinatario, con la imagen y los datos de su sucursal',
                'aviso_con_imagen' => 'Aviso con la imagen, la de antes',
                'aviso_texto_sucursal' => 'Aviso solo con texto y los datos de su sucursal',
                'aviso_con_pdf' => 'Aviso con el ticket en PDF',
                'aviso_solo_texto' => 'Aviso solo con texto, el de antes',
            ],
            [
                'aviso_domicilio_sucursal' => 'Pedido de una tienda a domicilio, con los datos de su sucursal',
                'aviso_domicilio' => 'Pedido de una tienda a domicilio, el de antes',
            ],
            ['comprobante_remitente' => 'Comprobante del remitente'],
        ];

        return collect($grupos)->flatMap(function (array $grupo) use ($deMeta, $config): array {
            $filas = collect($grupo)
                ->filter(fn (string $para, string $clave): bool => filled($config[$clave] ?? null))
                ->map(fn (string $para, string $clave): array => [
                    'nombre' => $config[$clave],
                    'para' => $para,
                    'estado' => $deMeta->get($config[$clave])['estado'] ?? null,
                    'categoria' => $deMeta->get($config[$clave])['categoria'] ?? null,
                ])
                ->values();
            $primera = $filas->search(fn (array $f): bool => $f['estado'] === 'APPROVED');

            return $filas->map(fn (array $f, int $i): array => $f + [
                'bien' => $f['estado'] === 'APPROVED' && $f['categoria'] === 'UTILITY',
                // Sin ninguna aprobada, la que tendría que salir: así se ve arriba qué le falta
                'primera' => $i === ($primera === false ? 0 : $primera),
            ])->all();
        })->values()->all();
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

            if (! self::sePaga($m)) {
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

        // La clave lleva la versión del formato: si cambia lo que se guarda, lo guardado con el formato viejo no se usa
        return self::deMeta('costos.v2.' . $desde->format('Y-m'), function () use ($desde, $fin): array {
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
     * ¿Meta cobra esta plantilla? Vale lo que Meta avisó con el estado del mensaje. Si todavía no avisó
     * (o es un mensaje anterior a este módulo), se da por pagada: el 16 de noviembre de 2026 se comprobó
     * en esta cuenta que Meta cobra la plantilla aunque el cliente haya escrito en las 24 horas anteriores,
     * al revés de lo que dice su documentación. Mejor contar de más que de menos.
     */
    private static function sePaga(WhatsappMensaje $m): bool
    {
        return $m->cobrado ?? true;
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
