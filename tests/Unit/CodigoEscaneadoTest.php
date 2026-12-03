<?php

namespace Tests\Unit;

use App\Support\CodigoEscaneado;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Lo que llega al escanear un paquete (App\Support\CodigoEscaneado): el QR del talón (REF-0457) o el del ticket
 * (ENB-K3A7UV). En el buscador (leer), lo que escribe un lector USB, aunque esté configurado para otro teclado o se
 * sume a lo que ya había escrito. Con la cámara (leerQr), solo el QR entero, tal como lo imprime el sistema.
 */
class CodigoEscaneadoTest extends TestCase
{
    public static function talones(): array
    {
        return [
            'como lo imprime el talón' => ['REF-0457', 457, 'REF-0457'],
            'un número largo' => ['REF-12345', 12345, 'REF-12345'],
            'lector en inglés con el teclado en español' => ["REF'0457", 457, 'REF-0457'],
            'lo mismo con mayúscula' => ['REF?0457', 457, 'REF-0457'],
            'un lector que deja afuera el guion' => ['REF0457', 457, 'REF-0457'],
            'con guion bajo' => ['REF_0457', 457, 'REF-0457'],
            'en minúsculas (Bloq Mayús)' => ['ref-0457', 457, 'REF-0457'],
            'con espacios alrededor' => ['  REF-0457  ', 457, 'REF-0457'],
            'sumado al "ENB-" del buscador' => ['ENB-REF-0457', 457, 'REF-0457'],
            'sumado y con otro teclado' => ["ENB-REF'0457", 457, 'REF-0457'],
            'sumado y sin guion' => ['ENB-REF0457', 457, 'REF-0457'],
            'con el cursor al principio del buscador' => ['REF-0457ENB-', 457, 'REF-0457'],
            // Después de una búsqueda el cursor queda al final: el lector escribe pegado al número anterior
            'después del número de la búsqueda anterior' => ['ENB-K3A7UVREF-0458', 458, 'REF-0458'],
            'después del talón anterior' => ['REF-0457REF-0458', 458, 'REF-0458'],
            'después del talón anterior, con otro teclado' => ["REF-0457REF'0458", 458, 'REF-0458'],
            'después de un número escrito a medias' => ['ENB-K3REF-0458', 458, 'REF-0458'],
            'después de cualquier cosa' => ['XREF-0457', 457, 'REF-0457'],
        ];
    }

    #[DataProvider('talones')]
    public function test_en_el_buscador_el_talon_es_el_numero_interno_del_paquete(string $leido, int $numero, string $texto): void
    {
        $this->assertSame(['referencia' => $numero, 'texto' => $texto], CodigoEscaneado::leer($leido));
    }

    public static function tickets(): array
    {
        return [
            'como lo imprime el ticket' => ['ENB-K3A7UV', 'ENB-K3A7UV'],
            'lector en inglés con el teclado en español' => ["ENB'K3A7UV", 'ENB-K3A7UV'],
            'lo mismo con mayúscula' => ['ENB?K3A7UV', 'ENB-K3A7UV'],
            'sin guion' => ['ENBK3A7UV', 'ENB-K3A7UV'],
            'con un espacio' => ['ENB K3A7UV', 'ENB-K3A7UV'],
            'en minúsculas' => ['enb-k3a7uv', 'ENB-K3A7UV'],
            'sumado al "ENB-" del buscador' => ['ENB-ENB-K3A7UV', 'ENB-K3A7UV'],
            'sumado y con otro teclado' => ["ENB-ENB'K3A7UV", 'ENB-K3A7UV'],
            'con el cursor al principio del buscador' => ['ENB-K3A7UVENB-', 'ENB-K3A7UV'],
            'después del talón anterior' => ['REF-0457ENB-K3A7UV', 'ENB-K3A7UV'],
            'después del número anterior' => ['ENB-6PJWFXENB-K3A7UV', 'ENB-K3A7UV'],
            'después de cualquier cosa' => ['XENB-K3A7UV', 'ENB-K3A7UV'],
            'dentro del enlace del seguimiento' => ['https://encarbox.org/seguimiento/ENB-K3A7UV', 'ENB-K3A7UV'],
            'en el enlace, con algo detrás' => ['https://encarbox.org/seguimiento/ENB-K3A7UV?desde=wsp', 'ENB-K3A7UV'],
            // Un número de paquete de verdad puede llevar "REF" y cifras: sigue siendo ese paquete, no un talón
            'un número que lleva REF adentro' => ['ENB-REF234', 'ENB-REF234'],
            'uno que empieza como el talón, sin guion' => ['ENBREF234', 'ENB-REF234'],
        ];
    }

    #[DataProvider('tickets')]
    public function test_en_el_buscador_el_ticket_es_el_numero_de_paquete(string $leido, string $codigo): void
    {
        $this->assertSame(['codigo' => $codigo, 'texto' => $codigo], CodigoEscaneado::leer($leido));
    }

    public static function ajenos(): array
    {
        return [
            'vacío' => [''],
            'solo espacios' => ['   '],
            'el "ENB-" del buscador, sin nada más' => ['ENB-'],
            'un número de paquete a medias' => ['ENB-K3A7U'],
            'un número de paquete con una letra de más' => ['ENB-K3A7UVX'],
            'un número de paquete entre letras' => ['XENB-K3A7UVX'],
            'pegado a una palabra en medio de un texto' => ['XENB-K3A7UV/ABC'],
            'REF sin número' => ['REF-'],
            'REF con letras' => ['REF-ABCD'],
            'REF entre letras' => ['XREF-0457X'],
            'REF con un número de más de 9 cifras' => ['REF-1234567890'],
            'el enlace de un vendedor' => ['https://encarbox.org/v/Ab3dEf7hJk9mNp2qRs4t'],
            'otro sitio' => ['https://example.com/promo?codigo=123'],
            'un texto cualquiera' => ['Hola, ¿qué tal?'],
            'el celular del cliente' => ['+59170000001'],
        ];
    }

    #[DataProvider('ajenos')]
    public function test_en_el_buscador_lo_demas_no_es_de_encarbox(string $leido): void
    {
        $this->assertNull(CodigoEscaneado::leer($leido));
        $this->assertNull(CodigoEscaneado::leerQr($leido));
    }

    public function test_la_camara_lee_solo_el_qr_entero(): void
    {
        $this->assertSame(['referencia' => 457, 'texto' => 'REF-0457'], CodigoEscaneado::leerQr('REF-0457'));
        $this->assertSame(['referencia' => 12345, 'texto' => 'REF-12345'], CodigoEscaneado::leerQr('REF-12345'));
        $this->assertSame(['codigo' => 'ENB-K3A7UV', 'texto' => 'ENB-K3A7UV'], CodigoEscaneado::leerQr('ENB-K3A7UV'));
        $this->assertSame(['codigo' => 'ENB-REF234', 'texto' => 'ENB-REF234'], CodigoEscaneado::leerQr('ENB-REF234'));
        $this->assertSame('ENB-K3A7UV', CodigoEscaneado::leerQr(" ENB-K3A7UV\n")['codigo'] ?? null);
    }

    public function test_la_camara_lee_el_enlace_del_seguimiento_del_ticket(): void
    {
        // Desde el 3 de diciembre el QR del ticket es el enlace del seguimiento (Package::qrDelTicket)
        $esperado = ['codigo' => 'ENB-K3A7UV', 'texto' => 'ENB-K3A7UV'];
        $this->assertSame($esperado, CodigoEscaneado::leerQr('https://encarbox.org/seguimiento/ENB-K3A7UV'));
        $this->assertSame($esperado, CodigoEscaneado::leerQr('https://www.encarbox.org/seguimiento/ENB-K3A7UV/'));
        $this->assertSame($esperado, CodigoEscaneado::leerQr('http://encarbox.org/seguimiento/enb-k3a7uv'));

        // También el de este sistema (APP_URL): la laptop, la demo
        config(['app.url' => 'https://demo.encarbox.org']);
        $this->assertSame($esperado, CodigoEscaneado::leerQr('https://demo.encarbox.org/seguimiento/ENB-K3A7UV'));
    }

    public static function qrAjenos(): array
    {
        return [
            // El QR de otro negocio, aunque diga "REF" o "ENB" en el medio: la cámara no lo toma por un talón
            'un pedido de otro negocio' => ['PEDIDO-REF-0001'],
            'una orden con espacios' => ['ORDEN REF 1'],
            'un enlace de otra tienda' => ['https://tienda.example/p?ref_1'],
            // El camino del seguimiento en otra dirección, o algo pegado: no es el ticket de Encarbox
            'el seguimiento en otro sitio' => ['https://encarbox.org.example.com/seguimiento/ENB-K3A7UV'],
            'otro sitio con el mismo camino' => ['https://tienda.example/seguimiento/ENB-K3A7UV'],
            'el seguimiento con algo más' => ['https://encarbox.org/seguimiento/ENB-K3A7UV/en-vivo'],
            // Lo que solo puede escribir un lector USB en el buscador
            'con otro teclado' => ["REF'0457"],
            'sin guion' => ['REF0457'],
            'sumado al buscador' => ['ENB-REF-0457'],
            'dos seguidos' => ['ENB-K3A7UVREF-0458'],
        ];
    }

    #[DataProvider('qrAjenos')]
    public function test_la_camara_no_toma_por_talon_otro_qr(string $leido): void
    {
        $this->assertNull(CodigoEscaneado::leerQr($leido));
    }

    public function test_nada_y_un_texto_enorme_no_rompen_nada(): void
    {
        $this->assertNull(CodigoEscaneado::leer(null));
        $this->assertNull(CodigoEscaneado::leerQr(null));

        // Un QR puede traer miles de letras: solo se miran las primeras, donde estaría lo de Encarbox
        $this->assertNull(CodigoEscaneado::leer(str_repeat('A', 5000) . ' ENB-K3A7UV'));
        $this->assertSame('ENB-K3A7UV', CodigoEscaneado::leer('ENB-K3A7UV ' . str_repeat('A', 5000))['codigo'] ?? null);
    }
}
