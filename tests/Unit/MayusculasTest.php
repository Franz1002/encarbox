<?php

namespace Tests\Unit;

use App\Support\Mayusculas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Las mayúsculas del registro (App\Support\Mayusculas), como las pidió Franz el 20 de noviembre. */
class MayusculasTest extends TestCase
{
    public static function nombres(): array
    {
        return [
            'en minúsculas' => ['maría de los ángeles pérez', 'María de los Ángeles Pérez'],
            'en mayúsculas' => ['MARÍA DE LOS ÁNGELES PÉREZ', 'María de los Ángeles Pérez'],
            'con espacios de más' => ['  juan  carlos   rojas ', 'Juan Carlos Rojas'],
            'la partícula al empezar' => ['de la cruz mamani', 'De la Cruz Mamani'],
            'con «y»' => ['ñuflo Y CHÁVEZ', 'Ñuflo y Chávez'],
            'compuesto' => ['ana-maría quispe', 'Ana-María Quispe'],
            'mayúscula a propósito' => ['Ronald McDonald', 'Ronald McDonald'],
            'una sigla' => ['Farmacia Chávez SRL', 'Farmacia Chávez SRL'],
            'un apellido en mayúsculas' => ['Ana QUISPE', 'Ana Quispe'],
            'ya bien' => ['Lucía Vargas', 'Lucía Vargas'],
            'vacío' => ['', ''],
        ];
    }

    #[DataProvider('nombres')]
    public function test_el_nombre_del_destinatario(string $escrito, string $queda): void
    {
        $this->assertSame($queda, Mayusculas::nombre($escrito));
    }

    public static function descripciones(): array
    {
        return [
            'cada bulto' => ['camisa; libro', 'Camisa; Libro'],
            'sin espacio después de «;»' => ['camisa;libro', 'Camisa; Libro'],
            'lo demás como se escribió' => ['celular Samsung; caja de zapatos', 'Celular Samsung; Caja de zapatos'],
            'todo en mayúsculas' => ['CELULAR; CAJA DE ZAPATOS', 'Celular; Caja de zapatos'],
            'una sigla en una descripción normal' => ['tv LG nuevo', 'Tv LG nuevo'],
            'con un número o un signo' => ['2 camisas; ¿frágil?', '2 camisas; ¿Frágil?'],
            'partes vacías' => ['ropa;  ; zapatos;', 'Ropa; Zapatos'],
            'vacía' => ['', ''],
        ];
    }

    #[DataProvider('descripciones')]
    public function test_la_descripcion(string $escrita, string $queda): void
    {
        $this->assertSame($queda, Mayusculas::descripcion($escrita));
    }

    public function test_sin_nada_queda_igual(): void
    {
        $this->assertNull(Mayusculas::nombre(null));
        $this->assertNull(Mayusculas::descripcion(null));
    }
}
