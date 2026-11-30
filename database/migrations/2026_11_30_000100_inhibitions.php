<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Condiciones de inhibición (App\Enums\Inhibition, número de la matriz). La lectura inhibida se
 * guarda marcada pero no entra en los gráficos ni en los promedios horarios; la variable guarda la
 * condición activa y, si el equipo produce, la alarma la registra como motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('readings', function (Blueprint $table) {
            $table->unsignedTinyInteger('inhibition')->nullable();
        });
        Schema::table('plant_variable_states', function (Blueprint $table) {
            $table->unsignedTinyInteger('inhibition')->nullable();
            $table->dateTime('inhibited_since')->nullable();
        });
        Schema::table('alarm_events', function (Blueprint $table) {
            $table->unsignedTinyInteger('inhibition')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('readings', fn (Blueprint $table) => $table->dropColumn('inhibition'));
        Schema::table('plant_variable_states', fn (Blueprint $table) => $table->dropColumn(['inhibition', 'inhibited_since']));
        Schema::table('alarm_events', fn (Blueprint $table) => $table->dropColumn('inhibition'));
    }
};
