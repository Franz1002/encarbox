<?php

namespace App\Filament\Pages;

use App\Services\WhatsApp\CostosWhatsapp as Costos;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * "Costos y límite": cuánto se le debe a Meta por los mensajes de WhatsApp del mes, cuánto queda
 * del límite diario de personas y cómo están el número y las plantillas. Es para que los socios
 * lo vean en el sistema, sin entrar al Administrador de WhatsApp ni correr comandos en el servidor.
 * Las cuentas están en App\Services\WhatsApp\CostosWhatsapp.
 */
class CostosWhatsapp extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'WhatsApp';

    protected static ?string $navigationLabel = 'Costos y límite';

    protected static ?string $title = 'Costos y límite de WhatsApp';

    protected static ?string $slug = 'whatsapp/costos';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.pages.costos-whatsapp';

    /** Qué mes se mira: "actual" o "anterior". */
    public string $mes = 'actual';

    /** El día que se mira en detalle (Y-m-d): hoy al abrir; se elige tocando una barra o con ‹ ›. */
    public string $dia = '';

    /** Bolivianos por dólar, como está escrito en el campo. */
    public string $cambio = '';

    /** Los costos los miran administradores y caja; el tipo de cambio lo pone el administrador (App\Support\Permisos). */
    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_AJUSTES);
    }

    public function mount(): void
    {
        $this->cambio = self::conComa(Costos::tipoDeCambio());
        $this->dia = today()->toDateString();
    }

    /** Al cambiar de mes, el detalle muestra hoy o el último día del mes anterior. */
    public function verMes(string $mes): void
    {
        $this->mes = $mes === 'anterior' ? 'anterior' : 'actual';
        $this->dia = ($this->mes === 'anterior' ? now()->subMonthNoOverflow()->endOfMonth() : today())->toDateString();
    }

    /** Una barra del gráfico: ese día del mes que se está mirando. */
    public function verDia(mixed $dia = null): void
    {
        $mes = $this->mes === 'anterior' ? now()->subMonthNoOverflow() : now();

        if (is_numeric($dia) && (int) $dia >= 1 && (int) $dia <= $mes->daysInMonth) {
            $this->ponerDia($mes->copy()->day((int) $dia));
        }
    }

    /** ‹ y ›: el día anterior o el siguiente (nunca después de hoy). */
    public function moverDia(mixed $cuanto = 0): void
    {
        $this->ponerDia($this->diaElegido()->addDays((int) $cuanto > 0 ? 1 : -1));
    }

    private function ponerDia(Carbon $dia): void
    {
        $dia = $dia->copy()->startOfDay();

        if ($dia->isFuture()) {
            $dia = today();
        }

        $this->dia = $dia->toDateString();

        // El gráfico de arriba sigue al día, si es de este mes o del anterior
        if ($dia->isSameMonth(now())) {
            $this->mes = 'actual';
        } elseif ($dia->isSameMonth(now()->subMonthNoOverflow())) {
            $this->mes = 'anterior';
        }
    }

    /** El día elegido; si lo escrito no es una fecha (o es del futuro), hoy. */
    private function diaElegido(): Carbon
    {
        try {
            $dia = Carbon::createFromFormat('Y-m-d', $this->dia)->startOfDay();
        } catch (\Throwable) {
            return today();
        }

        return $dia->isFuture() ? today() : $dia;
    }

    /** Vuelve a preguntarle a Meta en vez de usar lo que se guardó hace unos minutos. */
    public function actualizar(): void
    {
        Costos::olvidarLoDeMeta();
    }

    public function guardarCambio(): void
    {
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            Notification::make()->title('Solo un administrador puede cambiar esto')->warning()->send();

            return;
        }

        $valor = str_replace(',', '.', trim($this->cambio));

        $validacion = Validator::make(['cambio' => $valor], ['cambio' => ['required', 'numeric', 'min:1', 'max:100']], [
            'required' => 'Escribe cuántos bolivianos vale un dólar.',
            'numeric' => 'Escribe un número, por ejemplo 6,96.',
            'min' => 'No puede ser menos de 1.',
            'max' => 'No puede pasar de 100.',
        ]);

        if ($validacion->fails()) {
            $this->addError('cambio', $validacion->errors()->first('cambio'));

            return;
        }

        $this->resetErrorBag('cambio');
        Costos::guardarTipoDeCambio((float) $valor);
        $this->cambio = self::conComa(Costos::tipoDeCambio());

        Notification::make()->title('Tipo de cambio guardado')->success()->send();
    }

    protected function getViewData(): array
    {
        $mes = $this->mes === 'anterior' ? now()->subMonthNoOverflow() : now();

        $dia = $this->diaElegido();

        return [
            // El detalle del día elegido, y qué barra del gráfico va marcada
            'detalle' => Costos::delDia($dia),
            'diaMarcado' => $dia->isSameMonth($mes) ? $dia->day : null,
            'verPaquete' => fn (?string $codigo): ?string => $codigo
                ? \App\Filament\Resources\PackageResource::getUrl('index', ['tableSearch' => $codigo])
                : null,
            // El tipo de cambio lo pone el administrador; caja lo ve
            'puedeCambiar' => Permisos::puede(Permisos::CAMBIAR_AJUSTES),
            'gasto' => Costos::delMes($mes),
            'esteMes' => $this->mes === 'actual',
            'nombres' => [
                'actual' => ucfirst(now()->locale('es')->isoFormat('MMMM')),
                'anterior' => ucfirst(now()->subMonthNoOverflow()->locale('es')->isoFormat('MMMM')),
            ],
            'limite' => Costos::limite(),
            'numero' => Costos::numero(),
            'plantillas' => Costos::plantillasDelSistema(),
            'fallidos' => Costos::fallidos(),
            'tipoDeCambio' => Costos::tipoDeCambio(),
            'consulta' => Costos::ultimaConsulta(),
            'activo' => (bool) config('encarbox.whatsapp_api_enabled'),
            'facturacion' => filled(config('services.whatsapp.waba_id'))
                ? 'https://business.facebook.com/billing_hub/accounts/details/?asset_id=' . config('services.whatsapp.waba_id') . '&account_type=whatsapp-business-account'
                : 'https://business.facebook.com/billing_hub/',
        ];
    }

    /** 11.59 → "11,59" */
    private static function conComa(float $valor): string
    {
        return number_format($valor, 2, ',', '');
    }
}
