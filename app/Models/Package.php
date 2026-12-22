<?php

namespace App\Models;

use App\Support\Telefono;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class Package extends Model
{
    protected $fillable = [
        // Su sucursal (V4, parte 4b). La pone el registro (con la de quien registra, o la que eligió el general)
        'sucursal_id',
        // De qué oficina salió, si viaja a otra (App\Services\Traslados)
        'sucursal_origen_id',
        'codigo',
        'lote',
        'remitente_nombre',
        'remitente_telefono',
        'destinatario_nombre',
        'destinatario_telefono',
        'destinatario_ci',
        'descripcion',
        'bultos',
        'estado_recepcion',
        'fragil',
        'domicilio',
        'domicilio_direccion',
        'domicilio_lat',
        'domicilio_lng',
        'domicilio_estado',
        'domicilio_fecha',
        'domicilio_monto',
        'domicilio_repartidor',
        'domicilio_repartidor_id',
        'valor_declarado',
        'contiene_valores',
        'observaciones',
        'ubicacion',
        'costo_almacenaje',
        'metodo_pago',
        'estado',
        'registrado_por',
        'entregado_por',
        'fecha_entrega',
        'retirado_por',
        'retirado_por_ci',
        'dias_almacenaje',
        'recargo_calculado',
        'recargo_cobrado',
        'recargo_motivo',
        'metodo_pago_entrega',
        'remitente_confirmo_whatsapp',
    ];

    protected $casts = [
        'costo_almacenaje' => 'decimal:2',
        'valor_declarado' => 'decimal:2',
        'contiene_valores' => 'boolean',
        'domicilio_monto' => 'decimal:2',
        'domicilio_lat' => 'decimal:7',
        'domicilio_lng' => 'decimal:7',
        'domicilio_fecha' => 'date',
        'recargo_calculado' => 'decimal:2',
        'recargo_cobrado' => 'decimal:2',
        'bultos' => 'integer',
        'dias_almacenaje' => 'integer',
        'fragil' => 'boolean',
        'domicilio' => 'boolean',
        'fecha_entrega' => 'datetime',
        // Cuándo se le escribió al destinatario a los 7 días sin recoger (App\Services\PaquetesSinRecoger).
        // No está en $fillable: se anota con PaquetesSinRecoger::anotar
        'recordatorio_at' => 'datetime',
        // La devolución del domicilio (App\Services\DevolucionDomicilio): eligió recogerlo en la oficina con la
        // entrega pagada. Tampoco están en $fillable: las cambia solo ese servicio
        'devolucion_monto' => 'decimal:2',
        'devolucion_pedida_at' => 'datetime',
        'devolucion_at' => 'datetime',
        'domicilio_pide_oficina_at' => 'datetime',
        // Cuándo se marcó "No estaba" (y quién, en domicilio_no_estaba_por), para el reporte de domicilios.
        // Tampoco está en $fillable: lo anota MapaDomicilios::noEstaba
        'domicilio_no_estaba_at' => 'datetime',
        // El aviso de los 30 días al remitente y, 15 días después, darlo por abandonado (App\Services\PlazoCustodia).
        // Tampoco están en $fillable: los anota ese servicio
        'aviso_vendedor_at' => 'datetime',
        'abandonado_at' => 'datetime',
        // Devoluciones a la vendedora (App\Services\DevolucionesVendedora). Tampoco están en $fillable: se marcan al
        // registrar y «Avisar a la vendedora» anota a quién le escribió
        'devolucion_vendedora' => 'boolean',
        'devolucion_avisada_at' => 'datetime',
        // «Devolver al remitente» (App\Services\DevolucionRemitente). Tampoco están en $fillable: los anota ese servicio
        'devuelto_at' => 'datetime',
        'devuelto_cobro' => 'decimal:2',
        // Cuándo llegó a la oficina donde se recoge, si viajó (App\Services\Traslados, que la anota)
        'llego_at' => 'datetime',
        // Si lo mandaron a otra sucursal cuando ya esperaba (Traslados::mandar): desde cuándo se cuenta su almacenaje, que
        // no vuelve a empezar, y cuándo salió
        'almacenaje_desde' => 'datetime',
        'salio_at' => 'datetime',
    ];

    /** Viaja a la oficina donde se recoge: todavía no se entrega, no se cobra ni se avisa (App\Services\Traslados). */
    public const EN_CAMINO = 'en_camino';

    /** El nombre del filtro por sucursal, para saltarlo donde hace falta ver todas (Package::withoutGlobalScope). */
    public const FILTRO_SUCURSAL = 'sucursal';

    protected static function boot()
    {
        parent::boot();

        // Cada oficina ve solo sus paquetes en el panel (V4, parte 4b: App\Services\Sucursales::filtro). Va en el modelo,
        // no en cada pantalla: así lo cumplen las listas, Entregar, el mapa, el buscador, Inicio y cada método que busca
        // un paquete por su número, aunque el pedido llegue por fuera de la pantalla. Fuera del panel no filtra nada
        static::addGlobalScope(self::FILTRO_SUCURSAL, function (Builder $consulta): void {
            if (($sucursal = \App\Services\Sucursales::filtro()) !== null) {
                $columna = fn (string $c): string => $consulta->getModel()->qualifyColumn($c);

                // Y lo que esta oficina mandó a otra y todavía no llegó (App\Services\Traslados): si el cliente pregunta,
                // si hay que reimprimir su talón o si al final se queda. Al llegar pasa a ser solo de la otra
                $consulta->where(fn (Builder $q) => $q
                    ->where($columna('sucursal_id'), $sucursal)
                    ->orWhere(fn (Builder $q) => $q->where($columna('estado'), self::EN_CAMINO)->where($columna('sucursal_origen_id'), $sucursal)));
            }
        });

        static::creating(function ($package) {
            if (empty($package->codigo)) {
                $package->codigo = self::generarCodigo();
            }

            // La de quien registra, o la principal (Sucursales::paraRegistrar)
            if (empty($package->sucursal_id)) {
                $package->sucursal_id = \App\Services\Sucursales::paraRegistrar();
            }
        });
    }
    public static function generarCodigo(): string
    {
        // Excluye 0, O, 1, I para evitar confusiones al leer/escribir a mano
        $caracteres = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $codigo = 'ENB-' . collect(range(1, 6))
                ->map(fn() => $caracteres[random_int(0, strlen($caracteres) - 1)])
                ->implode('');
        // Único entre todas las sucursales: el filtro no cuenta aquí
        } while (self::withoutGlobalScope(self::FILTRO_SUCURSAL)->where('codigo', $codigo)->exists());

        return $codigo;
    }

    /**
     * Solo los paquetes de la oficina de la que se habla (V4, parte 4d: Sucursales::deLaOficina): lo que ocupa el mueble
     * de casilleros y lo que se cuenta en el inventario son de una oficina, aunque el general mire «Todas».
     */
    public function scopeDeLaOficina(Builder $consulta): Builder
    {
        return $consulta->where($consulta->getModel()->qualifyColumn('sucursal_id'), \App\Services\Sucursales::deLaOficina());
    }

    /** Lo que tiene un lugar en el mueble: lo que espera ahí y lo que viene en camino, que ya lo tiene reservado. */
    public function scopeConLugar(Builder $consulta): Builder
    {
        return $consulta->whereIn($consulta->getModel()->qualifyColumn('estado'), ['pendiente', self::EN_CAMINO]);
    }

    /** Los que están en su oficina desde antes de $limite: desde que llegaron, si viajaron (enOficinaDesde). */
    public function scopeEnOficinaDesdeAntesDe(Builder $consulta, CarbonInterface $limite): Builder
    {
        return $consulta->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNull('llego_at')->where('created_at', '<', $limite))
            ->orWhere('llego_at', '<', $limite));
    }

    /** Los que deben almacenaje desde antes de $limite (almacenajeDesde). */
    public function scopeAlmacenajeDesdeAntesDe(Builder $consulta, CarbonInterface $limite): Builder
    {
        return $consulta->where(fn (Builder $q) => $q
            ->where('almacenaje_desde', '<', $limite)
            ->orWhere(fn (Builder $q) => $q->whereNull('almacenaje_desde')->enOficinaDesdeAntesDe($limite)));
    }

    /**
     * Todos los paquetes de un recibo, también los que viajaron a otra oficina: el recibo es uno solo, el del remitente,
     * y el filtro por sucursal lo dejaría incompleto.
     */
    public static function delRecibo(string $lote): Builder
    {
        return self::withoutGlobalScope(self::FILTRO_SUCURSAL)->where('lote', $lote);
    }

    /** Su sucursal (V4): donde se entrega. Es la misma donde se registró, salvo que viaje (sucursalOrigen). */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** La oficina donde se dejó, si se recoge en otra (App\Services\Traslados). */
    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_origen_id');
    }

    public function enCamino(): bool
    {
        return $this->estado === self::EN_CAMINO;
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function entregadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }

    /** Quién lo devolvió al remitente (App\Services\DevolucionRemitente). */
    public function devueltoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'devuelto_por');
    }
    public function repartidor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'domicilio_repartidor_id');
    }

    /** Quién le escribió al destinatario a los 7 días sin recoger (App\Services\PaquetesSinRecoger). */
    public function recordatorioPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recordatorio_por');
    }

    /** Quién le avisó al remitente que el paquete cumplió el plazo de custodia (App\Services\PlazoCustodia). */
    public function avisoVendedorPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aviso_vendedor_por');
    }

    /** Los problemas anotados con este paquete (App\Services\Incidencias), el más nuevo primero. */
    public function incidencias(): HasMany
    {
        return $this->hasMany(Incidencia::class, 'package_id')->orderByDesc('created_at')->orderByDesc('id');
    }

    public function scopeEntreFechas(Builder $query, ?string $desde, ?string $hasta): Builder
    {
        return $query
            ->when($desde, fn($q) => $q->where('created_at', '>=', Carbon::parse($desde)->startOfDay()))
            ->when($hasta, fn($q) => $q->where('created_at', '<=', Carbon::parse($hasta)->endOfDay()));
    }

    protected function remitenteTelefono(): Attribute
    {
        return Attribute::set(fn(?string $valor) => Telefono::normalizar($valor) ?? $valor);
    }

    protected function destinatarioTelefono(): Attribute
    {
        return Attribute::set(fn(?string $valor) => Telefono::normalizar($valor) ?? $valor);
    }

    /**
     * El QR del ticket del destinatario (3 de diciembre, a pedido de Franz): el enlace de su seguimiento en la web, así el
     * cliente lo escanea con la cámara de su celular y abre su paquete en el sitio (le pide los 4 últimos dígitos de su
     * celular, como siempre). En la oficina, «Escanear» y el Inventario lo leen igual (CodigoEscaneado::leerQr). Hasta
     * ese día decía solo el número (ENB-K3A7UV): esos tickets se siguen leyendo.
     */
    public function qrDelTicket(): string
    {
        return route('seguimiento.paquete', ['codigo' => $this->codigo]);
    }

    public function generarQrBase64(): string
    {
        $qrCode = new QrCode(
            data: $this->qrDelTicket(),
            size: 200,
            margin: 10,
        );

        $writer = new PngWriter();
        $result = $writer->write($qrCode);

        return 'data:image/png;base64,' . base64_encode($result->getString());
    }
    public function generarTicketPdf()
    {
        return Pdf::loadView('pdf.ticket', [
            'package' => $this,
            'qrBase64' => $this->generarQrBase64(),
        ])->setPaper([0, 0, 320, 500]);
    }


    public function enviarTicketPorWhatsapp(): bool
    {
        if (!config('encarbox.whatsapp_enabled')) {
            return false;
        }
        $pdf = $this->generarTicketPdf()->output();
        $pdfBase64 = base64_encode($pdf);

        $mensaje = "Hola! Tienes un paquete en *Encarbox*.\n\n"
            . "Código: {$this->codigo}\n"
            . "Descripción: {$this->descripcion}\n"
            . "Ubicación: {$this->ubicacion}\n\n"
            . "Muestra este ticket o el código para recogerlo.";

        try {
            $response = Http::timeout(15)->post('http://127.0.0.1:3001/enviar-ticket', [
                'telefono' => $this->destinatario_telefono,
                'pdfBase64' => $pdfBase64,
                'nombreArchivo' => "ticket-{$this->codigo}.pdf",
                'mensaje' => $mensaje,
            ]);

            return $response->successful();
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return false;
        }
    }

    public function avisarEntregaAlRemitente(): bool
    {
        if (!config('encarbox.whatsapp_enabled')) {
            return false;
        }
        $mensaje = "Hola! Te confirmamos que tu paquete fue entregado.\n\n"
            . "Código: {$this->codigo}\n"
            . "Destinatario: {$this->destinatario_nombre}\n"
            . "Fecha de entrega: {$this->fecha_entrega->format('d/m/Y H:i')}\n\n"
            . "Gracias por confiar en *Encarbox*.";

        try {
            $response = Http::timeout(15)->post('http://127.0.0.1:3001/enviar-mensaje', [
                'telefono' => $this->remitente_telefono,
                'mensaje' => $mensaje,
            ]);

            return $response->successful();
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return false;
        }
    }

    public function enviarConfirmacionARemitenteSiAplica(): bool
    {
        if (!config('encarbox.whatsapp_enabled')) {
            return false;
        }

        if (!$this->remitente_confirmo_whatsapp) {
            return false;
        }

        $pdf = $this->generarTicketPdf()->output();
        $pdfBase64 = base64_encode($pdf);

        $mensaje = "📦 *ENCARBOX* - CÓDIGO: {$this->codigo}\n"
            . "Para: {$this->destinatario_nombre} - {$this->destinatario_telefono}\n\n"
            . "Adjunto el comprobante del paquete.\n\n"
            . "Dirección para recoger:\n"
            . "Calle innominada #123, entre Lanza y Colombia\n"
            . "Ver en mapa: https://maps.app.goo.gl/e32MBEXxrdYVGETV9\n\n"
            . "¿Dudas? Escríbenos:\n"
            . "https://wa.me/59162269288?text=Hola%20consulta%20sobre%20{$this->codigo}\n\n"
            . "Horario: Lun-Sab 9:00 a 18:00";

        try {
            $response = Http::timeout(20)->post('http://127.0.0.1:3001/enviar-texto-y-documento', [
                'telefono' => $this->remitente_telefono,
                'mensaje' => $mensaje,
                'pdfBase64' => $pdfBase64,
                'nombreArchivo' => "comprobante-{$this->codigo}.pdf",
            ]);

            return $response->successful();
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return false;
        }
    }

    /** Desde cuándo está en la oficina donde se recoge: el registro o, si viajó desde otra, el día en que llegó. */
    public function enOficinaDesde(): CarbonInterface
    {
        return $this->llego_at ?? ($this->enCamino() ? now() : $this->created_at);
    }

    /**
     * Desde cuándo se cuenta el almacenaje (lo decidió Franz): si viajó desde que se registró, desde que llegó (21 de
     * diciembre); si lo mandaron a otra sucursal cuando ya esperaba, no vuelve a empezar (22 de diciembre).
     */
    public function almacenajeDesde(): CarbonInterface
    {
        return $this->almacenaje_desde ?? $this->enOficinaDesde();
    }

    /** Días corridos de almacenaje hasta hoy (o hasta la entrega, si ya se entregó). */
    public function diasAlmacenaje(): int
    {
        return $this->diasDesde($this->almacenajeDesde());
    }

    /** Días corridos en la oficina donde se recoge: para no decirle «no lo recogió» a quien le llegó ayer de otra. */
    public function diasEnOficina(): int
    {
        return $this->diasDesde($this->enOficinaDesde());
    }

    private function diasDesde(CarbonInterface $desde): int
    {
        $fin = $this->fecha_entrega ?? now();

        return max(0, (int) $desde->copy()->startOfDay()->diffInDays($fin->copy()->startOfDay()));
    }

    /** Enlace a Google Maps con la ubicación que compartió el cliente. */
    public function domicilioMapaUrl(): ?string
    {
        if ($this->domicilio_lat === null || $this->domicilio_lng === null) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query=' . $this->domicilio_lat . ',' . $this->domicilio_lng;
    }

    /**
     * Períodos de almacenaje de un paquete registrado en $desde y retirado (o entregado a domicilio) en $hasta:
     * uno por cada período de periodo_dias que empezó. Hasta el día de encarbox.almacenaje_una_tarifa_hasta
     * (el paro del transporte), uno solo: lo usan la entrega, «A cobrar hoy», el cobro del domicilio y el ticket.
     */
    public static function periodosEntre(CarbonInterface $desde, CarbonInterface $hasta): int
    {
        $periodo = max(1, (int) config('encarbox.periodo_dias'));
        $dias = max(0, (int) $desde->copy()->startOfDay()->diffInDays($hasta->copy()->startOfDay()));

        return self::unaTarifaEl($hasta) ? 1 : max(1, (int) ceil($dias / $periodo));
    }

    /** Si ese día el almacenaje es una sola tarifa (encarbox.almacenaje_una_tarifa_hasta, el paro del transporte). */
    public static function unaTarifaEl(CarbonInterface $dia): bool
    {
        $tope = config('encarbox.almacenaje_una_tarifa_hasta');

        return filled($tope) && $dia->copy()->setTimezone(config('app.timezone'))->toDateString() <= $tope;
    }

    /** Si este paquete paga una sola tarifa por el paro, cuando por sus días pagaría más (para decirlo en pantalla). */
    public function unaTarifaPorElParo(): bool
    {
        $fin = $this->fecha_entrega ?? now();
        $periodo = max(1, (int) config('encarbox.periodo_dias'));

        return self::unaTarifaEl($fin) && $this->diasAlmacenaje() > $periodo;
    }

    /** Períodos adicionales (semanas) que ya pasaron del primero, el que se pagó al registrar. */
    public function semanasConRecargo(): int
    {
        return $this->periodosAlmacenaje() - 1;
    }

    /** Recargo a cobrar hoy: el costo del paquete, una vez por cada semana adicional. */
    public function recargoPendiente(): float
    {
        return round($this->semanasConRecargo() * (float) $this->costo_almacenaje, 2);
    }

    /** Períodos de almacenaje que se cobran al retirar: el primero y los adicionales. */
    public function periodosAlmacenaje(): int
    {
        return self::periodosEntre($this->almacenajeDesde(), $this->fecha_entrega ?? now());
    }

    /** Almacenaje total a cobrar hoy al destinatario: la tarifa por cada período. */
    public function almacenajeTotal(): float
    {
        return round($this->periodosAlmacenaje() * (float) $this->costo_almacenaje, 2);
    }
}
