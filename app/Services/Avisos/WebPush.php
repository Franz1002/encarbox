<?php

namespace App\Services\Avisos;

use App\Models\Ajuste;
use App\Models\SuscripcionAvisos;
use App\Models\SuscripcionVendedor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Throwable;

/**
 * El protocolo de los avisos al celular (Web Push), hecho con el openssl de PHP para no sumar paquetes de Composer:
 * - cada aviso va cifrado para ese navegador (RFC 8291, "aes128gcm"): el servicio de avisos (Google, Mozilla, Apple)
 *   lo lleva sin poder leerlo;
 * - y firmado con la clave del sistema (VAPID, RFC 8292): el servicio lo acepta solo si viene de quien activó los
 *   avisos en ese navegador.
 *
 * La clave del sistema se crea sola la primera vez y queda en la base (el ajuste "avisos.vapid"), sin cifrar, como
 * todo lo demás (la APP_KEY no cifra nada): quien tiene la base puede mandar avisos a los equipos anotados, que
 * también están en la base. Si la clave cambia, cada equipo vuelve a activar los avisos solo, la próxima vez que
 * alguien entra al panel desde él (public/js/avisos-celular.js).
 *
 * Lo prueba WebPushTest, con los valores de ejemplo del RFC 8291.
 */
final class WebPush
{
    public const AJUSTE = 'avisos.vapid';

    /** Cuánto guarda el servicio un aviso si el celular está apagado o sin señal: 12 horas. Después lo descarta. */
    public const TTL = 43200;

    /** Lo más largo que puede ser un aviso antes de cifrarlo: el servicio acepta hasta 4096 bytes ya cifrado. */
    public const MAXIMO = 3000;

    // Los prefijos DER de las claves P-256 (prime256v1): con ellos se arma, a partir de sus números, una clave que
    // openssl entienda
    private const DER_PUBLICA = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private const DER_PRIVADA_INICIO = '30770201010420';

    private const DER_PRIVADA_MEDIO = 'a00a06082a8648ce3d030107a144034200';

    /**
     * Los servicios de avisos de los navegadores. El sistema solo les escribe a estos: la dirección la manda el
     * navegador, y sin esta lista alguien podría hacer que el servidor le escriba a cualquier lado.
     */
    private const SERVICIOS = [
        'fcm.googleapis.com',        // Chrome (también en Android), Samsung Internet, Opera, Brave
        'android.googleapis.com',
        'push.services.mozilla.com', // Firefox
        'notify.windows.com',        // Edge en Windows
        'push.apple.com',            // Safari (iPhone con la app instalada, Mac)
    ];

    /** La clave pública del sistema, en base64url: el navegador la pide para activar los avisos (applicationServerKey). */
    public static function clavePublica(): string
    {
        return self::claves()['publica'];
    }

    /**
     * Las claves del sistema (VAPID): la pública en base64url (65 bytes) y la privada en PEM. La primera vez se crean.
     *
     * @return array{publica: string, privada: string}
     */
    public static function claves(): array
    {
        $guardadas = Ajuste::obtener(self::AJUSTE);

        if (self::sirven($guardadas)) {
            return $guardadas;
        }

        $nuevas = self::crearClaves();

        // Si dos pedidos llegan juntos la primera vez, queda la que se guardó primero y los dos usan esa: una clave
        // que se pisara dejaría sin avisos al navegador que la recibió
        Ajuste::query()->insertOrIgnore([
            'clave' => self::AJUSTE,
            'valor' => json_encode($nuevas),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::forget('ajuste.' . self::AJUSTE);
        $guardadas = Ajuste::obtener(self::AJUSTE);

        if (self::sirven($guardadas)) {
            return $guardadas;
        }

        // Lo guardado no sirve (no debería pasar): se reemplaza
        Ajuste::guardar(self::AJUSTE, $nuevas);

        return $nuevas;
    }

    /** ¿Esta dirección es de un servicio de avisos de verdad? Solo https, sin puerto raro y de la lista. */
    public static function servicioPermitido(string $endpoint): bool
    {
        $partes = parse_url($endpoint);

        if (! is_array($partes) || ($partes['scheme'] ?? '') !== 'https' || empty($partes['host'])
            || isset($partes['user']) || isset($partes['pass']) || (isset($partes['port']) && (int) $partes['port'] !== 443)) {
            return false;
        }

        $host = strtolower($partes['host']);

        foreach (self::SERVICIOS as $servicio) {
            if ($host === $servicio || str_ends_with($host, '.' . $servicio)) {
                return true;
            }
        }

        return false;
    }

    /** ¿Las claves que da el navegador tienen la forma que deben? p256dh: un punto de P-256 (65 bytes); auth: 16 bytes. */
    public static function clavesDelNavegadorValidas(string $p256dh, string $auth): bool
    {
        $publica = self::desdeB64($p256dh);

        return strlen($publica) === 65 && $publica[0] === "\x04" && strlen(self::desdeB64($auth)) === 16
            && openssl_pkey_get_public(self::pemPublica($publica)) !== false;
    }

    /**
     * Manda un aviso a un equipo: de alguien del personal o de un vendedor (AvisosVendedor). $tema: con el mismo tema,
     * el servicio reemplaza el aviso que todavía no entregó (por ejemplo, "por vencer" y después "vencido" del mismo
     * paquete, con el celular apagado).
     *
     * @param  array<string, mixed>  $datos  lo que lee el service worker (public/sw.js o sw-vendedor.js): titulo, cuerpo, url, etiqueta
     * @return array{resultado: string, estado: ?int, detalle: ?string} resultado: "ok", "ya_no_existe" (el navegador
     *                                                                  quitó los avisos: hay que borrar la suscripción) o "error"
     */
    public static function enviar(SuscripcionAvisos|SuscripcionVendedor $suscripcion, array $datos, ?string $tema = null): array
    {
        if (! self::servicioPermitido((string) $suscripcion->endpoint)) {
            return ['resultado' => 'ya_no_existe', 'estado' => null, 'detalle' => 'La dirección no es de un servicio de avisos.'];
        }

        try {
            $json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            if (strlen($json) > self::MAXIMO) {
                throw new RuntimeException('El aviso es demasiado largo (' . strlen($json) . ' bytes).');
            }

            $cabeceras = [
                'Authorization' => self::firma((string) $suscripcion->endpoint),
                'TTL' => (string) self::TTL,
                // "high": el celular lo muestra en el momento, aunque esté ahorrando batería
                'Urgency' => 'high',
                'Content-Encoding' => 'aes128gcm',
            ];

            if ($tema !== null && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $tema) === 1) {
                $cabeceras['Topic'] = $tema;
            }

            $respuesta = Http::withHeaders($cabeceras)
                ->withBody(self::cifrar($json, (string) $suscripcion->p256dh, (string) $suscripcion->auth), 'application/octet-stream')
                ->connectTimeout(5)
                ->timeout(10)
                ->post((string) $suscripcion->endpoint);
        } catch (ConnectionException) {
            return ['resultado' => 'error', 'estado' => null, 'detalle' => 'No hubo conexión con el servicio de avisos.'];
        } catch (Throwable $e) {
            // Un error del sistema (las claves, el cifrado): queda anotado para buscarlo
            report($e);

            return ['resultado' => 'error', 'estado' => null, 'detalle' => 'No se pudo preparar el aviso.'];
        }

        $estado = $respuesta->status();

        if ($respuesta->successful()) {
            return ['resultado' => 'ok', 'estado' => $estado, 'detalle' => null];
        }

        // 404 y 410: el navegador quitó los avisos (o se borraron sus datos). No van a volver a funcionar
        if (in_array($estado, [404, 410], true)) {
            return ['resultado' => 'ya_no_existe', 'estado' => $estado, 'detalle' => 'El equipo ya no recibe avisos.'];
        }

        return [
            'resultado' => 'error',
            'estado' => $estado,
            'detalle' => mb_substr('El servicio de avisos respondió ' . $estado
                . (trim($respuesta->body()) !== '' ? ': ' . trim(strip_tags($respuesta->body())) : '.'), 0, 190),
        ];
    }

    /**
     * Cifra un aviso para un navegador (RFC 8291 con aes128gcm, en un solo registro).
     * $privadaPem y $sal son para las pruebas (los valores de ejemplo del RFC): de verdad, cada aviso usa una clave de
     * un solo uso y una sal al azar.
     */
    public static function cifrar(string $texto, string $p256dh, string $auth, ?string $privadaPem = null, ?string $sal = null): string
    {
        $publicaCelular = self::desdeB64($p256dh);
        $secreto = self::desdeB64($auth);

        if (strlen($publicaCelular) !== 65 || $publicaCelular[0] !== "\x04" || strlen($secreto) !== 16) {
            throw new RuntimeException('Las claves del navegador no tienen la forma esperada.');
        }

        $privada = $privadaPem !== null ? openssl_pkey_get_private($privadaPem) : self::nuevaClave();
        $celular = openssl_pkey_get_public(self::pemPublica($publicaCelular));

        if ($privada === false || $celular === false) {
            throw new RuntimeException('Una de las claves no es válida.');
        }

        $publicaPropia = self::puntoDe($privada);
        $sal ??= random_bytes(16);
        $compartido = openssl_pkey_derive($celular, $privada);

        if (! is_string($compartido) || strlen($compartido) !== 32 || strlen($sal) !== 16) {
            throw new RuntimeException('No se pudo calcular la clave compartida.');
        }

        // RFC 8291, sección 3.4: la clave del contenido sale del secreto compartido, del secreto del navegador y de
        // las dos claves públicas
        $ikm = hash_hkdf('sha256', $compartido, 32, "WebPush: info\0" . $publicaCelular . $publicaPropia, $secreto);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);

        // Un solo registro: el texto y el delimitador 0x02 ("último registro"), sin relleno
        $cifrado = openssl_encrypt($texto . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $etiqueta, '', 16);

        if ($cifrado === false) {
            throw new RuntimeException('No se pudo cifrar el aviso.');
        }

        // La cabecera de aes128gcm (RFC 8188): la sal, el tamaño del registro (4096), y la clave pública propia
        return $sal . pack('N', 4096) . chr(65) . $publicaPropia . $cifrado . $etiqueta;
    }

    /**
     * La cabecera Authorization de VAPID (RFC 8292): un JWT firmado con la clave del sistema, para el servicio de esa
     * dirección, que vale 12 horas (el máximo son 24).
     */
    public static function firma(string $endpoint, ?int $vence = null): string
    {
        $partes = parse_url($endpoint);
        $audiencia = ($partes['scheme'] ?? 'https') . '://' . ($partes['host'] ?? '')
            . (isset($partes['port']) ? ':' . $partes['port'] : '');

        $claves = self::claves();
        $entrada = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']))
            . '.' . self::b64(json_encode([
                'aud' => $audiencia,
                'exp' => $vence ?? time() + 12 * 3600,
                'sub' => self::contacto(),
            ], JSON_UNESCAPED_SLASHES));

        $privada = openssl_pkey_get_private($claves['privada']);

        if ($privada === false || ! openssl_sign($entrada, $der, $privada, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('No se pudo firmar el aviso.');
        }

        return 'vapid t=' . $entrada . '.' . self::b64(self::firmaCruda($der)) . ', k=' . $claves['publica'];
    }

    /** Una clave privada P-256 en PEM a partir de sus números: d (32 bytes) y su punto público (65 bytes). Para las pruebas. */
    public static function pemPrivada(string $d, string $punto): string
    {
        $der = hex2bin(self::DER_PRIVADA_INICIO) . str_pad($d, 32, "\0", STR_PAD_LEFT) . hex2bin(self::DER_PRIVADA_MEDIO) . $punto;

        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    /** Una clave pública P-256 en PEM a partir de su punto (65 bytes, empieza con 0x04). */
    public static function pemPublica(string $punto): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::DER_PUBLICA) . $punto), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /** El punto público de una clave (65 bytes: 0x04, x e y de 32 bytes cada uno). */
    public static function puntoDe(OpenSSLAsymmetricKey $clave): string
    {
        $ec = openssl_pkey_get_details($clave)['ec'] ?? null;

        if (! is_array($ec) || ! isset($ec['x'], $ec['y'])) {
            throw new RuntimeException('La clave no es de curva elíptica.');
        }

        // openssl no devuelve los ceros de adelante: se completan
        return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** De base64url (o base64 común) a bytes. Vacío si no se puede leer. */
    public static function desdeB64(string $texto): string
    {
        $texto = strtr(trim($texto), '-_', '+/');
        $bytes = base64_decode($texto . str_repeat('=', (4 - strlen($texto) % 4) % 4), true);

        return $bytes === false ? '' : $bytes;
    }

    /** Una clave P-256 nueva (la del sistema, la primera vez, o la de un solo uso de cada aviso). */
    public static function nuevaClave(): OpenSSLAsymmetricKey
    {
        $clave = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC] + self::configOpenssl());

        if ($clave === false) {
            throw new RuntimeException('openssl no pudo crear una clave: ' . (openssl_error_string() ?: 'sin detalle'));
        }

        return $clave;
    }

    /** @return array{publica: string, privada: string} */
    private static function crearClaves(): array
    {
        $clave = self::nuevaClave();

        if (! openssl_pkey_export($clave, $pem, null, self::configOpenssl())) {
            throw new RuntimeException('openssl no pudo guardar la clave: ' . (openssl_error_string() ?: 'sin detalle'));
        }

        return ['publica' => self::b64(self::puntoDe($clave)), 'privada' => $pem];
    }

    private static function sirven(mixed $claves): bool
    {
        if (! is_array($claves) || ! is_string($claves['publica'] ?? null) || ! is_string($claves['privada'] ?? null)) {
            return false;
        }

        $publica = self::desdeB64($claves['publica']);

        return strlen($publica) === 65 && $publica[0] === "\x04" && openssl_pkey_get_private($claves['privada']) !== false;
    }

    /**
     * En Windows (XAMPP), openssl no encuentra solo su archivo de configuración y no crea claves: se le dice dónde está
     * el que trae XAMPP. En el hosting (Linux) no hace falta.
     *
     * @return array<string, string>
     */
    private static function configOpenssl(): array
    {
        if (PHP_OS_FAMILY !== 'Windows' || getenv('OPENSSL_CONF')) {
            return [];
        }

        $archivo = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'openssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';

        return is_file($archivo) ? ['config' => $archivo] : [];
    }

    /** A quién puede escribirle el servicio de avisos si algo anda mal: la dirección del sitio (con https). */
    private static function contacto(): string
    {
        $url = rtrim((string) config('app.url'), '/');

        return str_starts_with($url, 'https://') ? $url : 'https://encarbox.org';
    }

    /** La firma ECDSA que da openssl (DER: una secuencia con r y s) en la forma de los JWT: r y s de 32 bytes, juntos. */
    private static function firmaCruda(string $der): string
    {
        $pos = 2;

        // El largo de la secuencia: con P-256 siempre cabe en un byte, pero por si acaso
        if ((ord($der[1] ?? "\0") & 0x80) !== 0) {
            $pos += ord($der[1]) & 0x7F;
        }

        $numeros = [];

        for ($i = 0; $i < 2; $i++) {
            if (($der[$pos] ?? '') !== "\x02") {
                throw new RuntimeException('La firma no tiene la forma esperada.');
            }

            $largo = ord($der[$pos + 1]);
            $numeros[] = str_pad(ltrim(substr($der, $pos + 2, $largo), "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $largo;
        }

        return $numeros[0] . $numeros[1];
    }
}
