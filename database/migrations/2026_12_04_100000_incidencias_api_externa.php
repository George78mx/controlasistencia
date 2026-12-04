<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "tipo" del JSON externo (Permiso, Vacaciones...). "tipo_nombre" se compara con nombre.
        Schema::table('tipos_incidencia', function (Blueprint $table) {
            $table->string('categoria', 100)->nullable()->after('clave');
        });

        Schema::table('incidencias', function (Blueprint $table) {
            $table->string('origen', 10)->default('manual')->after('user_id'); // manual | api
            $table->string('externo_id', 64)->nullable()->after('origen');      // folio en el sistema externo
            $table->string('externo_estado', 30)->nullable()->after('externo_id');
            $table->timestamp('sincronizada_at')->nullable()->after('externo_estado');
            $table->unique(['origen', 'externo_id']);
        });
    }

    public function down(): void
    {
        Schema::table('incidencias', function (Blueprint $table) {
            $table->dropUnique(['origen', 'externo_id']);
            $table->dropColumn(['origen', 'externo_id', 'externo_estado', 'sincronizada_at']);
        });
        Schema::table('tipos_incidencia', fn (Blueprint $t) => $t->dropColumn('categoria'));
    }
};
