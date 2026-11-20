<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Services\Avisos\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CelularDePrueba;
use Tests\TestCase;

/**
 * El protocolo de los avisos al celular (App\Services\Avisos\WebPush): el cifrado del RFC 8291 con sus valores de
 * ejemplo, la firma VAPID (RFC 8292), la clave del sistema y a quién se le escribe. Los valores del RFC también se
 * comprobaron con http_ece, la librería del autor del estándar.
 */
class WebPushTest extends TestCase
{
    use CelularDePrueba;
    use RefreshDatabase;

    // RFC 8291, apéndice A
    private const TEXTO = 'When I grow up, I want to be a watermelon';

    private const SERVIDOR_PRIVADA = 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw';

    private const SERVIDOR_PUBLICA = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';

    private const CELULAR_PRIVADA = 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94';

    private const CELULAR_PUBLICA = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';

    private const SAL = 'DGv6ra1nlYgDCS1FRnbzlw';

    private const AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';

    private const CIFRADO = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27ml'
        . 'mlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPT'
        . 'pK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN';

    public function test_cifra_igual_que_el_ejemplo_del_rfc_8291(): void
    {
        $privada = WebPush::pemPrivada(WebPush::desdeB64(self::SERVIDOR_PRIVADA), WebPush::desdeB64(self::SERVIDOR_PUBLICA));

        $cifrado = WebPush::cifrar(self::TEXTO, self::CELULAR_PUBLICA, self::AUTH, $privada, WebPush::desdeB64(self::SAL));

        $this->assertSame(self::CIFRADO, WebPush::b64($cifrado));
    }

    public function test_el_celular_lee_lo_que_se_le_cifra(): void
    {
        // El ejemplo del RFC, con la clave del celular del RFC: así se sabe que descifrar() lee como un navegador
        $celularRfc = openssl_pkey_get_private(WebPush::pemPrivada(WebPush::desdeB64(self::CELULAR_PRIVADA), WebPush::desdeB64(self::CELULAR_PUBLICA)));
        $this->assertSame(self::TEXTO, $this->descifrar(WebPush::desdeB64(self::CIFRADO), $celularRfc, self::AUTH));

        // Y un aviso de verdad: una clave de un solo uso y una sal al azar cada vez
        $celular = $this->celular();
        $texto = '{"titulo":"Llegó un comprobante","cuerpo":"María F. (ENB-K3A7UV) mandó su comprobante de Bs 18."}';
        $uno = WebPush::cifrar($texto, $celular['p256dh'], $celular['auth']);
        $otro = WebPush::cifrar($texto, $celular['p256dh'], $celular['auth']);

        $this->assertNotSame($uno, $otro);
        $this->assertSame($texto, $this->descifrar($uno, $celular['privada'], $celular['auth']));
        $this->assertSame($texto, $this->descifrar($otro, $celular['privada'], $celular['auth']));
    }

    public function test_la_firma_vapid_es_un_jwt_es256_para_ese_servicio(): void
    {
        $cabecera = WebPush::firma('https://fcm.googleapis.com/fcm/send/abc123', 1900000000);

        $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $cabecera);
        preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $cabecera, $partes);

        $this->assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode(WebPush::desdeB64($partes[1]), true));
        $this->assertSame(
            ['aud' => 'https://fcm.googleapis.com', 'exp' => 1900000000, 'sub' => 'https://encarbox.org'],
            json_decode(WebPush::desdeB64($partes[2]), true),
        );
        $this->assertSame(WebPush::clavePublica(), $partes[4]);

        // La firma (r y s de 32 bytes) se verifica con la clave pública que va en k=, pasada a DER como la pide openssl
        $firma = WebPush::desdeB64($partes[3]);
        $this->assertSame(64, strlen($firma));
        $entero = function (string $numero): string {
            $numero = ltrim($numero, "\0");
            $numero = ord($numero[0]) > 0x7F ? "\0" . $numero : $numero;

            return "\x02" . chr(strlen($numero)) . $numero;
        };
        $der = $entero(substr($firma, 0, 32)) . $entero(substr($firma, 32));
        $der = "\x30" . chr(strlen($der)) . $der;

        $publica = openssl_pkey_get_public(WebPush::pemPublica(WebPush::desdeB64($partes[4])));
        $this->assertSame(1, openssl_verify($partes[1] . '.' . $partes[2], $der, $publica, OPENSSL_ALGO_SHA256));
        $this->assertSame(0, openssl_verify($partes[1] . '.' . $partes[2] . 'x', $der, $publica, OPENSSL_ALGO_SHA256));
    }

    public function test_la_clave_del_sistema_se_crea_una_vez_y_queda(): void
    {
        $this->assertNull(Ajuste::find(WebPush::AJUSTE));

        $clave = WebPush::clavePublica();

        $this->assertSame(65, strlen(WebPush::desdeB64($clave)));
        $this->assertSame($clave, WebPush::clavePublica());
        $this->assertSame($clave, Ajuste::find(WebPush::AJUSTE)->valor['publica']);

        // Si lo guardado no sirve, se reemplaza por una nueva
        Ajuste::guardar(WebPush::AJUSTE, ['publica' => 'no', 'privada' => 'no']);
        $nueva = WebPush::clavePublica();
        $this->assertSame(65, strlen(WebPush::desdeB64($nueva)));
        $this->assertNotSame($clave, $nueva);
        $this->assertSame($nueva, WebPush::clavePublica());
    }

    public function test_solo_se_le_escribe_a_los_servicios_de_avisos(): void
    {
        foreach ([
            'https://fcm.googleapis.com/fcm/send/abc',
            'https://updates.push.services.mozilla.com/wpush/v2/abc',
            'https://web.push.apple.com/abc',
            'https://wns2-bl2p.notify.windows.com/w/?token=abc',
        ] as $bien) {
            $this->assertTrue(WebPush::servicioPermitido($bien), $bien);
        }

        foreach ([
            'http://fcm.googleapis.com/fcm/send/abc',
            'https://fcm.googleapis.com.ejemplo.com/abc',
            'https://ejemplo.com/fcm.googleapis.com',
            'https://usuario@fcm.googleapis.com/abc',
            'https://fcm.googleapis.com:8443/abc',
            'https://127.0.0.1/abc',
            'https://localhost/abc',
            'no es una dirección',
        ] as $mal) {
            $this->assertFalse(WebPush::servicioPermitido($mal), $mal);
        }
    }

    public function test_las_claves_del_navegador_tienen_que_ser_de_verdad(): void
    {
        $celular = $this->celular();

        $this->assertTrue(WebPush::clavesDelNavegadorValidas($celular['p256dh'], $celular['auth']));
        $this->assertFalse(WebPush::clavesDelNavegadorValidas($celular['p256dh'], 'corto'));
        $this->assertFalse(WebPush::clavesDelNavegadorValidas('abc', $celular['auth']));
        // 65 bytes con la forma de un punto, pero que no está en la curva
        $this->assertFalse(WebPush::clavesDelNavegadorValidas(WebPush::b64("\x04" . str_repeat("\x01", 64)), $celular['auth']));
    }

    public function test_enviar_manda_el_aviso_cifrado_con_sus_cabeceras(): void
    {
        [$equipo, $celular] = $this->equipo($this->usuario('cajero'));
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        $resultado = WebPush::enviar($equipo, ['titulo' => 'Prueba', 'cuerpo' => 'Hola'], 'paquete-7');

        $this->assertSame('ok', $resultado['resultado']);
        Http::assertSent(function (Request $pedido) use ($equipo, $celular): bool {
            return $pedido->url() === $equipo->endpoint
                && $pedido->method() === 'POST'
                && str_starts_with($pedido->header('Authorization')[0], 'vapid t=')
                && $pedido->header('Content-Encoding')[0] === 'aes128gcm'
                && $pedido->header('Content-Type')[0] === 'application/octet-stream'
                && $pedido->header('TTL')[0] === (string) WebPush::TTL
                && $pedido->header('Urgency')[0] === 'high'
                && $pedido->header('Topic')[0] === 'paquete-7'
                && json_decode($this->descifrar($pedido->body(), $celular['privada'], $celular['auth']), true) === ['titulo' => 'Prueba', 'cuerpo' => 'Hola'];
        });
    }

    public function test_cada_respuesta_del_servicio_dice_que_hacer(): void
    {
        [$equipo] = $this->equipo($this->usuario('cajero'));

        $respuestas = [[201, 'ok'], [404, 'ya_no_existe'], [410, 'ya_no_existe'], [403, 'error'], [500, 'error']];
        $secuencia = Http::sequence();

        foreach ($respuestas as [$estado]) {
            $secuencia->push($estado >= 400 ? 'algo pasó' : '', $estado);
        }

        // Y al final, sin conexión
        Http::fake(['fcm.googleapis.com/*' => $secuencia->pushFailedConnection('sin red')]);

        foreach ($respuestas as [$estado, $esperado]) {
            $this->assertSame($esperado, WebPush::enviar($equipo, ['titulo' => 'x'])['resultado'], "Respuesta {$estado}");
        }

        $sinRed = WebPush::enviar($equipo, ['titulo' => 'x']);
        $this->assertSame('error', $sinRed['resultado']);
        $this->assertSame('No hubo conexión con el servicio de avisos.', $sinRed['detalle']);
        Http::assertSentCount(6);

        // A una dirección que no es de un servicio de avisos no se le escribe nunca
        $equipo->endpoint = 'https://ejemplo.com/avisos';
        $this->assertSame('ya_no_existe', WebPush::enviar($equipo, ['titulo' => 'x'])['resultado']);
        Http::assertSentCount(6);
    }
}
