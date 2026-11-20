<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los mensajes de error de los formularios, en español (lo eligió Franz el 20 de noviembre: cortos y de tú, como el
 * resto del panel). Hasta entonces no había lang/es y salían en inglés («The field is required»).
 */
class MensajesEnEspanolTest extends TestCase
{
    use RefreshDatabase;

    private function error(array $datos, array $reglas, string $campo): string
    {
        return Validator::make($datos, $reglas, [], ['x' => $campo])->errors()->first();
    }

    public function test_los_mensajes_salen_en_espanol_con_el_nombre_del_campo(): void
    {
        $this->assertSame('es', app()->getLocale());

        $this->assertSame('Completa «celular del destinatario».', $this->error(['x' => ''], ['x' => 'required'], 'celular del destinatario'));
        $this->assertSame('«descripción» puede tener hasta 120 letras.', $this->error(['x' => str_repeat('a', 121)], ['x' => 'string|max:120'], 'descripción'));
        $this->assertSame('«tarifa» tiene que ser un número.', $this->error(['x' => 'tres'], ['x' => 'numeric'], 'tarifa'));
        $this->assertSame('«tarifa» tiene que ser 1 o más.', $this->error(['x' => 0], ['x' => 'numeric|min:1'], 'tarifa'));
        $this->assertSame('«correo» tiene que ser un correo válido.', $this->error(['x' => 'ana'], ['x' => 'email'], 'correo'));
        $this->assertSame('Elige una de las opciones de «problema».', $this->error(['x' => 'otro'], ['x' => 'in:danado,perdido'], 'problema'));
        $this->assertSame('«correo» ya está en uso.', $this->error(['x' => $this->usuario('admin')->email], ['x' => 'unique:users,email'], 'correo'));
    }

    public function test_no_falta_ninguna_regla_de_laravel(): void
    {
        // Las reglas que trae Laravel (también las que traiga al actualizarlo): cada una con su mensaje en español
        $ingles = Arr::dot(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php'));
        $espanol = Arr::dot(require lang_path('es/validation.php'));

        $reglas = fn (array $lineas): array => array_keys(array_filter($lineas, fn ($texto, string $clave): bool => ! str_starts_with($clave, 'custom.') && ! str_starts_with($clave, 'attributes'), ARRAY_FILTER_USE_BOTH));

        $this->assertSame([], array_values(array_diff($reglas($ingles), $reglas($espanol))), 'reglas sin mensaje en español');

        // Ninguna quedó en inglés, y todas nombran el campo como los demás textos del panel
        foreach (array_filter($espanol, 'is_string') as $clave => $texto) {
            if (str_contains($texto, ':attribute')) {
                $this->assertStringContainsString('«:attribute»', $texto, $clave);
            }

            $this->assertStringNotContainsString('The ', $texto, $clave);
        }
    }

    public function test_el_registro_avisa_en_espanol(): void
    {
        $this->actingAs($this->usuario('cajero'));

        // Sin el nombre del destinatario ni la descripción, que no tienen un texto propio en el formulario
        $pagina = Livewire::test(CreatePackage::class);
        $clave = array_key_first($pagina->get('data.paquetes'));

        $pagina
            ->fillForm([
                'remitente_nombre' => 'Tienda Sol',
                'remitente_telefono' => '70000099',
                'paquetes' => [$clave => [
                    'destinatario_nombre' => '',
                    'destinatario_telefono' => '71234567',
                    'descripcion' => '',
                    'ubicacion' => 'B4',
                ]],
            ])
            ->call('create')
            ->assertHasFormErrors(["paquetes.{$clave}.destinatario_nombre" => 'required', "paquetes.{$clave}.descripcion" => 'required'])
            // Filament pone la etiqueta del campo con minúscula al principio
            ->assertSee(['Completa «destinatario».', 'Completa «descripción».'])
            ->assertDontSee('field is required');
    }
}
