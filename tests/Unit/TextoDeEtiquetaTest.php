<?php

namespace Tests\Unit;

use App\Support\TextoDeEtiqueta;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Lo que se saca del texto que leyó OCR.space en la foto de una etiqueta (Registrar con la cámara del celular): el nombre
 * del destinatario, su celular y lo que no se leía bien. Los textos son como los devuelve OCR.space: renglón por renglón.
 */
class TextoDeEtiquetaTest extends TestCase
{
    /** @return array<string, array{0: string, 1: ?string, 2: ?string, 3: array<int, string>}> */
    public static function etiquetas(): array
    {
        return [
            'la etiqueta en blanco de Encarbox, llenada a mano' => [
                "ENCARBOX encarbox.org\r\n• Para Maria Fernandez\r\n• Celular 70012345", 'Maria Fernandez', '+59170012345', [],
            ],
            'con dos puntos y en mayúsculas' => [
                "PARA: JUAN PEREZ LOPEZ\r\nCEL: 71234567", 'Juan Perez Lopez', '+59171234567', [],
            ],
            'la de un vendedor: el celular de «De:» es el suyo, no el del cliente' => [
                "De: Tienda Sol\r\nCel: 62208746\r\nPara: Ana Rojas\r\nCel: 76543210\r\nZona Sur, Calle 5", 'Ana Rojas', '+59176543210', [],
            ],
            // Lo normal (3 de diciembre, Franz): el nombre y, debajo, el celular. Con nombre y apellido no es una duda
            'escrito en la caja, sin «Para»: nombre y celular debajo' => [
                "Carla Gutierrez\r\n7654 3210", 'Carla Gutierrez', '+59176543210', [],
            ],
            'nombre y celular debajo, en minúsculas y con basura arriba' => [
                "~ ,\r\nmaria fernandez lopez\r\n70012345", 'Maria Fernandez Lopez', '+59170012345', [],
            ],
            'el nombre partido en dos renglones arriba del celular' => [
                "Maria\r\nFernandez Lopez\r\n70012345", 'Maria Fernandez Lopez', '+59170012345', [],
            ],
            'un solo nombre arriba del celular sigue siendo duda' => [
                "Daniela\r\n70012345", 'Daniela', '+59170012345', ['nombre'],
            ],
            'el nombre dos renglones más arriba, con algo en medio: duda' => [
                "Carla Gutierrez\r\nZona Sur\r\n70012345", 'Carla Gutierrez', '+59170012345', ['nombre'],
            ],
            'el nombre debajo del celular: duda' => [
                "70012345\r\nCarla Gutierrez", 'Carla Gutierrez', '+59170012345', ['nombre'],
            ],
            'un número leído en vez de una letra en el nombre: se arregla, como duda' => [
                "Mar1a Fernandez\r\n70012345", 'Maria Fernandez', '+59170012345', ['nombre'],
            ],
            'un 1 al final de un nombre es una «l»' => [
                "Danie1 Rojas\r\n70012345", 'Daniel Rojas', '+59170012345', ['nombre'],
            ],
            'letras del celular escrito a mano: Z por 2, G por 6, T por 7' => [
                "Ana Rojas\r\nT001 Z34G", 'Ana Rojas', '+59170012346', [],
            ],
            'el 7 leído como 1: se arregla, como duda' => [
                "Ana Rojas\r\n10012345", 'Ana Rojas', '+59170012345', ['celular'],
            ],
            '«Para María» con el apellido abajo' => [
                "Para Maria\r\nFernandez\r\nCel 70012345", 'Maria Fernandez', '+59170012345', [],
            ],
            '«Tel» y «Zona» no empiezan un número' => [
                "Ana Rojas\r\nTel 70012345\r\nZona 12345678 Sur", 'Ana Rojas', '+59170012345', [],
            ],
            '«Para» y «Celular» solos, con el dato abajo' => [
                "Para:\r\nLucia Fernandez\r\nCelular:\r\n70010073", 'Lucia Fernandez', '+59170010073', [],
            ],
            'con «Sr.» y el +591 con guiones' => [
                "Sr. Pedro Choque\r\n+591 700-12-345", 'Pedro Choque', '+59170012345', [],
            ],
            'letras que el lector confunde con números' => [
                "Para Ana Rojas\r\nCel 7OO1 2345", 'Ana Rojas', '+59170012345', [],
            ],
            'el remitente abajo: su celular no se toma' => [
                "Ana Rojas 76543210\r\nDe: Tienda Sol 62208746", 'Ana Rojas', '+59176543210', [],
            ],
            'lo escrito a mano quedó arriba de lo impreso' => [
                "ENCARBOX encarbox.org\r\nMaria Fernandez\r\ne Para\r\n70012345\r\no Celular", 'Maria Fernandez', '+59170012345', ['nombre'],
            ],
            'dos celulares sin pista: se toma el primero, como duda; el pedido no es un celular' => [
                "Pedido 12345678\r\nCliente: Rosa Mamani\r\nCel 70012345 o 76543210", 'Rosa Mamani', '+59170012345', ['celular'],
            ],
            'el celular pegado a la palabra' => [
                "Celular70012345\r\nNombre: Jorge Quispe", 'Jorge Quispe', '+59170012345', [],
            ],
            'una fecha y un carnet no son el celular' => [
                "02-12-2026\r\nCI 1234567\r\nPara Daniela Vargas", 'Daniela Vargas', null, ['celular'],
            ],
            'un número al que le falta un dígito queda para corregirlo' => [
                "Para Gabriela Rojas\r\nCel 7001234", 'Gabriela Rojas', '7001234', ['celular'],
            ],
            // Las vendedoras suelen escribir solo el nombre (3 de diciembre): con «Para» o «Nombre:» delante no es una duda
            'un solo nombre con «Para» delante' => [
                "Para Daniela\r\nCel 70012345", 'Daniela', '+59170012345', [],
            ],
            // Las tres etiquetas que mandó Franz el 3 de diciembre, como las lee OCR.space
            'etiqueta de una tienda, con la bolsa impresa detrás' => [
                "dp nories\r\n78355 - 2-5652\r\nw.docplasti.om\r\nNombre:..........EsTefani\r\nCelular:.........6389586 1\r\nMarket",
                'Estefani', '+59163895861', [],
            ],
            'etiqueta de una tienda, con el dato abajo de cada palabra' => [
                "Nombre:\r\nJhos\r\nCelular:\r\n62622689\r\nMarket\r\n2-5278355 www.docpl", 'Jhos', '+59162622689', [],
            ],
            'etiqueta de regalo: «To:» es para quién, y el celular está en «From:»' => [
                "Merry Christmas\r\nTo: Carla\r\nFrom: 70746877", 'Carla', '+59170746877', ['celular'],
            ],
            'en «From:» con un nombre, el celular es del vendedor: no se toma' => [
                "To: Carla Rojas\r\nFrom: Moda Valle 70746877", 'Carla Rojas', null, ['celular'],
            ],
            'en «De:» con el nombre de la tienda, tampoco' => [
                "To: Carla Rojas\r\nDe: Tienda Sol 70746877", 'Carla Rojas', null, ['celular'],
            ],
            'los acentos y la «ñ» se quedan; «de los» en minúscula' => [
                "Destinatario: MARÍA DE LOS ÁNGELES MUÑOZ\r\nWhatsApp 6 7547 583", 'María de los Ángeles Muñoz', '+59167547583', [],
            ],
            'nada que sirva' => [
                "garabato ilegible", null, null, ['nombre', 'celular'],
            ],
        ];
    }

    #[DataProvider('etiquetas')]
    public function test_saca_el_nombre_y_el_celular(string $texto, ?string $nombre, ?string $celular, array $dudas): void
    {
        $leido = TextoDeEtiqueta::interpretar($texto);

        $this->assertSame($nombre, $leido['nombre'], 'nombre');
        $this->assertSame($celular, $leido['celular'], 'celular');
        $this->assertSame($dudas, $leido['dudas'], 'dudas');
        $this->assertSame($nombre !== null || $celular !== null, $leido['leida']);
    }

    public function test_sin_nada_que_sirva_dice_por_que(): void
    {
        $this->assertStringContainsString('No se encontró el nombre ni el celular', (string) TextoDeEtiqueta::interpretar("ENCARBOX\r\nencarbox.org")['motivo']);
    }

    public function test_lo_que_no_es_un_nombre(): void
    {
        foreach (['encarbox.org', 'ENB-K3A7UV', 'R-01005', 'Zona Sur, Calle 5', 'Cochabamba', 'Total Bs 150', 'FRÁGIL', 'ana@gmail.com', 'Para', 'Qué es Camisa'] as $texto) {
            $this->assertNull(TextoDeEtiqueta::comoNombre($texto), $texto);
        }

        $this->assertSame('Ana Rojas', TextoDeEtiqueta::comoNombre('Sra. ana rojas'));
        $this->assertSame('Juan Pérez', TextoDeEtiqueta::comoNombre('Juan Pérez Cel 70012345'));
        $this->assertSame('Estefani Rojas', TextoDeEtiqueta::comoNombre('EsTefani RoJas'));
        $this->assertSame('Ronald McDonald', TextoDeEtiqueta::comoNombre('Ronald McDonald'));
        $this->assertNull(TextoDeEtiqueta::comoNombre('Merry Christmas'));
        $this->assertNull(TextoDeEtiqueta::comoNombre('Market'));
    }
}
