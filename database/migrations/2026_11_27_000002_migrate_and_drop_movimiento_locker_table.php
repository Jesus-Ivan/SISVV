<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Migra los registros históricos de movimiento_locker hacia movimientos_auditoria
     * (evitando duplicados con eventos recientes ya auditados) y elimina la tabla obsoleta.
     */
    public function up(): void
    {
        if (!Schema::hasTable('movimiento_locker')) {
            return;
        }

        if (Schema::hasTable('movimientos_auditoria')) {
            $lockersMap = Schema::hasTable('locker')
                ? DB::table('locker')
                    ->select('id_locker', 'numero', 'seccion')
                    ->get()
                    ->keyBy('id_locker')
                : collect();

            $sociosMap = Schema::hasTable('socios')
                ? DB::table('socios')
                    ->select('id', 'nombre', 'apellido_p', 'apellido_m')
                    ->get()
                    ->mapWithKeys(function ($socio) {
                        $nombre = trim(implode(' ', array_filter([
                            $socio->nombre ?? '',
                            $socio->apellido_p ?? '',
                            $socio->apellido_m ?? '',
                        ])));
                        return [$socio->id => ($nombre !== '' ? $nombre : null)];
                    })
                : collect();

            $usuariosMap = Schema::hasTable('users')
                ? DB::table('users')
                    ->select('id', 'name')
                    ->get()
                    ->mapWithKeys(function ($user) {
                        return [mb_strtolower(trim((string) $user->name)) => $user->id];
                    })
                : collect();

            $procesadosIds = [];

            DB::table('movimiento_locker')
                ->orderBy('id_movimiento')
                ->chunkById(200, function ($rows) use ($lockersMap, $sociosMap, $usuariosMap, &$procesadosIds) {
                    $loteInsert = [];

                    foreach ($rows as $row) {
                        if (isset($procesadosIds[$row->id_movimiento])) {
                            continue;
                        }

                        $fechaEvento = $row->fecha_movimiento ?? $row->created_at ?? now()->toDateTimeString();
                        $fechaCarbon = Carbon::parse($fechaEvento);
                        $usuarioNombre = trim((string) ($row->usuario_sistema ?? ''));
                        if ($usuarioNombre === '') {
                            $usuarioNombre = 'Sistema';
                        }
                        $idUsuario = $usuariosMap[mb_strtolower($usuarioNombre)] ?? null;
                        $socioNombre = $row->id_socio !== null ? ($sociosMap[$row->id_socio] ?? null) : null;
                        $lockerInfo = $lockersMap[$row->id_locker] ?? null;

                        $entidadId = (string) $row->id_locker;
                        $datosAnteriores = null;
                        $datosNuevos = null;

                        // Consolidar pares históricos BAJA_TRANSFERENCIA + ASIGNACION_TRANSFERENCIA en un solo evento
                        if ($row->tipo_movimiento === 'BAJA_TRANSFERENCIA') {
                            $ventanaParInicio = $fechaCarbon->copy()->subSeconds(2)->toDateTimeString();
                            $ventanaParFin = $fechaCarbon->copy()->addSeconds(2)->toDateTimeString();

                            $parejaQuery = DB::table('movimiento_locker')
                                ->where('tipo_movimiento', 'ASIGNACION_TRANSFERENCIA')
                                ->where('id_movimiento', '>', $row->id_movimiento)
                                ->where('id_movimiento', '<=', $row->id_movimiento + 5)
                                ->where('usuario_sistema', $row->usuario_sistema)
                                ->whereBetween('fecha_movimiento', [$ventanaParInicio, $ventanaParFin]);

                            if ($row->id_socio === null) {
                                $parejaQuery->whereNull('id_socio');
                            } else {
                                $parejaQuery->where('id_socio', $row->id_socio);
                            }

                            $pareja = $parejaQuery->orderBy('id_movimiento')->first();

                            $tipoDestino = 'TRANSFERENCIA_LOCKER';
                            if ($pareja && !isset($procesadosIds[$pareja->id_movimiento])) {
                                $procesadosIds[$pareja->id_movimiento] = true;
                                $lockerDestinoInfo = $lockersMap[$pareja->id_locker] ?? null;

                                $datosAnteriores = [
                                    'id_locker'       => (int) $row->id_locker,
                                    'numero'          => $lockerInfo?->numero,
                                    'seccion'         => $lockerInfo?->seccion,
                                    'id_socio_actual' => $row->id_socio,
                                    'nombre_asignado' => $row->nombre,
                                ];
                                $datosNuevos = [
                                    'id_locker'            => (int) $pareja->id_locker,
                                    'numero'               => $lockerDestinoInfo?->numero,
                                    'seccion'              => $lockerDestinoInfo?->seccion,
                                    'id_socio_actual'      => $pareja->id_socio,
                                    'nombre_asignado'      => $pareja->nombre ?? $row->nombre,
                                    'migrado_de'           => 'movimiento_locker',
                                    'id_movimiento_legacy' => [$row->id_movimiento, $pareja->id_movimiento],
                                ];
                            } else {
                                $datosAnteriores = [
                                    'id_locker'       => (int) $row->id_locker,
                                    'numero'          => $lockerInfo?->numero,
                                    'seccion'         => $lockerInfo?->seccion,
                                    'id_socio_actual' => $row->id_socio,
                                    'nombre_asignado' => $row->nombre,
                                ];
                                $datosNuevos = [
                                    'subtipo_legacy'       => 'BAJA_TRANSFERENCIA',
                                    'migrado_de'           => 'movimiento_locker',
                                    'id_movimiento_legacy' => $row->id_movimiento,
                                ];
                            }
                        } else {
                            $tipoDestino = match ($row->tipo_movimiento) {
                                'ASIGNACION'               => 'ASIGNACION_LOCKER',
                                'BAJA'                     => 'BAJA_LOCKER',
                                'ASIGNACION_TRANSFERENCIA' => 'TRANSFERENCIA_LOCKER',
                                'ASIGNACION_MANTENIMIENTO' => 'MANTENIMIENTO_LOCKER',
                                'BAJA_MANTENIMIENTO'       => 'SALIDA_MANTENIMIENTO_LOCKER',
                                default                    => 'ASIGNACION_LOCKER',
                            };

                            if ($row->tipo_movimiento === 'BAJA') {
                                $datosAnteriores = [
                                    'id_locker'       => (int) $row->id_locker,
                                    'numero'          => $lockerInfo?->numero,
                                    'seccion'         => $lockerInfo?->seccion,
                                    'estado_actual'   => 'OCUPADO',
                                    'id_socio_actual' => $row->id_socio,
                                    'nombre_asignado' => $row->nombre,
                                ];
                                $datosNuevos = [
                                    'id_locker'            => (int) $row->id_locker,
                                    'numero'               => $lockerInfo?->numero,
                                    'seccion'              => $lockerInfo?->seccion,
                                    'estado_actual'        => 'DISPONIBLE',
                                    'id_socio_actual'      => null,
                                    'nombre_asignado'      => null,
                                    'migrado_de'           => 'movimiento_locker',
                                    'id_movimiento_legacy' => $row->id_movimiento,
                                ];
                            } elseif ($row->tipo_movimiento === 'ASIGNACION_MANTENIMIENTO') {
                                $datosAnteriores = [
                                    'id_locker'     => (int) $row->id_locker,
                                    'numero'        => $lockerInfo?->numero,
                                    'seccion'       => $lockerInfo?->seccion,
                                    'estado_actual' => 'DISPONIBLE',
                                ];
                                $datosNuevos = [
                                    'id_locker'            => (int) $row->id_locker,
                                    'numero'               => $lockerInfo?->numero,
                                    'seccion'              => $lockerInfo?->seccion,
                                    'estado_actual'        => 'EN_MANTENIMIENTO',
                                    'migrado_de'           => 'movimiento_locker',
                                    'id_movimiento_legacy' => $row->id_movimiento,
                                ];
                            } elseif ($row->tipo_movimiento === 'BAJA_MANTENIMIENTO') {
                                $datosAnteriores = [
                                    'id_locker'     => (int) $row->id_locker,
                                    'numero'        => $lockerInfo?->numero,
                                    'seccion'       => $lockerInfo?->seccion,
                                    'estado_actual' => 'EN_MANTENIMIENTO',
                                ];
                                $datosNuevos = [
                                    'id_locker'            => (int) $row->id_locker,
                                    'numero'               => $lockerInfo?->numero,
                                    'seccion'              => $lockerInfo?->seccion,
                                    'estado_actual'        => 'DISPONIBLE',
                                    'migrado_de'           => 'movimiento_locker',
                                    'id_movimiento_legacy' => $row->id_movimiento,
                                ];
                            } else {
                                $datosNuevos = [
                                    'id_locker'            => (int) $row->id_locker,
                                    'numero'               => $lockerInfo?->numero,
                                    'seccion'              => $lockerInfo?->seccion,
                                    'estado_actual'        => 'OCUPADO',
                                    'id_socio_actual'      => $row->id_socio,
                                    'nombre_asignado'      => $row->nombre,
                                    'migrado_de'           => 'movimiento_locker',
                                    'id_movimiento_legacy' => $row->id_movimiento,
                                ];
                                if ($row->tipo_movimiento === 'ASIGNACION_TRANSFERENCIA') {
                                    $datosNuevos['subtipo_legacy'] = 'ASIGNACION_TRANSFERENCIA';
                                }
                            }
                        }

                        // Deduplicación frente a registros ya auditados en movimientos_auditoria (±5 segundos)
                        $ventanaInicio = $fechaCarbon->copy()->subSeconds(5)->toDateTimeString();
                        $ventanaFin = $fechaCarbon->copy()->addSeconds(5)->toDateTimeString();

                        $tiposEquivalentes = match ($tipoDestino) {
                            'SALIDA_MANTENIMIENTO_LOCKER' => ['SALIDA_MANTENIMIENTO_LOCKER', 'MANTENIMIENTO_LOCKER'],
                            'BAJA_LOCKER'                 => ['BAJA_LOCKER', 'REMOCION_INTEGRANTE_LOCKER'],
                            'ASIGNACION_LOCKER'           => ['ASIGNACION_LOCKER', 'REMOCION_INTEGRANTE_LOCKER'],
                            default                       => [$tipoDestino],
                        };

                        $yaExisteQuery = DB::table('movimientos_auditoria')
                            ->where('entidad_tipo', 'Locker')
                            ->where('entidad_id', $entidadId)
                            ->whereIn('tipo_movimiento', $tiposEquivalentes)
                            ->whereBetween('created_at', [$ventanaInicio, $ventanaFin]);

                        if ($row->id_socio === null) {
                            $yaExisteQuery->whereNull('id_socio');
                        } else {
                            $yaExisteQuery->where('id_socio', $row->id_socio);
                        }

                        if ($yaExisteQuery->exists()) {
                            $procesadosIds[$row->id_movimiento] = true;
                            continue;
                        }

                        $loteInsert[] = [
                            'tipo_movimiento'  => $tipoDestino,
                            'entidad_tipo'     => 'Locker',
                            'entidad_id'       => $entidadId,
                            'id_socio'         => $row->id_socio,
                            'socio_nombre'     => $socioNombre,
                            'id_usuario'       => $idUsuario,
                            'usuario_nombre'   => mb_substr($usuarioNombre, 0, 255),
                            'departamento'     => 'LOC',
                            'origen'           => 'MANUAL',
                            'datos_anteriores' => $datosAnteriores !== null ? json_encode($datosAnteriores, JSON_UNESCAPED_UNICODE) : null,
                            'datos_nuevos'     => $datosNuevos !== null ? json_encode($datosNuevos, JSON_UNESCAPED_UNICODE) : null,
                            'descripcion'      => $row->observaciones,
                            'created_at'       => $fechaEvento,
                            'updated_at'       => $row->updated_at ?? $fechaEvento,
                        ];

                        $procesadosIds[$row->id_movimiento] = true;
                    }

                    if (!empty($loteInsert)) {
                        DB::table('movimientos_auditoria')->insert($loteInsert);
                    }
                }, 'id_movimiento');
        }

        Schema::dropIfExists('movimiento_locker');
    }

    /**
     * Restaura únicamente la estructura de la tabla movimiento_locker (sin revertir el backfill).
     */
    public function down(): void
    {
        if (!Schema::hasTable('movimiento_locker')) {
            Schema::create('movimiento_locker', function (Blueprint $table) {
                $table->id('id_movimiento');

                $table->unsignedBigInteger('id_locker');
                $table->foreign('id_locker')
                    ->references('id_locker')
                    ->on('locker')
                    ->onDelete('cascade');

                $table->unsignedInteger('id_socio')->nullable();
                $table->foreign('id_socio')
                    ->references('id')
                    ->on('socios')
                    ->onDelete('set null');
                $table->string('nombre', 255)->nullable();

                $table->enum('tipo_movimiento', [
                    'ASIGNACION',
                    'BAJA',
                    'ASIGNACION_TRANSFERENCIA',
                    'BAJA_TRANSFERENCIA',
                    'ASIGNACION_MANTENIMIENTO',
                    'BAJA_MANTENIMIENTO',
                ]);

                $table->dateTime('fecha_movimiento')->useCurrent();
                $table->string('usuario_sistema', 50);
                $table->text('observaciones')->nullable();
                $table->timestamps();

                $table->index('id_locker');
            });
        }
    }
};
