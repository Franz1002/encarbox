<?php

namespace App\Support;

use App\Models\Package;
use App\Models\User;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * La demo del sistema (desde el 24 de noviembre, a pedido de Franz: para capacitar al personal y para su currículum).
 * Se enciende con DEMO=true en el .env de una copia aparte (demo.encarbox.org, con su propia base): nunca en el
 * sistema de verdad.
 *
 * Lo que eligió Franz: entrar con un botón por rol, sin contraseña; que se reinicie solo cuando él lo pida
 * (`php artisan demo:reiniciar`); y que lo que sale del sistema se simule y se muestre:
 * - los WhatsApp no van a Meta: quedan en Conversaciones y se muestran en la pantalla ("Esto le llegaría al cliente");
 * - los tickets de la térmica no se imprimen: se muestran como saldrían en el papel, con sus talones;
 * - los enlaces que abren WhatsApp o una llamada no salen del sistema (public/js/demo.js): muestran a quién y qué;
 * - el cliente se hace desde la pantalla "Simular cliente" (tocar los botones del aviso, mandar la ubicación o el
 *   comprobante), con lo mismo que haría el webhook de Meta;
 * - los avisos al celular no se activan (con varias personas en la misma cuenta, le llegarían a todos): lo mismo va
 *   a la campana.
 */
class Demo
{
    /** Las cuentas de la demo, una por rol: el botón de cada una entra sin contraseña. */
    public const CUENTAS = [
        'admin' => ['name' => 'Lucía Rojas', 'email' => 'administradora@demo.encarbox.org', 'celular' => '+59170000101'],
        'cajero' => ['name' => 'Diego Mamani', 'email' => 'caja@demo.encarbox.org', 'celular' => '+59170000102'],
        'repartidor' => ['name' => 'Carlos Quispe', 'email' => 'repartidor@demo.encarbox.org', 'celular' => '+59170000103'],
    ];

    /** Cómo se llama cada rol en el botón de entrar. */
    public const ROLES = [
        'admin' => 'Administrador',
        'cajero' => 'Caja',
        'repartidor' => 'Repartidor',
    ];

    /** Los tickets mostrados se guardan este tiempo (en la caché): es para verlos al momento. */
    private const HORAS_TICKET = 24;

    public static function activo(): bool
    {
        return (bool) config('encarbox.demo');
    }

    /** La cuenta de la demo de ese rol (activa), o null si no está (falta `demo:reiniciar`). */
    public static function cuenta(string $rol): ?User
    {
        $correo = self::CUENTAS[$rol]['email'] ?? null;

        return $correo === null ? null : User::query()->where('email', $correo)->where('activo', true)->first();
    }

    /** ¿Es una de las cuentas de la demo? (no se cambian: las usan todos los que entran). */
    public static function esCuentaDemo(?User $usuario): bool
    {
        return $usuario !== null && in_array($usuario->email, array_column(self::CUENTAS, 'email'), true);
    }

    /**
     * Muestra en la pantalla de quien lo provocó lo que le llegaría al cliente por WhatsApp. Sin nadie en la sesión
     * (un comando, `demo:reiniciar`), no muestra nada: el mensaje igual queda en Conversaciones.
     */
    public static function mostrarWhatsapp(array $payload): void
    {
        if (app()->runningInConsole() || ! auth()->check()) {
            return;
        }

        try {
            $telefono = (string) ($payload['to'] ?? '');
            $paquete = self::paqueteDelTelefono($telefono);
            $para = Telefono::corto('+' . $telefono) . ($paquete ? ' · ' . NombreYApellido::de((string) $paquete->destinatario_nombre) : '');

            Notification::make()
                ->title('Demo · WhatsApp a ' . $para)
                ->body(self::html(self::textoDelMensaje($payload)))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->iconColor('success')
                ->duration(20000)
                ->send();
        } catch (Throwable $e) {
            // Mostrarlo es un extra: si falla, el mensaje igual quedó en Conversaciones
            report($e);
        }
    }

    /** Lo que vería el cliente, en palabras: el texto, los botones, o qué plantilla y con qué datos. */
    public static function textoDelMensaje(array $payload): string
    {
        $tipo = (string) ($payload['type'] ?? '');

        if ($tipo === 'template') {
            $plantilla = $payload['template'] ?? [];
            $datos = [];
            $conPdf = false;

            foreach ($plantilla['components'] ?? [] as $componente) {
                foreach ($componente['parameters'] ?? [] as $parametro) {
                    if (($parametro['type'] ?? '') === 'document') {
                        $conPdf = true;
                    } elseif (isset($parametro['text'])) {
                        $datos[] = (string) $parametro['text'];
                    }
                }
            }

            $texto = 'Plantilla aprobada por Meta «' . ($plantilla['name'] ?? '') . '»' . ($conPdf ? ', con un PDF' : '');
            $texto .= $datos !== [] ? ":\n" . implode(' · ', $datos) : '.';

            // El aviso al destinatario lleva sus tres botones (ProcesadorWebhook::responderBoton)
            if (str_contains((string) ($plantilla['name'] ?? ''), 'aviso')) {
                $texto .= "\n[Con sus botones: «Retiro en oficina», «Quiero domicilio» y el de no recibir más avisos]";
            }

            return $texto;
        }

        $texto = (string) ($payload['text']['body']
            ?? $payload['interactive']['body']['text']
            ?? $payload['image']['caption']
            ?? '');

        if ($tipo === 'image') {
            $texto = "[Imagen: el QR de cobro]\n" . $texto;
        }

        if (($payload['interactive']['type'] ?? '') === 'location_request_message') {
            $texto .= "\n[Botón: Enviar ubicación]";
        }

        foreach ($payload['interactive']['action']['buttons'] ?? [] as $boton) {
            $texto .= "\n[Botón: " . ($boton['reply']['title'] ?? '') . ']';
        }

        // El seguimiento en un botón que abre la página, y la oficina como pin de mapa (4 de diciembre)
        if (($payload['interactive']['type'] ?? '') === 'cta_url') {
            $texto .= "\n[Botón: " . ($payload['interactive']['action']['parameters']['display_text'] ?? '') . ']';
        }

        if ($tipo === 'location') {
            $texto = '[Ubicación en el mapa: ' . ($payload['location']['name'] ?? '') . ', ' . ($payload['location']['address'] ?? '') . ']';
        }

        return trim($texto);
    }

    /**
     * Guarda un ticket que saldría en la térmica y lo avisa en la pantalla, con «Ver el ticket». $talones: el dibujo de
     * cada talón (PNG), que en los bytes va como imagen.
     */
    public static function ticket(string $descripcion, string $bytes, array $talones = []): string
    {
        $id = Str::lower(Str::random(16));

        Cache::put('demo.ticket.' . $id, [
            'descripcion' => $descripcion,
            'bytes' => base64_encode($bytes),
            'talones' => array_map('base64_encode', $talones),
            'at' => now()->toIso8601String(),
        ], now()->addHours(self::HORAS_TICKET));
        Cache::put('demo.ticket.ultimo', $id, now()->addHours(self::HORAS_TICKET));

        if (! app()->runningInConsole() && auth()->check()) {
            try {
                Notification::make()
                    ->title('Demo · Esto saldría en la impresora')
                    ->body(e($descripcion))
                    ->icon('heroicon-o-printer')
                    ->iconColor('info')
                    ->actions([
                        Action::make('ver')->label('Ver el ticket')->button()
                            ->url(route('filament.admin.demo.ticket', $id), shouldOpenInNewTab: true),
                    ])
                    ->duration(20000)
                    ->send();
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $id;
    }

    /** El último ticket que se mostró (para las pruebas y para abrirlo a mano). */
    public static function ultimoTicket(): ?string
    {
        $id = Cache::get('demo.ticket.ultimo');

        return is_string($id) ? $id : null;
    }

    /** Un ticket guardado: su descripción, sus bytes y sus talones; null si ya no está. */
    public static function ticketGuardado(string $id): ?array
    {
        $datos = Cache::get('demo.ticket.' . $id);

        if (! is_array($datos)) {
            return null;
        }

        return [
            'descripcion' => (string) $datos['descripcion'],
            'bytes' => (string) base64_decode((string) $datos['bytes']),
            'talones' => array_map(fn (string $t): string => (string) base64_decode($t), (array) ($datos['talones'] ?? [])),
            'at' => (string) $datos['at'],
        ];
    }

    /** El comprobante que "manda" el cliente simulado: una imagen de un pago de ejemplo, que dice que es de la demo. */
    public static function comprobanteDeEjemplo(): string
    {
        $img = imagecreatetruecolor(480, 640);
        $blanco = imagecolorallocate($img, 255, 255, 255);
        $verde = imagecolorallocate($img, 22, 128, 61);
        $gris = imagecolorallocate($img, 90, 90, 90);
        imagefill($img, 0, 0, $blanco);
        imagefilledrectangle($img, 0, 0, 480, 90, $verde);

        $lineas = [
            [40, 'COMPROBANTE DE EJEMPLO', $blanco, 5],
            [130, 'Transferencia QR', $gris, 5],
            [180, 'Demo de Encarbox: no es un pago real', $gris, 4],
            [240, 'Fecha: ' . now()->format('d/m/Y H:i'), $gris, 4],
            [280, 'Banco: Banco de ejemplo', $gris, 4],
            [320, 'Estado: Completado', $verde, 5],
        ];

        foreach ($lineas as [$y, $texto, $color, $letra]) {
            $x = (int) max(10, (480 - imagefontwidth($letra) * strlen($texto)) / 2);
            imagestring($img, $letra, $x, $y, $texto, $color);
        }

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /** Escapa y respeta los saltos de línea: los avisos de Filament se muestran como HTML. */
    private static function html(string $texto): string
    {
        return nl2br(e($texto), false);
    }

    /** El paquete pendiente más nuevo de ese celular (solo dígitos, 591…), para decir a quién va el mensaje. */
    private static function paqueteDelTelefono(string $digitos): ?Package
    {
        if ($digitos === '') {
            return null;
        }

        return Package::query()->where('destinatario_telefono', '+' . $digitos)->latest('id')->first()
            ?? Package::query()->where('remitente_telefono', '+' . $digitos)->latest('id')->first();
    }
}
