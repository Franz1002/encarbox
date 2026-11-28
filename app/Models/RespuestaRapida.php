<?php

namespace App\Models;

use App\Services\PaquetesSinRecoger;
use Illuminate\Database\Eloquent\Model;

/**
 * Una respuesta rápida de Conversaciones (28 de noviembre): un título corto y el texto, que al elegirla queda escrito
 * en el campo para revisarlo y enviarlo. {nombre} y {paquete} se cambian por los del cliente, y {horario} por el horario
 * de ahora («de lunes a viernes de 9:00 a 19:00, los sábados…»): si cambia el horario, la respuesta cambia sola. Las
 * crea y cambia un administrador (App\Filament\Resources\RespuestaRapidaResource).
 */
class RespuestaRapida extends Model
{
    protected $table = 'respuestas_rapidas';

    protected $fillable = ['titulo', 'texto', 'orden'];

    /** El texto con {nombre}, {paquete} y {horario} cambiados; lo que no se sabe queda sin la marca. */
    public function para(?string $nombre, ?string $paquete): string
    {
        $primerNombre = $nombre ? (string) (preg_split('/\s+/u', trim($nombre))[0] ?? '') : '';

        $texto = strtr($this->texto, [
            '{nombre}' => $primerNombre,
            '{paquete}' => (string) $paquete,
            '{horario}' => PaquetesSinRecoger::horario(),
        ]);

        // Sin el nombre: «Hola, . Su paquete…» queda «Hola. Su paquete…»; «¡Gracias por su pago, !» queda «…pago!»
        return trim((string) preg_replace(['/,\s*([.!?])/u', '/\s{2,}/u'], ['$1', ' '], $texto));
    }
}
