<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lecturas con el equipo detenido: se guardan (valores y gráficos siguen funcionando) pero marcadas,
 * para que no disparen alarmas y el gráfico pinte ese tramo en gris. En los promedios horarios se
 * cuenta cuántas muestras de la hora fueron con el equipo detenido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('readings', function (Blueprint $table) {
            $table->boolean('stopped')->default(false);
        });
        Schema::table('readings_hourly', function (Blueprint $table) {
            $table->unsignedInteger('stopped_samples')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('readings', fn (Blueprint $table) => $table->dropColumn('stopped'));
        Schema::table('readings_hourly', fn (Blueprint $table) => $table->dropColumn('stopped_samples'));
    }
};
