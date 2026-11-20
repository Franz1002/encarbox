<?php

namespace Tests\Unit;

use App\Support\NombreYApellido;
use PHPUnit\Framework\TestCase;

/**
 * El primer nombre y el primer apellido, para la lista del recibo de 4 o más paquetes (lo pidió Franz el 20 de
 * noviembre, con sus ejemplos: «juan rodriguez perez» → «juan rodriguez», «juan daniel colque ledezma» → «juan colque»).
 */
class NombreYApellidoTest extends TestCase
{
    public function test_los_ejemplos_de_franz(): void
    {
        $this->assertSame('Juan Rodríguez', NombreYApellido::de('Juan Rodríguez Pérez'));
        $this->assertSame('Juan Colque', NombreYApellido::de('Juan Daniel Colque Ledezma'));
    }

    public function test_con_dos_partes_o_menos_va_como_esta(): void
    {
        $this->assertSame('Juan Rojas', NombreYApellido::de('Juan Rojas'));
        $this->assertSame('Juan', NombreYApellido::de('  Juan '));
        $this->assertSame('', NombreYApellido::de(''));
        $this->assertSame('', NombreYApellido::de(null));
    }

    public function test_de_del_y_los_van_con_la_palabra_que_sigue(): void
    {
        // El primer apellido es la penúltima parte, también si es compuesto o el nombre lo es
        $this->assertSame('María Gutiérrez', NombreYApellido::de('María de los Ángeles Gutiérrez Mamani'));
        $this->assertSame('José de la Cruz', NombreYApellido::de('José Luis de la Cruz Mamani'));
        $this->assertSame('María Mamani', NombreYApellido::de('María Mamani de Quispe'));
        $this->assertSame('MARÍA QUISPE', NombreYApellido::de('MARÍA DEL CARMEN QUISPE MAMANI'));
        // Más espacios de la cuenta no cambian nada; una «de» suelta al final va con lo anterior
        $this->assertSame('Ana Pérez', NombreYApellido::de('Ana   María  Pérez   Rojas'));
        $this->assertSame('Juan Pérez de', NombreYApellido::de('Juan Pérez de'));
    }
}
