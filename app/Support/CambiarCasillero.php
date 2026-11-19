<?php

namespace App\Support;

use App\Models\Casillero;
use App\Models\Package;
use App\Services\Casilleros;
use App\Services\TicketTermico;
use Filament\Forms;
use Filament\Notifications\Notification;
use InvalidArgumentException;

/**
 * "Cambiar casillero" (App\Services\Casilleros::cambiar): pasa un paquete que espera a otro casillero, con la casilla
 * "B4 está lleno" para marcar de paso el de antes y "Reimprimir su talón", que viene marcada porque el talón dice el
 * casillero. La usan la lista de Paquetes (los tres puntos) y la pantalla Casilleros: los campos y lo que hace al
 * guardar están aquí una sola vez.
 */
final class CambiarCasillero
{
    /**
     * ¿Se le puede cambiar el casillero? Mientras espera (también en ruta: es adonde vuelve si el cliente no estaba),
     * con el mueble armado, y para administradores y caja.
     */
    public static function puede(Package $paquete, ?bool $armados = null): bool
    {
        return $paquete->estado === 'pendiente' && Permisos::puede(Permisos::CASILLEROS) && ($armados ?? Casilleros::armados());
    }

    /** Los campos de la ventana: dónde está, adónde pasa (propone uno), "B4 está lleno" y "Reimprimir su talón". */
    public static function campos(Package $paquete): array
    {
        $estado = Casilleros::estado()['casilleros'];
        $actual = Casilleros::normalizar($paquete->ubicacion);
        $esCasillero = ($estado[$actual]['tipo'] ?? null) === Casillero::CASILLERO;

        // Lo que queda en cada casillero sin este paquete, que se va
        $usados = array_map(fn (array $c): int => (int) $c['usados'], $estado);

        if ($esCasillero) {
            $lugares = Casilleros::lugaresDe($paquete);
            $usados[$actual] -= $lugares === Casilleros::TODO ? (int) $estado[$actual]['capacidad'] : $lugares;
        }

        $opciones = Casilleros::opciones($estado, $usados, null);
        unset($opciones[Casilleros::AUTOMATICO], $opciones[(string) $actual]);

        return [
            Forms\Components\Placeholder::make('ahora')
                ->label('Está en')
                ->content(match (true) {
                    $actual === null => 'Sin casillero',
                    isset($estado[$actual]) => $actual,
                    default => $paquete->ubicacion . ' (no es un casillero del mueble)',
                }),

            Forms\Components\Select::make('casillero')
                ->label('Pasar a')
                ->options($opciones)
                ->default(self::sugerido($paquete, $estado))
                ->selectablePlaceholder(false)
                ->required()
                ->rule(fn (): \Closure => function (string $attribute, mixed $valor, \Closure $fail) use ($actual): void {
                    if (! CasillerosDelRegistro::valido($valor) || $valor === Casilleros::AUTOMATICO || Casilleros::normalizar($valor) === $actual) {
                        $fail('Elige otro casillero de la lista.');
                    }
                })
                ->validationMessages(['required' => 'Elige otro casillero de la lista.']),

            Forms\Components\Checkbox::make('anterior_lleno')
                ->label("{$actual} está lleno")
                ->helperText('Queda marcado lleno: el registro no lo ofrece hasta que salga un paquete de ahí.')
                ->visible($esCasillero),

            Forms\Components\Checkbox::make('reimprimir')
                ->label('Reimprimir su talón')
                ->helperText('El talón dice el casillero: pega el nuevo encima del viejo.')
                ->default(true),
        ];
    }

    /**
     * El casillero que propone: el que le tocaría si se registrara ahora (junto a otro suyo, o el primero con lugar),
     * sin contar el de ahora.
     */
    public static function sugerido(Package $paquete, array $estado): ?string
    {
        $actual = Casilleros::normalizar($paquete->ubicacion);

        if (isset($estado[$actual])) {
            $estado[$actual]['marcado'] = true;
        }

        $reparto = Casilleros::repartir(
            [['telefono' => $paquete->destinatario_telefono, 'lugares' => Casilleros::lugaresDe($paquete), 'elegido' => null]],
            $estado,
            Casilleros::delDestinatario([$paquete->destinatario_telefono], $estado),
        );

        return $reparto[0]['codigo'];
    }

    /** Lo que hace "Guardar". False si no se pudo: el aviso dice por qué y la ventana queda abierta. */
    public static function guardar(Package $paquete, array $datos): bool
    {
        abort_unless(self::puede($paquete), 403);

        try {
            $cambio = Casilleros::cambiar($paquete, (string) ($datos['casillero'] ?? ''), (bool) ($datos['anterior_lleno'] ?? false));
        } catch (InvalidArgumentException $e) {
            Notification::make()->title('No se pudo cambiar el casillero')->body($e->getMessage())->warning()->send();

            return false;
        }

        $nuevo = $cambio['despues'];
        $texto = "Corrige el casillero en su talón: ahora es {$nuevo}.";

        if ($datos['reimprimir'] ?? false) {
            try {
                TicketTermico::imprimir(collect([$paquete->fresh()]), conTalones: true, conRecibo: false);
                // Si el talón de antes todavía no había salido de la cola de la oficina, salen los dos
                $texto = "Su talón nuevo va a la impresora: pégalo encima del viejo. Vale el que dice {$nuevo}.";
            } catch (\Throwable $e) {
                report($e);
                $texto = "No se pudo imprimir el talón nuevo: usa «Reimprimir» o corrige el casillero en su talón ({$nuevo}).";
            }
        }

        Notification::make()
            ->title("{$paquete->codigo} pasó a {$nuevo}")
            ->body($texto)
            ->success()
            ->send();

        return true;
    }
}
