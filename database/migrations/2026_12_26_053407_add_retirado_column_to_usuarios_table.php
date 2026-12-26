<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega la columna indexada `usuarios.retirado` y sincroniza el backfill desde `usuario_retirado`.
 *
 * Nota operativa (multi-BD `sgn{YYYY}` y colas): ejecutar en todos los esquemas `sgn{YYYY}`
 * activos e históricos dentro de ventana de mantenimiento (o re-ejecutar el backfill tras el deploy)
 * y reiniciar los workers con `php artisan queue:restart`. Ver `docs/despliegue-b5-usuario-retirado.md`.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('usuarios', 'retirado')) {
            Schema::table('usuarios', function (Blueprint $table) {
                $table->boolean('retirado')->default(false)->after('password_hash');
                $table->index('retirado', 'usuarios_retirado_index');
            });
        }

        if (Schema::hasTable('usuario_retirado')) {
            DB::table('usuario_retirado')
                ->distinct()
                ->pluck('usuario_id')
                ->chunk(500)
                ->each(function ($usuarioIds): void {
                    DB::table('usuarios')
                        ->whereIn('id', $usuarioIds->all())
                        ->update(['retirado' => true]);
                });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('usuarios', 'retirado')) {
            return;
        }

        if (Schema::hasTable('usuario_retirado')) {
            $retiradosSinRegistro = DB::table('usuarios')
                ->where('retirado', true)
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('usuario_retirado')
                        ->whereColumn('usuario_retirado.usuario_id', 'usuarios.id');
                })
                ->pluck('id');

            if ($retiradosSinRegistro->isNotEmpty()) {
                $now = now();
                $rows = $retiradosSinRegistro->map(static fn ($id): array => [
                    'usuario_id' => $id,
                    'motivo_retiro' => ' ',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('usuario_retirado')->insertOrIgnore($chunk);
                }
            }
        }

        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropIndex('usuarios_retirado_index');
            $table->dropColumn('retirado');
        });
    }
};
