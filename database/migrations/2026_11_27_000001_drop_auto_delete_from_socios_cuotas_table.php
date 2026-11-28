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
        if (!Schema::hasTable('socios_cuotas')) {
            return;
        }

        if (Schema::hasColumn('socios_cuotas', 'auto_delete')) {
            Schema::table('socios_cuotas', function (Blueprint $table) {
                $table->dropColumn('auto_delete');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('socios_cuotas')) {
            return;
        }

        if (!Schema::hasColumn('socios_cuotas', 'auto_delete')) {
            Schema::table('socios_cuotas', function (Blueprint $table) {
                $table->boolean('auto_delete')->default(false)->after('id_cuota');
            });
        }
    }
};
