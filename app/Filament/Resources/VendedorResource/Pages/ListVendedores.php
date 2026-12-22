<?php

namespace App\Filament\Resources\VendedorResource\Pages;

use App\Filament\Resources\VendedorResource;
use App\Models\Bitacora;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListVendedores extends ListRecords
{
    protected static string $resource = VendedorResource::class;

    public function getSubheading(): ?string
    {
        return 'Cada remitente, por su celular, con su enlace privado: ahí ve cómo van sus paquetes de los últimos '
            . EnlaceVendedor::DIAS . ' días, sin montos ni celulares, y su resumen por mes. Se anotan solos al registrar sus paquetes, o con «Nuevo vendedor».';
    }

    protected function getHeaderActions(): array
    {
        return [
            // En blanco, para llevarla a los recojos y hacer firmar el total (HojaRecojoController, 22 de diciembre)
            Actions\Action::make('hoja_recojo')
                ->label('Hoja de recojo')
                ->icon('heroicon-o-clipboard-document-check')
                ->color('gray')
                ->tooltip('En blanco, en carta acostada: el original para la oficina y la copia para quien entrega. Cuántas, en «Copias» al imprimir.')
                ->visible(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                ->url(route('filament.admin.vendedores.hoja-recojo'), shouldOpenInNewTab: true),

            // Un vendedor que todavía no trajo nada (27 de noviembre, a pedido de Franz): así tiene su enlace antes, para
            // anotar sus pedidos. Solo los que el personal conoce; los del sitio llegan como Solicitudes
            Actions\Action::make('nuevo')
                ->label('Nuevo vendedor')
                ->icon('heroicon-o-plus')
                ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
                ->modalHeading('Nuevo vendedor')
                ->modalDescription('Con su nombre y su celular de WhatsApp. Después envíale su enlace con «Enviar enlace».')
                ->modalWidth('md')
                ->form([
                    Forms\Components\TextInput::make('nombre')
                        ->label('Nombre o tienda')
                        ->placeholder('Por ejemplo: Tienda Sol')
                        ->required()
                        ->maxLength(120)
                        ->validationMessages(['required' => 'Escribe su nombre o el de su tienda.', 'max' => 'Puede tener hasta 120 letras.']),
                    Telefono::conPais(Forms\Components\TextInput::make('telefono'))
                        ->label('Celular de WhatsApp')
                        ->placeholder('71234567')
                        ->required()
                        ->rule(fn (): \Closure => function (string $atributo, mixed $valor, \Closure $falla): void {
                            $telefono = Telefono::normalizar((string) $valor);

                            if ($telefono === null) {
                                $falla('Escribe un celular válido: en Bolivia, 8 dígitos (71234567). De otro país, elige el país a la izquierda.');

                                return;
                            }

                            if (($ya = Vendedor::query()->where('telefono', $telefono)->first()) !== null) {
                                $falla('Ese celular ya es de ' . $ya->nombre . '.');
                            }
                        })
                        ->validationMessages(['required' => 'Escribe su celular de WhatsApp.']),
                ])
                ->modalSubmitActionLabel('Anotar vendedor')
                ->action(function (array $data): void {
                    $vendedor = Vendedor::create([
                        'telefono' => Telefono::normalizar((string) $data['telefono']),
                        'nombre' => trim((string) $data['nombre']),
                    ]);

                    Bitacora::anotar('vendedores', 'Anotó al vendedor ' . $vendedor->nombre, $vendedor, [
                        Bitacora::dato('Celular', Telefono::corto($vendedor->telefono)),
                    ]);

                    Notification::make()
                        ->title('Vendedor anotado')
                        ->body('Ya tiene su enlace: envíaselo con «Enviar enlace», en su fila.')
                        ->success()
                        ->send();

                    // Que quede a la vista, arriba de la lista
                    $this->tableSearch = Telefono::corto($vendedor->telefono);
                }),

            // La imagen «Compra segura con Encarbox» de Encarbox, sin vendedor, para los estados de la oficina
            // (2 de diciembre). La de cada vendedor está en los tres puntos de su fila
            Actions\Action::make('compra_segura')
                ->label('Imagen para estados')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('«Compra segura con Encarbox», sin vendedor, para los estados de WhatsApp. La de cada vendedor está en los tres puntos de su fila.')
                ->url(route('filament.admin.vendedores.compra-segura')),
        ];
    }
}
