<?php

namespace App\Support;

use App\Models\Package;
use App\Models\Vendedor;
use App\Services\PlazoCustodia;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Illuminate\Support\Collection;

/**
 * «Avisar al remitente» (App\Services\PlazoCustodia, 27 de noviembre): la misma ventana en Paquetes (la fila de un
 * paquete que cumplió 30 días) y en Vendedores (la fila del vendedor que tiene alguno). Muestra el mensaje con todos
 * sus paquetes que cumplieron el plazo y falta avisar, «Escribirle por WhatsApp» (el WhatsApp de la oficina con el
 * mensaje ya escrito, gratis) y «Ya le escribí», que anota el aviso en esos paquetes. Como «Escribirle» de los 7 días.
 *
 * Los paquetes que se anotan son los que mostraba la ventana (van en un campo escondido) y que siguen sin aviso: si a
 * medianoche otro cumple el plazo con la ventana abierta, no se anota sin que el vendedor lo haya leído.
 */
final class AccionAvisoPlazo
{
    /** En la fila de un paquete de Paquetes. */
    public static function paraPaquete(): Tables\Actions\Action
    {
        return self::accion(
            fn (Package $record): ?string => $record->remitente_telefono,
            fn (Package $record): ?Vendedor => self::vendedorDe($record->remitente_telefono),
            fn (Package $record): string => (string) $record->remitente_nombre,
        )
            ->label('Avisar al remitente')
            // En la tarjeta del celular va a todo el ancho y en verde, como «Escribirle» (css/app-movil.css)
            ->extraAttributes(['class' => 'eb-accion-escribir'])
            // Con la ventana ya abierta sigue en pie aunque otra persona lo anote mientras tanto: así «Ya le escribí»
            // dice que no hacía falta, en vez de no hacer nada
            ->visible(fn (Package $record, $livewire): bool => PlazoCustodia::faltaAvisar($record)
                || (PlazoCustodia::cumplio($record)
                    && in_array('avisar_plazo', (array) $livewire->mountedTableActions, true)
                    && (string) $livewire->mountedTableActionRecord === (string) $record->getKey()));
    }

    /** En la fila de un vendedor de Vendedores (la consulta trae «por_avisar»). */
    public static function paraVendedor(): Tables\Actions\Action
    {
        return self::accion(
            fn (Vendedor $record): ?string => $record->telefono,
            fn (Vendedor $record): ?Vendedor => $record,
            fn (Vendedor $record): string => (string) $record->nombre,
        )
            ->label(fn (Vendedor $record): string => 'Avisar ' . PlazoCustodia::dias() . ' días (' . self::cuantos($record) . ')')
            ->visible(fn (Vendedor $record, $livewire): bool => self::cuantos($record) > 0
                || (in_array('avisar_plazo', (array) $livewire->mountedTableActions, true)
                    && (string) $livewire->mountedTableActionRecord === (string) $record->getKey()));
    }

    /**
     * @param  \Closure(mixed): ?string  $telefono  el celular del remitente
     * @param  \Closure(mixed): ?Vendedor  $vendedor  el vendedor anotado, para poner su enlace en el mensaje
     * @param  \Closure(mixed): string  $nombre  cómo se llama, para el título
     */
    private static function accion(\Closure $telefono, \Closure $vendedor, \Closure $nombre): Tables\Actions\Action
    {
        $paquetes = fn ($record): Collection => PlazoCustodia::delRemitente($telefono($record));
        $mensaje = fn ($record, Collection $lista): string => PlazoCustodia::mensaje($lista, $vendedor($record));

        return Tables\Actions\Action::make('avisar_plazo')
            ->icon('heroicon-m-chat-bubble-left-right')
            ->color('success')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading('Avisarle al remitente')
            ->modalDescription(fn ($record): string => 'Para ' . (trim($nombre($record)) ?: 'el remitente') . ', al '
                . Telefono::corto($telefono($record)) . '. Sus paquetes cumplieron ' . PlazoCustodia::dias() . ' días en la oficina.')
            // Los paquetes que se muestran: los que anota «Ya le escribí»
            ->fillForm(fn ($record): array => ['paquetes' => $paquetes($record)->modelKeys()])
            ->form([Forms\Components\Hidden::make('paquetes')])
            ->modalContent(function ($record) use ($paquetes, $mensaje, $telefono) {
                $lista = $paquetes($record);

                return view('filament.vendedores.aviso-plazo', [
                    'cuantos' => $lista->count(),
                    'mensaje' => $mensaje($record, $lista),
                    'dias' => PlazoCustodia::dias(),
                    'diasAbandono' => PlazoCustodia::diasAbandono(),
                    'sinWhatsapp' => PlazoCustodia::enlace($telefono($record), '') === null,
                ]);
            })
            ->modalWidth(MaxWidth::ExtraLarge)
            ->modalSubmitActionLabel('Ya le escribí')
            ->modalSubmitAction(fn (StaticAction $action): StaticAction => $action->color('primary'))
            // Primero WhatsApp y después «Ya le escribí», en el orden en que se usan. Si ya se le avisó, solo queda cerrar
            ->modalFooterActions(function (Tables\Actions\Action $action, $record) use ($paquetes, $mensaje, $telefono): array {
                $lista = $paquetes($record);

                if ($lista->isEmpty()) {
                    return [$action->getModalCancelAction()->label('Cerrar')];
                }

                $enlace = PlazoCustodia::enlace($telefono($record), $mensaje($record, $lista));

                return array_values(array_filter([
                    $enlace !== null
                        ? $action->makeModalAction('whatsapp')
                            ->label('Escribirle por WhatsApp')
                            ->icon('heroicon-m-chat-bubble-left-right')
                            ->color('success')
                            ->url($enlace, shouldOpenInNewTab: true)
                        : null,
                    $action->getModalSubmitAction(),
                    $action->getModalCancelAction(),
                ]));
            })
            ->action(function ($record, array $data) use ($paquetes): void {
                // Solo los que se mostraron y siguen sin aviso, de este remitente
                $mostrados = array_map('intval', (array) ($data['paquetes'] ?? []));
                $ids = array_values(array_intersect($mostrados, $paquetes($record)->modelKeys()));
                $anotados = PlazoCustodia::anotar($ids, auth()->user());

                if ($anotados === 0) {
                    Notification::make()
                        ->title('No hizo falta anotarlo')
                        ->body('Ya se le había avisado, o esos paquetes ya no esperan en la oficina.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($anotados === 1 ? 'Anotado: le avisaste de 1 paquete' : "Anotado: le avisaste de {$anotados} paquetes")
                    ->body('Desde el ' . PlazoCustodia::fecha(today()->addDays(PlazoCustodia::diasAbandono()))
                        . ' se ' . ($anotados === 1 ? 'puede' : 'pueden') . ' dar por ' . ($anotados === 1 ? 'abandonado' : 'abandonados') . ', si nadie los recoge.')
                    ->success()
                    ->send();
            });
    }

    /** Cuántos falta avisarle: la lista de Vendedores ya los trae contados («por_avisar»); si no, se cuentan. */
    private static function cuantos(Vendedor $vendedor): int
    {
        return array_key_exists('por_avisar', $vendedor->getAttributes())
            ? (int) $vendedor->por_avisar
            : PlazoCustodia::porAvisar(Package::query())->where('remitente_telefono', $vendedor->telefono)->count();
    }

    private static function vendedorDe(?string $telefono): ?Vendedor
    {
        $telefono = Telefono::normalizar($telefono);

        return $telefono !== null ? Vendedor::query()->where('telefono', $telefono)->first() : null;
    }
}
