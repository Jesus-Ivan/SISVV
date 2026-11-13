<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('movimientos_auditoria', function (Blueprint $table) {
            $table->id();

            // Clasificación del evento
            $table->string('tipo_movimiento', 60);
            $table->string('entidad_tipo', 60);
            $table->string('entidad_id', 50);

            // Contexto del socio afectado
            $table->unsignedInteger('id_socio')->nullable();
            $table->string('socio_nombre', 255)->nullable();

            // Contexto del actor (usuario y departamento)
            $table->foreignId('id_usuario')->nullable()->constrained('users')->nullOnDelete();
            $table->string('usuario_nombre', 255)->default('SISTEMA');
            $table->string('departamento', 50);

            // Origen de la operación
            $table->string('origen', 20)->default('MANUAL'); // 'MANUAL' | 'PROGRAMADO'

            // Snapshots de estado y detalles
            $table->json('datos_anteriores')->nullable();
            $table->json('datos_nuevos')->nullable();
            $table->text('descripcion')->nullable();

            $table->timestamps();

            // Índices compuestos para consultas frecuentes de auditoría
            $table->index(['id_socio', 'created_at'], 'idx_mov_aud_socio_created');
            $table->index(['tipo_movimiento', 'created_at'], 'idx_mov_aud_tipo_created');
            $table->index(['entidad_tipo', 'entidad_id'], 'idx_mov_aud_entidad');

            // Clave foránea para id_socio (INT UNSIGNED matching socios.id)
            $table->foreign('id_socio')
                ->references('id')
                ->on('socios')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('movimientos_auditoria');
    }
};
