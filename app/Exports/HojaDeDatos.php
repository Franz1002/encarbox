<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Una hoja donde lo escrito queda como texto y los números como números. Un nombre que empieza con «=» (lo escribe quien
 * registra o la propia vendedora) sería una fórmula al abrir el archivo: aquí es solo un nombre.
 */
class HojaDeDatos extends HojaTabla implements WithCustomValueBinder
{
    public function bindValue(Cell $cell, $value): bool
    {
        is_int($value) || is_float($value)
            ? $cell->setValueExplicit($value, DataType::TYPE_NUMERIC)
            : $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

        return true;
    }
}
