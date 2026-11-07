<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Movimiento;
use App\Models\Package;
use App\Services\TicketTermico;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreatePackage extends CreateRecord
{
    protected static string $resource = PackageResource::class;

    /**
     * Crea un registro por cada paquete de la lista. Todos comparten el mismo
     * número de recibo (lote) y cada uno tiene su propio código y su movimiento de caja.
     */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $comunes = [
                'remitente_nombre' => $data['remitente_nombre'],
                'remitente_telefono' => $data['remitente_telefono'],
                'remitente_confirmo_whatsapp' => $data['remitente_confirmo_whatsapp'] ?? false,
                'metodo_pago' => $data['metodo_pago'] ?? 'efectivo',
                'registrado_por' => auth()->id(),
            ];

            $primero = null;

            foreach ($data['paquetes'] as $datosPaquete) {
                $paquete = Package::create(array_merge(
                    $comunes,
                    $datosPaquete,
                    ['lote' => $primero?->lote]
                ));

                if (! $primero) {
                    $paquete->update([
                        'lote' => 'R-' . str_pad((string) $paquete->id, 5, '0', STR_PAD_LEFT),
                    ]);
                    $primero = $paquete;
                }

                // Libro de caja: el cobro al registrar
                if ((float) $paquete->costo_almacenaje > 0) {
                    Movimiento::create([
                        'tipo' => 'registro',
                        'package_id' => $paquete->id,
                        'codigo' => $paquete->codigo,
                        'lote' => $paquete->lote,
                        'monto' => $paquete->costo_almacenaje,
                        'metodo' => $paquete->metodo_pago,
                        'concepto' => 'Costo de almacenaje (primeros ' . config('encarbox.periodo_dias') . ' días)',
                    ]);
                }
            }

            return $primero;
        });
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        $total = Package::where('lote', $this->record->lote)->count();

        return $total > 1
            ? "Recibo {$this->record->lote} registrado: {$total} paquetes"
            : "Paquete registrado. Código: {$this->record->codigo}";
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function afterCreate(): void
    {
        $this->imprimirTickets();
        $this->enviarWhatsapp();
    }

    /**
     * Imprime el ticket del remitente y los talones. Si falla, el registro
     * ya quedó guardado: solo se avisa para reimprimir desde la lista.
     */
    private function imprimirTickets(): void
    {
        if (! config('encarbox.imprimir_al_registrar')) {
            return;
        }

        try {
            TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($this->record));
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('El paquete se registró, pero no se pudo imprimir')
                ->body('Revisa que la impresora esté encendida y con papel, y usa "Reimprimir" en la lista.')
                ->danger()
                ->persistent()
                ->send();
        }
    }

    private function enviarWhatsapp(): void
    {
        if (! config('encarbox.whatsapp_enabled')) {
            return;
        }

        $enviado = $this->record->enviarConfirmacionARemitenteSiAplica();

        if ($enviado) {
            Notification::make()
                ->title('Comprobante enviado al remitente por WhatsApp')
                ->success()
                ->send();
        } elseif ($this->record->remitente_confirmo_whatsapp) {
            Notification::make()
                ->title('El paquete se registró, pero el WhatsApp no pudo enviarse')
                ->body('Verifica el número o reenvía manualmente desde el listado.')
                ->warning()
                ->persistent()
                ->send();
        }
    }
}