<?php

namespace Tests\Feature;

use App\Models\RespuestaRapida;
use App\Services\PaquetesSinRecoger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El horario de atención desde el 28 de noviembre (lo pidió Franz): de lunes a viernes de 9:00 a 19:00, los sábados de
 * 9:00 a 17:00 y los domingos de 9:00 a 14:00. Sale de config/encarbox.php y llega solo al sitio, a Google, a los
 * mensajes, al ticket y a la respuesta rápida del horario.
 */
class HorarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_horario_en_una_oracion_para_los_mensajes(): void
    {
        $this->assertSame(
            'de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a 17:00 y los domingos de 9:00 a 14:00',
            PaquetesSinRecoger::horario(),
        );
    }

    public function test_el_sitio_y_google_tienen_el_domingo(): void
    {
        $inicio = $this->get(route('inicio'))->assertOk();
        $inicio->assertSee('Lunes a viernes, de 9:00 a 19:00');
        $inicio->assertSeeInOrder(['Sábados, de 9:00 a 17:00', '·', 'Domingos, de 9:00 a 14:00']);

        // La ficha del negocio que lee Google: un tramo por día, también el domingo
        $this->assertMatchesRegularExpression('/"dayOfWeek":\["Sunday"\],"opens":"09:00","closes":"14:00"/', $inicio->getContent());

        $this->get(route('como-llegar'))->assertOk()->assertSee('Domingos, de 9:00 a 14:00');
    }

    public function test_en_el_ticket_entra_en_una_linea(): void
    {
        // La térmica tiene 48 letras por línea: más larga, la parte en cualquier letra
        $this->assertLessThanOrEqual(48, mb_strlen(config('encarbox.negocio.horario')));
        $this->assertStringContainsString('Dom 9-14', config('encarbox.negocio.horario'));
    }

    public function test_la_respuesta_rapida_del_horario_sigue_al_horario_de_ahora(): void
    {
        $respuesta = RespuestaRapida::where('titulo', 'Horario y dirección')->sole();

        $this->assertSame('Atendemos {horario}, en Calle Colombia #235, Cochabamba.', $respuesta->texto);
        $this->assertSame(
            'Atendemos de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a 17:00 y los domingos de 9:00 a 14:00, en Calle Colombia #235, Cochabamba.',
            $respuesta->para('María', null),
        );
    }
}
