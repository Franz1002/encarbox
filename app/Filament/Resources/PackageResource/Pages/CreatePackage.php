<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\AvisoDestinatario;
use App\Services\Casilleros;
use App\Services\ComprobanteRemitente;
use App\Services\TicketTermico;
use App\Support\CasillerosDelRegistro;
use App\Support\OpcionesRegistro;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Jobs\EnviarComprobanteRemitente;

class CreatePackage extends CreateRecord
{
    protected static string $resource = PackageResource::class;

    /**
     * Lo que se eligió en "Comprobante del remitente". Una casilla que no estaba a la vista queda
     * como siempre fue: el ticket se imprime y el WhatsApp no sale.
     */
    private bool $imprimirComprobante = true;

    private bool $comprobantePorWhatsapp = false;

    /**
     * Crea un registro por cada paquete de la lista. Todos comparten el mismo
     * número de recibo (lote) y cada uno tiene su propio código.
     * Al registrar no se cobra nada: el almacenaje lo paga el destinatario al retirar.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $this->imprimirComprobante = (bool) ($data['imprimir_comprobante'] ?? true);
        $this->comprobantePorWhatsapp = (bool) ($data['comprobante_whatsapp'] ?? false);

        // Se recuerda para el próximo registro de esta persona (solo las casillas que vio)
        OpcionesRegistro::recordar(auth()->user(), array_filter([
            'imprimir' => $data['imprimir_comprobante'] ?? null,
            'whatsapp' => $data['comprobante_whatsapp'] ?? null,
        ], fn ($valor): bool => $valor !== null));

        // Con el casillero automático (App\Services\Casilleros), el reparto final se hace en fila, con cómo está el mueble
        // en ese momento: si dos personas registran a la vez, nadie se lleva el mismo último lugar. También si alguien
        // apagó el automático mientras se registraba: un paquete en "Automático" no puede guardarse como "AUTO"
        $automatico = collect($data['paquetes'])->contains(fn (array $p): bool => ($p['ubicacion'] ?? null) === Casilleros::AUTOMATICO);

        if (Casilleros::armados() && ($automatico || Casilleros::config()['encendido'])) {
            $this->repartido = true;

            return Casilleros::enFila(function () use ($data): Model {
                $casilleros = CasillerosDelRegistro::asignar($this);
                // Lo que se le mostró a cada paquete, en el orden del formulario
                $vistos = array_map(
                    fn ($uuid): ?string => $this->casillerosVistos[$uuid] ?? null,
                    array_keys((array) ($this->data['paquetes'] ?? [])),
                );
                $this->cambiosDeCasillero = array_values(array_filter(array_map(
                    fn (?string $antes, ?string $ahora): ?array => $antes !== null && $antes !== $ahora ? [$antes, $ahora] : null,
                    $vistos,
                    $casilleros,
                )));

                return $this->crearRecibo($data, $casilleros);
            });
        }

        // Con el mueble armado pero el automático apagado, lo escrito se guarda bien escrito ("b-12" → B12): si no,
        // no contaría en su casillero
        $casilleros = Casilleros::armados()
            ? array_map(fn (array $p): ?string => Casilleros::normalizar($p['ubicacion'] ?? null), $data['paquetes'])
            : [];

        return $this->crearRecibo($data, $casilleros);
    }

    /**
     * Crea los paquetes del recibo, en una transacción: todos con el mismo número de recibo (el del primero) y cada uno
     * con su casillero, si viene en $casilleros (en el orden del formulario).
     *
     * @param  array<int, ?string>  $casilleros
     */
    private function crearRecibo(array $data, array $casilleros): Model
    {
        return DB::transaction(function () use ($data, $casilleros) {
            $comunes = [
                'remitente_nombre' => $data['remitente_nombre'],
                'remitente_telefono' => $data['remitente_telefono'],
                'remitente_confirmo_whatsapp' => $data['remitente_confirmo_whatsapp'] ?? false,
                'registrado_por' => auth()->id(),
            ];

            $primero = null;

            foreach (array_values($data['paquetes']) as $orden => $datosPaquete) {
                if (($casilleros[$orden] ?? null) !== null) {
                    $datosPaquete['ubicacion'] = $casilleros[$orden];
                }

                $paquete = Package::create(array_merge(
                    $comunes,
                    $datosPaquete,
                    ['lote' => $primero?->lote]
                ));

                if (!$primero) {
                    $paquete->update([
                        'lote' => 'R-' . str_pad((string) $paquete->id, 5, '0', STR_PAD_LEFT),
                    ]);
                    $primero = $paquete;
                }
            }

            return $primero;
        });
    }

    /**
     * Lo que cambió entre lo que se vio en la pantalla y el reparto final (otro registro se adelantó): [antes, ahora],
     * por paquete, para avisarlo.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private array $cambiosDeCasillero = [];

    /** ¿Este registro repartió los casilleros? Entonces el aviso dice dónde guardar cada paquete. */
    private bool $repartido = false;

    /**
     * El casillero que la pantalla le mostró a cada paquete (por su clave del Repeater) en el último pedido: al guardar
     * se compara con el reparto final, para avisar si otro registro se adelantó. Solo sirve para ese aviso.
     *
     * @var array<string, ?string>
     */
    public array $casillerosVistos = [];

    /** Al terminar cada pedido, lo que se le muestra a cada paquete (mira $casillerosVistos). */
    public function dehydrate(): void
    {
        if (! Casilleros::activos() || ! is_array($this->data['paquetes'] ?? null)) {
            $this->casillerosVistos = [];

            return;
        }

        $this->casillerosVistos = array_map(
            fn (array $reparto): ?string => $reparto['codigo'],
            CasillerosDelRegistro::reparto($this)['reparto'],
        );
    }

    /**
     * "Deshacer" del aviso de "Está lleno" (PackageResource::avisarLleno): el casillero vuelve a tener lugar. Es lo
     * mismo que "Tiene lugar" en la pantalla Casilleros, con el mismo permiso.
     */
    #[On('casillero-deshacer')]
    public function deshacerCasilleroLleno(string $codigo): void
    {
        if (! Permisos::puede(Permisos::CASILLEROS)) {
            return;
        }

        $codigo = (string) Casilleros::normalizar($codigo);

        if (Casilleros::tieneLugar($codigo)) {
            CasillerosDelRegistro::olvidar($this);

            Notification::make()->title("{$codigo} vuelve a tener lugar")->success()->send();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        $total = Package::where('lote', $this->record->lote)->count();

        return $total > 1
            ? "Recibo {$this->record->lote} registrado: {$total} paquetes"
            : "Paquete registrado. Código: {$this->record->codigo}";
    }

    /**
     * Con el casillero automático, el aviso dice además dónde guardar cada paquete ("Guárdalos: B4 → María · C8 → Juan
     * y Pedro") y se queda más tiempo. Si el reparto final cambió lo que se veía (otro registro se adelantó), lo dice.
     */
    protected function getCreatedNotification(): ?Notification
    {
        $aviso = parent::getCreatedNotification();

        if ($aviso === null || ! $this->repartido) {
            return $aviso;
        }

        $paquetes = Package::query()->where('lote', $this->record->lote)->orderBy('id')->get(['destinatario_nombre', 'ubicacion']);
        $texto = Casilleros::dondeGuardarlos($paquetes->map(fn (Package $p): array => [
            'codigo' => $p->ubicacion,
            'nombre' => (string) $p->destinatario_nombre,
        ])->all());

        $texto .= '.';

        foreach ($this->cambiosDeCasillero as [$antes, $ahora]) {
            $texto .= " Ojo: {$antes} se llenó mientras registrabas, por eso va a {$ahora}.";
        }

        return $aviso->body($texto)->duration(20000);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function afterCreate(): void
    {
        $this->anotarVendedor();
        $this->imprimirTickets();
        $this->enviarWhatsapp();
        // El remitente está en el mostrador: su comprobante entra a la cola antes que los avisos
        $this->enviarComprobanteAlRemitente();
        $this->avisarDestinatarios();
    }

    /**
     * El remitente queda en Vendedores, con su enlace privado (App\Services\EnlaceVendedor). Nunca frena el
     * registro: si falla, se anota igual al imprimir su comprobante.
     */
    private function anotarVendedor(): void
    {
        try {
            Vendedor::delPaquete($this->record);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Imprime los talones y, si se eligió, el ticket del remitente. Si falla, el registro
     * ya quedó guardado: solo se avisa para reimprimir desde la lista.
     */
    private function imprimirTickets(): void
    {
        if (!config('encarbox.imprimir_al_registrar')) {
            return;
        }

        try {
            TicketTermico::imprimir(
                TicketTermico::paquetesDelRecibo($this->record),
                conRecibo: $this->imprimirComprobante,
            );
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
        if (!config('encarbox.whatsapp_enabled')) {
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

    /**
     * API oficial (V2): deja en cola el comprobante del remitente, si se marcó en el registro
     * (cada envío se paga, y en el mostrador el remitente ya se lleva el ticket impreso). Es uno por
     * recibo, con el PDF de todos sus paquetes. El interruptor WHATSAPP_COMPROBANTE_REMITENTE es el
     * permiso general: su plantilla se aprueba aparte en Meta.
     */
    private function enviarComprobanteAlRemitente(): void
    {
        if (! $this->comprobantePorWhatsapp || ! PackageResource::comprobantePorWhatsappDisponible()) {
            return;
        }

        if (blank($this->record->remitente_telefono)) {
            return;
        }

        // Queda anotado que se pidió: si no llega, el panel lo avisa
        ComprobanteRemitente::pedir($this->record);

        EnviarComprobanteRemitente::dispatch($this->record->id);
    }

    /**
     * API oficial (V2): deja en cola un aviso por cada paquete del recibo.
     * Se envía en segundo plano, así el registro y la impresión no esperan.
     */
    private function avisarDestinatarios(): void
    {
        if (!config('encarbox.whatsapp_api_enabled')) {
            return;
        }

        // Queda anotado que se pidió avisarle: si el aviso no llega, el panel lo muestra arriba
        Package::where('lote', $this->record->lote)
            ->whereNotNull('destinatario_telefono')
            ->get()
            ->each(function (Package $paquete): void {
                AvisoDestinatario::pedir($paquete);
                EnviarAvisoWhatsapp::dispatch($paquete->id);
            });
    }
}