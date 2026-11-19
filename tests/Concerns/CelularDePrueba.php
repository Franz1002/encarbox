<?php

namespace Tests\Concerns;

use App\Models\SuscripcionAvisos;
use App\Models\User;
use App\Services\Avisos\WebPush;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;

/**
 * Un celular de prueba para los avisos (App\Services\Avisos): sus claves, como las da el navegador al activarlos, y
 * cómo lee lo que le llega (descifrarlo, como hace el navegador con el RFC 8291). WebPushTest comprueba que esto
 * descifra el ejemplo del RFC: así sirve para revisar los avisos de verdad.
 */
trait CelularDePrueba
{
    /** Las claves que un navegador inventa al activar los avisos: la privada se queda en el celular. */
    protected function celular(): array
    {
        $privada = WebPush::nuevaClave();
        $auth = random_bytes(16);

        return [
            'privada' => $privada,
            'p256dh' => WebPush::b64(WebPush::puntoDe($privada)),
            'auth' => WebPush::b64($auth),
        ];
    }

    /** Un equipo con los avisos activados para esa persona, con un celular de prueba detrás. */
    protected function equipo(User $usuario, ?string $endpoint = null): array
    {
        $celular = $this->celular();
        $endpoint ??= 'https://fcm.googleapis.com/fcm/send/' . bin2hex(random_bytes(8));

        $equipo = SuscripcionAvisos::create([
            'user_id' => $usuario->id,
            'endpoint' => $endpoint,
            'huella' => SuscripcionAvisos::huellaDe($endpoint),
            'p256dh' => $celular['p256dh'],
            'auth' => $celular['auth'],
            'equipo' => 'Chrome en Android',
        ]);

        return [$equipo, $celular];
    }

    /** Lo que el celular lee de un aviso que le llegó (el cuerpo cifrado con aes128gcm). */
    protected function descifrar(string $cuerpo, OpenSSLAsymmetricKey $privada, string $auth): string
    {
        $sal = substr($cuerpo, 0, 16);
        $largo = ord($cuerpo[20]);
        $publicaServidor = substr($cuerpo, 21, $largo);
        $cifrado = substr($cuerpo, 21 + $largo);

        $compartido = openssl_pkey_derive(openssl_pkey_get_public(WebPush::pemPublica($publicaServidor)), $privada);
        $ikm = hash_hkdf('sha256', $compartido, 32, "WebPush: info\0" . WebPush::puntoDe($privada) . $publicaServidor, WebPush::desdeB64($auth));
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);

        $claro = openssl_decrypt(substr($cifrado, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cifrado, -16));
        $this->assertIsString($claro, 'El celular no pudo descifrar el aviso.');

        // Al final va el delimitador 0x02 y, si lo hubiera, el relleno con ceros
        $claro = rtrim($claro, "\0");
        $this->assertSame("\x02", substr($claro, -1));

        return substr($claro, 0, -1);
    }

    /** Lo que leyó cada celular, en el orden en que salieron los avisos: [endpoint => datos del aviso]. */
    protected function avisosRecibidos(array $celulares): array
    {
        $leidos = [];

        foreach (Http::recorded() as [$pedido]) {
            /** @var Request $pedido */
            $celular = $celulares[$pedido->url()] ?? null;
            $this->assertNotNull($celular, 'Salió un aviso a un equipo que no es de la prueba: ' . $pedido->url());
            $leidos[$pedido->url()] = json_decode($this->descifrar($pedido->body(), $celular['privada'], $celular['auth']), true);
        }

        return $leidos;
    }
}
