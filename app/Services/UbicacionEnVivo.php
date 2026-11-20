<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PosicionRepartidor;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * La ubicación en vivo de quien sale a entregar.
 *
 * Mientras una persona tiene paquetes "En ruta" a su nombre, su celular manda dónde está desde
 * cualquier pantalla de la app (public/js/ubicacion-en-vivo.js, a UbicacionController) y el
 * administrador la ve en el Mapa de domicilios (public/js/mapa-domicilios.js). Se guarda solo la
 * última ubicación de cada persona y se borra cuando ya no le queda nada en ruta: no queda
 * registro de por dónde anduvo.
 *
 * El navegador da la ubicación solo con la app abierta en la pantalla y con el permiso concedido.
 * Si la persona apaga la pantalla o se pasa a otra app, en el mapa queda su último punto con la hora.
 */
class UbicacionEnVivo
{
    /** Cada cuántos segundos manda el celular su ubicación, aunque no se haya movido. */
    public const CADA_SEGUNDOS = 20;

    /** Si se movió esta distancia, la manda antes (pero no más de una vez cada 10 segundos). */
    public const METROS_PARA_AVISAR = 50;

    /** Sin noticias por estos minutos, en el mapa se ve en gris: puede que ya no esté ahí. */
    public const MINUTOS_SIN_SENAL = 5;

    /** Como mucho se guarda una ubicación cada tantos segundos por persona, aunque lleguen más. */
    private const SEGUNDOS_ENTRE_GUARDADOS = 5;

    /** Una ubicación más vieja que esto ya no se muestra, aunque la persona siga en ruta. */
    private const HORAS_VIGENTE = 12;

    /** Lo que necesitan las páginas con mapa para mandar y para mostrar la ubicación. */
    public static function config(): array
    {
        return [
            'cada' => self::CADA_SEGUNDOS,
            'metros' => self::METROS_PARA_AVISAR,
            'sin_senal' => self::MINUTOS_SIN_SENAL * 60,
        ];
    }

    /** Los paquetes que van en ruta: pagados, ya salieron de la oficina y todavía no se entregaron. */
    private static function enRuta(): Builder
    {
        return Package::query()
            ->where('domicilio', true)
            ->where('estado', 'pendiente')
            ->where('domicilio_estado', 'en_ruta')
            ->whereNotNull('domicilio_repartidor_id');
    }

    public static function estaEnRuta(int $usuario): bool
    {
        return self::enRuta()->where('domicilio_repartidor_id', $usuario)->exists();
    }

    /**
     * Guarda dónde está ahora una persona. Devuelve false si ya no le queda nada en ruta:
     * entonces su celular deja de mandarla y la última que había se borra.
     */
    public static function guardar(int $usuario, float $lat, float $lng, ?float $exactitud = null): bool
    {
        if (! self::estaEnRuta($usuario)) {
            self::olvidar($usuario);

            return false;
        }

        // Fuera de Bolivia es un error del celular: no se guarda, pero se sigue intentando
        if (! self::enBolivia($lat, $lng)) {
            return true;
        }

        $ultima = PosicionRepartidor::query()->whereKey($usuario)->value('updated_at');

        // Si llegan más seguido de lo previsto, no se escribe en la base cada vez
        if ($ultima !== null && Carbon::parse($ultima)->gt(now()->subSeconds(self::SEGUNDOS_ENTRE_GUARDADOS))) {
            return true;
        }

        // Una sola fila por persona: la crea la primera vez y después la reemplaza. La hora (updated_at)
        // cambia aunque no se haya movido, y es lo que dice en el mapa que sigue ahí
        PosicionRepartidor::query()->upsert([[
            'user_id' => $usuario,
            'lat' => round($lat, 7),
            'lng' => round($lng, 7),
            'exactitud' => $exactitud !== null && is_finite($exactitud) ? (int) min(max(round($exactitud), 0), 100000) : null,
        ]], ['user_id'], ['lat', 'lng', 'exactitud']);

        return true;
    }

    /** ¿Ese punto está en Bolivia? Lo que cae afuera es un error del celular (o una ubicación de prueba). */
    public static function enBolivia(float $lat, float $lng): bool
    {
        return $lat >= -23.0 && $lat <= -9.5 && $lng >= -69.7 && $lng <= -57.4;
    }

    public static function olvidar(int $usuario): void
    {
        PosicionRepartidor::query()->whereKey($usuario)->delete();
    }

    /**
     * Para el Mapa de domicilios: cada persona que tiene paquetes en ruta, con su última ubicación
     * o sin ella (si no la está compartiendo). $filtro es el del mapa: "" (todos), "sin"
     * (paquetes sin repartidor: nadie) o el id de una persona.
     *
     * @return array<int, array{id: int, nombre: string, corto: string, iniciales: string, paquetes: int, lat: ?float, lng: ?float, exactitud: ?int, hace: ?int, hora: ?string}>
     */
    public static function repartidores(?string $filtro = null): array
    {
        $paquetes = self::enRuta()
            ->selectRaw('domicilio_repartidor_id as usuario, count(*) as total')
            ->groupBy('domicilio_repartidor_id')
            ->pluck('total', 'usuario');

        // Quien ya no tiene nada en ruta no queda guardado, aunque no haya vuelto a abrir Mi ruta
        PosicionRepartidor::query()->whereNotIn('user_id', $paquetes->keys()->all())->delete();

        if ($filtro === 'sin') {
            return [];
        }

        if (ctype_digit((string) $filtro)) {
            $paquetes = $paquetes->only([(int) $filtro]);
        }

        if ($paquetes->isEmpty()) {
            return [];
        }

        $posiciones = PosicionRepartidor::query()
            ->whereIn('user_id', $paquetes->keys()->all())
            ->where('updated_at', '>=', now()->subHours(self::HORAS_VIGENTE))
            ->get()
            ->keyBy('user_id');

        return User::query()
            ->whereKey($paquetes->keys()->all())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function (User $u) use ($paquetes, $posiciones): array {
                $p = $posiciones->get($u->id);
                $partes = array_values(array_filter(preg_split('/\s+/u', trim((string) $u->name)) ?: []));

                return [
                    'id' => (int) $u->id,
                    'nombre' => (string) $u->name,
                    // En la etiqueta del mapa va solo el primer nombre, para que no tape las calles
                    'corto' => $partes[0] ?? (string) $u->name,
                    'iniciales' => collect($partes)->take(2)->map(fn (string $s) => mb_strtoupper(mb_substr($s, 0, 1)))->implode(''),
                    'paquetes' => (int) $paquetes->get($u->id),
                    'lat' => $p?->lat,
                    'lng' => $p?->lng,
                    'exactitud' => $p?->exactitud,
                    // Segundos desde la última que llegó; la hora, para cuando ya pasó mucho
                    'hace' => $p ? max(0, (int) $p->updated_at->diffInSeconds(now())) : null,
                    'hora' => $p?->updated_at->copy()->setTimezone('America/La_Paz')->format('H:i'),
                ];
            })
            ->values()
            ->all();
    }
}
