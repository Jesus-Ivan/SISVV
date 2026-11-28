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
        Schema::create('tareas_programadas', function (Blueprint $table) {
            $table->id();

            // Identificación y tipo de tarea agendada
            $table->string('tipo_tarea', 60);
            $table->string('momento_ejecucion', 30); // 'PRE_FACTURACION' | 'FUERA_CICLO'
            $table->dateTime('fecha_programada')->nullable();

            // Datos de entrada requeridos para la ejecución
            $table->json('payload');

            // Estado y ciclo de vida de la tarea
            $table->string('estado', 30)->default('PENDIENTE'); // PENDIENTE, EN_PROCESO, EJECUTADA, FALLIDA, CANCELADA
            $table->unsignedInteger('intentos')->default(0);

            // Registro de salida / diagnóstico de ejecución
            $table->json('resultado')->nullable();

            // Auditoría de creación
            $table->foreignId('id_usuario_creador')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            // Índices compuestos optimizados para scheduler y hook pre-facturación
            $table->index(['estado', 'fecha_programada'], 'idx_tareas_prog_estado_fecha');
            $table->index(['momento_ejecucion', 'estado'], 'idx_tareas_prog_momento_estado');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tareas_programadas');
    }
};
