<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('horarios', function (Blueprint $table) {
            // Salir este número de minutos (o más) antes de la hora de salida marca "salida temprana" (0 = no aplica)
            $table->unsignedSmallInteger('minutos_salida_temprana')->default(1)->after('minutos_para_falta');
            // Salir este número de minutos (o más) antes cuenta como falta (0 = no aplica)
            $table->unsignedSmallInteger('minutos_salida_falta')->default(60)->after('minutos_salida_temprana');
        });

        Schema::table('asistencias', function (Blueprint $table) {
            $table->boolean('salida_temprana')->default(false)->after('falta_por_retardo');
            $table->boolean('falta_por_salida')->default(false)->after('salida_temprana');
        });
    }

    public function down(): void
    {
        Schema::table('asistencias', fn (Blueprint $t) => $t->dropColumn(['salida_temprana', 'falta_por_salida']));
        Schema::table('horarios', fn (Blueprint $t) => $t->dropColumn(['minutos_salida_temprana', 'minutos_salida_falta']));
    }
};
