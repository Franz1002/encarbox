<?php

namespace App\Services;

use App\Services\WhatsApp\PlantillasNuevas;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * La pantalla de la tablet del mostrador (1 de diciembre, a pedido de Franz): encarbox.org/mostrador, para los clientes
 * que esperan su paquete. Pasa sola, una pantalla cada 12 a 15 segundos, para que algo cambie y llame la atención:
 * - el domicilio, con los precios de cada tramo; con una promoción encendida (Domicilios → Promociones), los de la
 *   promoción, tachando los de siempre: la tablet nunca promete un precio que «Cobrar» no sugiere;
 * - cómo pedirlo desde el WhatsApp del aviso, con un celular animado (hasta que estén los videos que va a grabar Franz);
 * - síganos (TikTok, o la red que haya), con su QR;
 * - el video de cómo viaja un paquete, de a 15 segundos por vuelta, siguiendo donde quedó;
 * - para vendedores, con el QR a su página del sitio;
 * - la reseña en Google, con su QR.
 *
 * No muestra datos de nadie y no pide sesión: la tablet no tiene que quedar con el panel abierto. No va a los
 * buscadores ni al contador de visitas (es la tablet, no un visitante), pero sus QR al sitio llevan la etiqueta
 * «mostrador»: en «Visitas del sitio» se ve cuántos escanearon desde la tablet. Lo de las redes y la reseña sale de
 * config/encarbox.php: una red sin dirección no tiene pantalla.
 */
final class PantallaMostrador
{
    /** Cuántos segundos está a la vista una pantalla sin QR. */
    public const SEGUNDOS = 12;

    /** Las de un QR (y la de cómo pedirlo), un poco más: hay que sacar el celular y apuntar. */
    public const SEGUNDOS_QR = 15;

    /** Cuánto del video se ve en cada vuelta: sigue donde quedó la vez anterior. */
    public const SEGUNDOS_VIDEO = 15;

    /** La etiqueta de los enlaces al sitio que van en los QR (VisitasSitio la reconoce). */
    public const ETIQUETA = 'mostrador';

    /**
     * Los videos de la tablet, cada uno en su pantalla: el archivo (en public/), su portada y su título. Los que va a
     * grabar Franz (cómo se pide a la oficina y a domicilio) se suman aquí.
     */
    public const VIDEOS = [
        ['archivo' => 'video/operacion.mp4', 'portada' => 'img/sitio/video-operacion.webp', 'titulo' => 'Así viaja', 'resalte' => 'su paquete'],
    ];

    /** Las redes, en el orden en que se prefieren para su QR. */
    private const REDES = ['TikTok', 'Instagram', 'Facebook'];

    /**
     * Las pantallas, en el orden en que pasan. El video va en el medio, para que no haya dos QR seguidos.
     *
     * @return list<array<string, mixed>>
     */
    public static function diapositivas(): array
    {
        return array_values(array_filter([
            self::domicilio(),
            self::comoPedirlo(),
            self::redes(),
            ...self::videos(),
            self::vendedores(),
            self::resena(),
        ]));
    }

    /**
     * Cambia cuando cambia algo de lo que se ve (una promoción, los precios, las redes) o el diseño: la tablet lo
     * pregunta cada tanto y, si cambió, se vuelve a cargar sola.
     */
    public static function version(): string
    {
        $archivos = ['css/mostrador.css', 'js/mostrador.js', ...array_column(self::VIDEOS, 'archivo')];
        $fechas = array_map(fn (string $archivo): int|false => @filemtime(public_path($archivo)), $archivos);
        $fechas[] = @filemtime(resource_path('views/publico/mostrador.blade.php'));

        return substr(md5((string) json_encode([self::diapositivas(), $fechas])), 0, 12);
    }

    /** El QR de un enlace, como SVG para poner en la página (negro sobre blanco, sin margen: lo da la tarjeta). */
    public static function qr(string $enlace): string
    {
        $svg = (new SvgWriter())->write(
            new QrCode(data: $enlace, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: 320, margin: 0),
            options: [
                SvgWriter::WRITER_OPTION_EXCLUDE_XML_DECLARATION => true,
                SvgWriter::WRITER_OPTION_EXCLUDE_SVG_WIDTH_AND_HEIGHT => true,
            ],
        )->getString();

        return trim($svg);
    }

    // ── Cada pantalla ───────────────────────────────────────────────────────────────────────────────────────────────

    /** El domicilio: el precio de cada tramo y, con una promoción encendida, el de la promoción. */
    private static function domicilio(): ?array
    {
        $tramos = TarifaDomicilio::tramos();
        if ($tramos === []) {
            return null;
        }

        $promocion = Promociones::activa();
        $desde = 0.0;
        $filas = [];

        foreach ($tramos as $tramo) {
            $normal = (float) $tramo['precio'];
            $precio = $promocion !== null ? Promociones::precio($promocion, $normal) : $normal;
            $filas[] = [
                'nombre' => ($desde == 0.0 ? 'Hasta ' : 'De ' . TarifaDomicilio::km($desde) . ' a ')
                    . TarifaDomicilio::km((float) $tramo['hasta_km']) . ' km',
                'normal' => $normal,
                'precio' => $precio,
                'rebajado' => $precio < $normal,
            ];
            $desde = (float) $tramo['hasta_km'];
        }

        return [
            'tipo' => 'domicilio',
            'segundos' => self::SEGUNDOS,
            // Solo si de verdad baja algún precio: una promoción encendida que no cambia nada no es una promoción
            'promocion' => collect($filas)->contains('rebajado', true),
            'tramos' => $filas,
            'mas_lejos' => TarifaDomicilio::km($desde),
        ];
    }

    /** Cómo se pide, con los botones de verdad del aviso de WhatsApp. */
    private static function comoPedirlo(): array
    {
        return [
            'tipo' => 'como',
            'segundos' => self::SEGUNDOS_QR,
            'botones' => array_slice(PlantillasNuevas::BOTONES, 0, 2),
        ];
    }

    /** Síganos: la primera red con dirección, con su QR, y las otras nombradas. */
    private static function redes(): ?array
    {
        $redes = collect(self::REDES)
            ->mapWithKeys(fn (string $red): array => [$red => trim((string) (config('encarbox.sitio.redes.' . $red) ?? ''))])
            ->filter();

        if ($redes->isEmpty()) {
            return null;
        }

        $red = (string) $redes->keys()->first();
        $enlace = (string) $redes->first();

        return [
            'tipo' => 'redes',
            'segundos' => self::SEGUNDOS_QR,
            'red' => $red,
            'usuario' => self::usuario($enlace),
            'qr' => self::qr($enlace),
            'otras' => $redes->keys()->slice(1)->values()->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function videos(): array
    {
        return collect(self::VIDEOS)
            ->filter(fn (array $video): bool => is_file(public_path($video['archivo'])))
            ->map(fn (array $video): array => [
                'tipo' => 'video',
                'segundos' => self::SEGUNDOS_VIDEO,
                'archivo' => $video['archivo'],
                'portada' => is_file(public_path($video['portada'])) ? $video['portada'] : null,
                'titulo' => $video['titulo'],
                // Lo que va en verde, después del título
                'resalte' => $video['resalte'] ?? null,
            ])
            ->values()
            ->all();
    }

    /** Para vendedores: el QR a su página del sitio, con la etiqueta de la tablet. */
    private static function vendedores(): array
    {
        $enlace = route('vendedores') . '?utm_source=' . self::ETIQUETA;

        return [
            'tipo' => 'vendedores',
            'segundos' => self::SEGUNDOS_QR,
            'qr' => self::qr($enlace),
            'direccion' => preg_replace('#^https?://(www\.)?#', '', route('vendedores')),
            'recojo_desde' => (int) config('encarbox.sitio.recojo_gratis_desde', 10),
        ];
    }

    /** La reseña en Google, si está el enlace de la ficha. */
    private static function resena(): ?array
    {
        $enlace = trim((string) config('encarbox.sitio.resenas_google', ''));

        return $enlace === '' ? null : [
            'tipo' => 'resena',
            'segundos' => self::SEGUNDOS_QR,
            'qr' => self::qr($enlace),
        ];
    }

    /** «@encarbox» de https://www.tiktok.com/@encarbox; de un enlace sin usuario, nada. */
    private static function usuario(string $enlace): ?string
    {
        $camino = trim((string) parse_url($enlace, PHP_URL_PATH), '/');
        $primero = explode('/', $camino)[0] ?? '';

        if ($primero === '' || preg_match('/^@?[A-Za-z0-9._]{2,40}$/', $primero) !== 1 || in_array($primero, ['profile.php', 'pages'], true)) {
            return null;
        }

        return '@' . ltrim($primero, '@');
    }
}
