<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checadas', function (Blueprint $table) {
            // Las transacciones móviles (Hik-Connect) no vienen de un equipo: device_id queda vacío
            $table->dropForeign(['device_id']);
        });
        Schema::table('checadas', function (Blueprint $table) {
            $table->unsignedBigInteger('device_id')->nullable()->change();
            $table->foreign('device_id')->references('id')->on('devices')->cascadeOnDelete();
            $table->string('ubicacion')->nullable()->after('metodo');
        });
    }

    public function down(): void
    {
        Schema::table('checadas', function (Blueprint $table) {
            $table->dropForeign(['device_id']);
            $table->dropColumn('ubicacion');
        });
        \Illuminate\Support\Facades\DB::table('checadas')->whereNull('device_id')->delete();
        Schema::table('checadas', function (Blueprint $table) {
            $table->unsignedBigInteger('device_id')->nullable(false)->change();
            $table->foreign('device_id')->references('id')->on('devices')->cascadeOnDelete();
        });
    }
};
