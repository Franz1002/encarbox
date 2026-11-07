<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movimientos', function (Blueprint $table) {
            $table->id();
            $table->dateTime('fecha')->index();
            $table->string('tipo', 20)->index(); // registro | recargo | domicilio | ajuste
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('codigo', 20)->nullable();
            $table->string('lote', 20)->nullable();
            $table->decimal('monto', 10, 2);
            $table->string('metodo', 10)->nullable(); // efectivo | qr
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_nombre', 120)->nullable();
            $table->string('concepto', 160)->nullable();
            $table->decimal('calculado', 10, 2)->nullable();
            $table->boolean('modificado')->default(false);
            $table->string('nota', 160)->nullable();
            $table->timestamps();
        });

        $this->pasarPaquetesExistentes();
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos');
    }

    /** Convierte en movimientos el dinero de los paquetes que ya estaban registrados. */
    private function pasarPaquetesExistentes(): void
    {
        $usuarios = DB::table('users')->pluck('name', 'id');

        DB::table('packages')->chunkById(200, function ($paquetes) use ($usuarios) {
            $ahora = now();
            $filas = [];

            foreach ($paquetes as $p) {
                if ((float) $p->costo_almacenaje > 0) {
                    $filas[] = [
                        'fecha' => $p->created_at,
                        'tipo' => 'registro',
                        'package_id' => $p->id,
                        'codigo' => $p->codigo,
                        'lote' => $p->lote,
                        'monto' => $p->costo_almacenaje,
                        'metodo' => $p->metodo_pago,
                        'user_id' => $p->registrado_por,
                        'user_nombre' => $usuarios[$p->registrado_por] ?? null,
                        'concepto' => 'Costo de almacenaje',
                        'calculado' => null,
                        'modificado' => false,
                        'nota' => null,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                }

                if ($p->estado !== 'entregado' || ! $p->fecha_entrega) {
                    continue;
                }

                $recargo = (float) $p->recargo_cobrado;
                $modificado = $p->recargo_calculado !== null
                    && abs((float) $p->recargo_calculado - $recargo) > 0.001;

                if ($recargo > 0 || $modificado) {
                    $filas[] = [
                        'fecha' => $p->fecha_entrega,
                        'tipo' => 'recargo',
                        'package_id' => $p->id,
                        'codigo' => $p->codigo,
                        'lote' => $p->lote,
                        'monto' => $recargo,
                        'metodo' => $recargo > 0 ? $p->metodo_pago_entrega : null,
                        'user_id' => $p->entregado_por,
                        'user_nombre' => $usuarios[$p->entregado_por] ?? null,
                        'concepto' => 'Recargo por almacenaje',
                        'calculado' => $p->recargo_calculado,
                        'modificado' => $modificado,
                        'nota' => $p->recargo_motivo,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                }

                if ($p->domicilio && (float) $p->domicilio_monto > 0) {
                    $filas[] = [
                        'fecha' => $p->fecha_entrega,
                        'tipo' => 'domicilio',
                        'package_id' => $p->id,
                        'codigo' => $p->codigo,
                        'lote' => $p->lote,
                        'monto' => $p->domicilio_monto,
                        'metodo' => $p->metodo_pago_entrega,
                        'user_id' => $p->entregado_por,
                        'user_nombre' => $usuarios[$p->entregado_por] ?? null,
                        'concepto' => 'Entrega a domicilio',
                        'calculado' => null,
                        'modificado' => false,
                        'nota' => null,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                }
            }

            if ($filas) {
                DB::table('movimientos')->insert($filas);
            }
        });
    }
};