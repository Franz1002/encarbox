<?php

namespace App\Filament\Pages;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Services\WhatsApp\ProcesadorWebhook;
use App\Support\Demo;
use App\Support\EstadoDomicilio;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Str;

/**
 * La demo (App\Support\Demo): hacer de cliente. Elige un paquete y toca lo que tocaría el destinatario en su
 * WhatsApp: los botones del aviso, mandar su ubicación, su referencia o la foto del comprobante, o escribir. Cada cosa
 * llega al sistema como llegaría de Meta (ProcesadorWebhook), así se ve en el panel lo mismo que con un cliente de
 * verdad: el mapa, la campana, Conversaciones, y lo que el sistema le responde.
 *
 * Solo existe con la demo encendida, para administradores y caja (los que atienden a los clientes).
 */
class SimularCliente extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $navigationGroup = 'WhatsApp';

    protected static ?string $navigationLabel = 'Simular cliente';

    protected static ?string $title = 'Hacer de cliente (demo)';

    protected static ?string $slug = 'demo/simular-cliente';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.pages.simular-cliente';

    /** Lugares de Cochabamba para la ubicación que "manda" el cliente: [barrio, latitud, longitud, referencia]. */
    public const LUGARES = [
        ['Recoleta', -17.37558, -66.15243, 'Casa de rejas verdes, al lado de la tienda.'],
        ['Queru Queru', -17.37015, -66.15343, 'Edificio de 4 pisos, departamento 2B.'],
        ['Cala Cala', -17.36898, -66.16373, 'Portón café, timbre de abajo.'],
        ['Tupuraya', -17.37292, -66.14053, 'Frente a la tienda de barrio.'],
        ['Sarco', -17.37881, -66.18164, 'Casa amarilla de dos pisos.'],
        ['Hipódromo', -17.39764, -66.18364, 'A media cuadra de la cancha.'],
        ['Aranjuez', -17.37093, -66.14706, 'Puerta de vidrio, preguntar por la señora.'],
        ['Temporal', -17.35841, -66.16207, 'Al lado de la farmacia.'],
        ['Cerro Verde', -17.41605, -66.14463, 'Casa con jardín, tocar fuerte.'],
        ['Pacata', -17.3718, -66.12516, 'Edificio blanco, piso 3.'],
    ];

    /** El paquete elegido (su número interno). */
    public ?int $paquete = null;

    public string $referencia = 'Casa de rejas verdes, al lado de la tienda.';

    public string $mensaje = 'Hola, ¿a qué hora atienden el sábado?';

    public static function canAccess(): bool
    {
        return Demo::activo() && Permisos::puede(Permisos::COBRAR);
    }

    public function mount(): void
    {
        $this->paquete = $this->paquetes()->keys()->first();
    }

    protected function getViewData(): array
    {
        return ['paquetes' => $this->paquetes(), 'elegido' => $this->elegido()];
    }

    /** Los paquetes que esperan, los más nuevos primero: número interno => cómo se ve en la lista. */
    protected function paquetes(): \Illuminate\Support\Collection
    {
        return Package::query()
            ->where('estado', 'pendiente')
            ->whereNotNull('destinatario_telefono')
            ->latest('id')
            ->limit(60)
            ->get()
            ->mapWithKeys(fn (Package $p): array => [$p->id => $p->codigo . ' · ' . $p->destinatario_nombre . ' · ' . $this->comoEsta($p)]);
    }

    /** El paquete elegido, como está ahora, con qué le tocaría hacer al cliente. */
    protected function elegido(): ?array
    {
        $p = $this->paquete ? Package::query()->find($this->paquete) : null;

        if ($p === null) {
            return null;
        }

        return [
            'codigo' => $p->codigo,
            'nombre' => $p->destinatario_nombre,
            'celular' => Telefono::corto($p->destinatario_telefono),
            'telefono' => WhatsappBaja::normalizar($p->destinatario_telefono),
            'estado' => $this->comoEsta($p),
            'siguiente' => $this->siguiente($p),
        ];
    }

    /** Tocar un botón del aviso (OFICINA, DOMICILIO) o de una pregunta del sistema (RECOJO, LLEVAR, MISMA, OTRA). */
    public function tocar(string $boton): void
    {
        $textos = [
            'DOMICILIO' => 'Quiero domicilio',
            'OFICINA' => 'Retiro en oficina',
            'RECOJO' => 'Sí, lo recojo',
            'LLEVAR' => 'No, tráiganmelo',
            'MISMA' => 'Sí, ahí mismo',
            'OTRA' => 'Otra dirección',
        ];

        abort_unless(isset($textos[$boton]), 404);

        $p = $this->paqueteElegido();

        if ($p === null) {
            return;
        }

        $id = $boton . ':' . $p->id;

        // Los del aviso son botones de la plantilla; los otros, de un mensaje del sistema
        $mensaje = in_array($boton, ['RECOJO', 'LLEVAR', 'MISMA', 'OTRA'], true)
            ? ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $textos[$boton]]]]
            : ['type' => 'button', 'button' => ['payload' => $id, 'text' => $textos[$boton]]];

        $this->llega($p, $mensaje, 'tocó «' . $textos[$boton] . '»');
    }

    /** Manda su ubicación: un lugar de Cochabamba al azar, con su referencia lista para el paso siguiente. */
    public function ubicacion(): void
    {
        $p = $this->paqueteElegido();

        if ($p === null) {
            return;
        }

        [$barrio, $lat, $lng, $referencia] = self::LUGARES[array_rand(self::LUGARES)];
        $this->referencia = $barrio . ': ' . $referencia;

        $this->llega($p, ['type' => 'location', 'location' => ['latitude' => $lat, 'longitude' => $lng]], 'mandó su ubicación (' . $barrio . ')');
    }

    public function escribirReferencia(): void
    {
        $this->escribir(trim($this->referencia), 'escribió su referencia');
    }

    public function escribirMensaje(): void
    {
        $this->escribir(trim($this->mensaje), 'escribió un mensaje');
    }

    /** Manda la foto del comprobante (una imagen de ejemplo que dice que es de la demo: Demo::comprobanteDeEjemplo). */
    public function comprobante(): void
    {
        $p = $this->paqueteElegido();

        if ($p === null) {
            return;
        }

        $this->llega($p, ['type' => 'image', 'image' => ['id' => 'demo-comprobante-' . Str::lower(Str::random(10)), 'mime_type' => 'image/png']], 'mandó la foto de su comprobante');
    }

    private function escribir(string $texto, string $que): void
    {
        $p = $this->paqueteElegido();

        if ($p === null) {
            return;
        }

        if ($texto === '') {
            Notification::make()->title('Escribe algo primero.')->warning()->send();

            return;
        }

        $this->llega($p, ['type' => 'text', 'text' => ['body' => mb_substr($texto, 0, 500)]], $que);
    }

    /** Lo que hace el cliente llega al sistema como llegaría de Meta, por el mismo camino que el webhook. */
    private function llega(Package $p, array $mensaje, string $que): void
    {
        $telefono = WhatsappBaja::normalizar($p->destinatario_telefono);

        app(ProcesadorWebhook::class)->procesar(['entry' => [['changes' => [[
            'field' => 'messages',
            'value' => ['messages' => [$mensaje + [
                'id' => 'wamid.demo.entra.' . Str::lower(Str::random(20)),
                'from' => $telefono,
                'timestamp' => (string) now()->getTimestamp(),
            ]]],
        ]]]]]);

        Notification::make()
            ->title('El cliente ' . $que)
            ->body(e($p->codigo . ' · ' . $p->destinatario_nombre))
            ->icon('heroicon-o-device-phone-mobile')
            ->success()
            ->duration(6000)
            ->send();
    }

    private function paqueteElegido(): ?Package
    {
        abort_unless(static::canAccess(), 403);

        $p = $this->paquete ? Package::query()->where('estado', 'pendiente')->find($this->paquete) : null;

        if ($p === null || blank($p->destinatario_telefono)) {
            Notification::make()->title('Elige un paquete que espera en la oficina.')->warning()->send();

            return null;
        }

        return $p;
    }

    /** Cómo está el paquete, en palabras del personal. */
    private function comoEsta(Package $p): string
    {
        return match ((string) $p->domicilio_estado) {
            'esperando_ubicacion' => 'Pidió domicilio: falta su ubicación',
            'esperando_referencia' => 'Pidió domicilio: falta su referencia',
            '' => 'En la oficina',
            default => $p->domicilio ? 'Domicilio: ' . EstadoDomicilio::ESTADOS[EstadoDomicilio::enMapa($p)][0] : 'En la oficina',
        };
    }

    /** Qué le toca hacer al cliente ahora, para seguir el recorrido de la entrega a domicilio. */
    private function siguiente(Package $p): string
    {
        return match (true) {
            ! $p->domicilio && blank($p->domicilio_estado) => 'Toca «Quiero domicilio» para pedir la entrega, o «Retiro en oficina».',
            $p->domicilio_estado === 'esperando_ubicacion' => 'Manda su ubicación.',
            $p->domicilio_estado === 'esperando_referencia' => 'Escribe su referencia (cómo encontrar la casa).',
            $p->domicilio_estado === 'solicitado' => 'Ahora le toca al personal: «Cobrar» en el Mapa de domicilios. El cobro le llega por WhatsApp.',
            EstadoDomicilio::enMapa($p) === EstadoDomicilio::POR_CONFIRMAR => 'Ahora le toca al personal: mirar el comprobante y «Confirmar pago» en el Mapa de domicilios.',
            in_array($p->domicilio_estado, ['esperando_pago', 'vencido'], true) => 'Manda la foto de su comprobante de pago.',
            $p->domicilio_estado === 'programado' => 'Ya pagó. Puede tocar «Retiro en oficina» si prefiere recogerlo (el sistema le pregunta) o esperar la entrega.',
            $p->domicilio_estado === 'en_ruta' => 'Va en camino: el repartidor lo entrega desde Mi ruta.',
            default => 'Puede escribir un mensaje: llega a Conversaciones y a la campana.',
        };
    }
}
