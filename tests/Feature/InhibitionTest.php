<?php

namespace Tests\Feature;

use App\Enums\Inhibition;
use App\Enums\PlantStatus;
use App\Enums\VariableState;
use App\Models\AlarmEvent;
use App\Models\Gateway;
use App\Models\PlantVariableState;
use App\Models\Variable;
use App\Services\Panel\PlantPresenter;
use App\Services\Telemetry\InhibitionRules;
use App\Services\Telemetry\TelemetryIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InhibitionTest extends TestCase
{
    use RefreshDatabase;

    private TelemetryIngestor $ingestor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingestor = app(TelemetryIngestor::class);
    }

    private function state($plant, string $key): ?PlantVariableState
    {
        return PlantVariableState::where('plant_id', $plant->id)->where('variable_id', Variable::where('key', $key)->value('id'))->first();
    }

    private function send(Gateway $gateway, CarbonImmutable $at, array $values, array $signals = [], array $producing = ['lavadora' => true, 'llenadora' => true]): void
    {
        $this->ingestor->telemetry($gateway, json_encode([
            'ts' => $at->getTimestampMs(),
            'producing' => $producing,
            'signals' => $signals,
            'values' => $values,
        ]), $at);
    }

    public function test_matrix_rules(): void
    {
        $rules = new InhibitionRules;
        $ok = ['alkaline' => 8.5, 'temperature' => 61.0, 'chlorine' => 1.2, 'chlorine_dioxide' => 0.2, 'peracetic' => 260];
        $flows = ['flow_chlorine' => true, 'flow_chlorine_dioxide' => true, 'flow_peracetic' => true, 'level_hot_water' => true];
        $detect = fn (string $key, array $values = [], array $signals = []) => $rules->detect($key, array_merge($ok, $values), array_merge($flows, $signals));

        foreach (array_keys($ok) as $key) {
            $this->assertNull($detect($key), "{$key} en condiciones normales");
        }

        $this->assertSame(Inhibition::NivelBajoTanque, $detect('alkaline', [], ['level_hot_water' => false]));             // 01
        $this->assertSame(Inhibition::NivelBajoTanque, $detect('temperature', [], ['level_hot_water' => false]));
        $this->assertSame(Inhibition::SinFlujoCloro, $detect('chlorine', ['chlorine' => 0], ['flow_chlorine' => false]));  // 02
        $this->assertSame(Inhibition::SinFlujoDioxido, $detect('chlorine_dioxide', [], ['flow_chlorine_dioxide' => false])); // 03
        $this->assertSame(Inhibition::SinFlujoPeracetico, $detect('peracetic', [], ['flow_peracetic' => false]));        // 04
        $this->assertSame(Inhibition::CloroError, $detect('chlorine', ['chlorine' => 5.3]));                              // 05
        $this->assertSame(Inhibition::DioxidoError, $detect('chlorine_dioxide', ['chlorine_dioxide' => 6]));              // 06
        $this->assertSame(Inhibition::PeraceticoError, $detect('peracetic', ['peracetic' => 2500]));                      // 07
        $this->assertSame(Inhibition::ConductividadError, $detect('alkaline', ['alkaline' => 20.5]));                     // 08
        $this->assertSame(Inhibition::TemperaturaError, $detect('temperature', ['temperature' => 100]));                  // 09
        $this->assertSame(Inhibition::CloroFueraEscala, $detect('chlorine', ['chlorine' => 5]));                          // 10
        $this->assertSame('Sin comunicación', Inhibition::CloroFueraEscala->status());
        $this->assertSame(Inhibition::DioxidoFueraEscala, $detect('chlorine_dioxide', ['chlorine_dioxide' => 5.0]));      // 11
        $this->assertSame(Inhibition::PeraceticoFueraEscala, $detect('peracetic', ['peracetic' => 2000]));                // 12
        $this->assertSame(Inhibition::ConductividadFueraEscala, $detect('alkaline', ['alkaline' => 20]));                 // 13
        $this->assertSame(Inhibition::SensorConductividad, $detect('alkaline', ['alkaline' => 0]));                       // 14
        $this->assertSame(Inhibition::SensorTemperatura, $detect('temperature', ['temperature' => 0, 'alkaline' => 20])); // 15
        $this->assertSame(Inhibition::SensorTemperatura, $detect('alkaline', ['temperature' => 0, 'alkaline' => 20]), 'gana sobre fuera de escala');

        // Acumulativa: sin agua en el tanque, lo demás no importa.
        $this->assertSame(Inhibition::NivelBajoTanque, $detect('alkaline', ['alkaline' => 0], ['level_hot_water' => false]));
        $this->assertSame(Inhibition::SinFlujoCloro, $detect('chlorine', ['chlorine' => 5], ['flow_chlorine' => false]));
        // Temperatura en 0 con la conductividad normal no es la regla 15.
        $this->assertNull($detect('temperature', ['temperature' => 0]));
        // Sin la señal (planta sin ese sensor) no se inhibe por flujo; el nivel se da por correcto.
        $this->assertNull($rules->detect('chlorine', ['chlorine' => 0], []));
        $this->assertSame(Inhibition::SensorConductividad, $rules->detect('alkaline', ['alkaline' => 0], []));
    }

    public function test_no_flow_while_producing_is_its_own_alarm_and_stays_out_of_charts(): void
    {
        [$plant, $gateway] = $this->makePlant();
        $t = CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC');
        $chlorine = Variable::where('key', 'chlorine')->value('id');

        // Sin flujo en la celda el cloro marca 0: alarma por la condición, no por el setpoint.
        $this->send($gateway, $t, ['chlorine' => 0], ['flow_chlorine' => false]);
        $state = $this->state($plant, 'chlorine');
        $this->assertSame(VariableState::Alarma, $state->state);
        $this->assertSame(Inhibition::SinFlujoCloro, $state->inhibition);
        $event = AlarmEvent::sole();
        $this->assertSame(Inhibition::SinFlujoCloro, $event->inhibition);
        $this->assertSame(PlantStatus::Alarma, $plant->fresh()->status);

        // La lectura se guarda marcada, pero no entra al promedio horario ni a los gráficos.
        $this->assertSame(Inhibition::SinFlujoCloro->value, (int) DB::table('readings')->where('variable_id', $chlorine)->value('inhibition'));
        $this->assertSame(0, DB::table('readings_hourly')->where('variable_id', $chlorine)->count());

        $presenter = app(PlantPresenter::class);
        $card = collect($presenter->variables($plant))->firstWhere('key', 'chlorine');
        $this->assertSame(['number' => 2, 'status' => 'Sin medición'], array_intersect_key($card['inhibition'], ['number' => 0, 'status' => 0]));
        $this->assertSame('Ausencia de flujo en celda de cloro', $presenter->events($plant, $t)[0]['inhibition']['description']);
        $banner = $presenter->banner($plant->fresh(), $presenter->variables($plant), []);
        $this->assertSame('chlorine', $banner['variable']);

        // Vuelve el flujo con cloro presente: se cierra la alarma y la variable queda normal.
        $this->send($gateway, $t->addMinutes(5), ['chlorine' => 1.4], ['flow_chlorine' => true]);
        $state = $this->state($plant, 'chlorine');
        $this->assertSame(VariableState::Ok, $state->state);
        $this->assertNull($state->inhibition);
        $this->assertTrue($event->fresh()->ended_at->equalTo($t->addMinutes(5)));
        $this->assertSame(1, DB::table('readings_hourly')->where('variable_id', $chlorine)->count());
        $this->assertSame(PlantStatus::Conforme, $plant->fresh()->status);
    }

    public function test_condition_replaces_the_setpoint_alarm_and_back(): void
    {
        [$plant, $gateway] = $this->makePlant();
        $t = CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC');

        // Temperatura baja: alarma por setpoint.
        $this->send($gateway, $t, ['temperature' => 20.0, 'alkaline' => 8]);
        $setpointEvent = AlarmEvent::sole();
        $this->assertNull($setpointEvent->inhibition);

        // Se vacía el tanque: la alarma por setpoint se cierra y empieza la de la condición.
        $this->send($gateway, $t->addMinutes(5), ['temperature' => 20.0, 'alkaline' => 8], ['level_hot_water' => false]);
        $this->assertTrue($setpointEvent->fresh()->ended_at->equalTo($t->addMinutes(5)));
        $this->assertSame(Inhibition::NivelBajoTanque, AlarmEvent::where('variable_id', Variable::where('key', 'temperature')->value('id'))->latest('id')->first()->inhibition);

        // Mientras dura la condición no se abren más eventos.
        $this->send($gateway, $t->addMinutes(10), ['temperature' => 18.0, 'alkaline' => 8], ['level_hot_water' => false]);
        $this->assertSame(3, AlarmEvent::count(), 'temperatura por setpoint + temperatura y conductividad por nivel bajo');

        // Vuelve el nivel con la temperatura todavía baja: otra vez alarma por setpoint.
        $this->send($gateway, $t->addMinutes(15), ['temperature' => 20.0, 'alkaline' => 8], ['level_hot_water' => true]);
        $last = AlarmEvent::where('variable_id', Variable::where('key', 'temperature')->value('id'))->latest('id')->first();
        $this->assertNull($last->inhibition);
        $this->assertNull($last->ended_at);
        $this->assertTrue($last->started_at->equalTo($t->addMinutes(15)));
        $this->assertSame(4, AlarmEvent::count());
        $this->assertSame(0, AlarmEvent::whereNotNull('inhibition')->whereNull('ended_at')->count());
    }

    public function test_stopped_equipment_shows_the_condition_without_alarm(): void
    {
        [$plant, $gateway] = $this->makePlant();
        $t = CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC');
        $stopped = ['lavadora' => false, 'llenadora' => true];

        $this->send($gateway, $t, ['chlorine' => 0, 'temperature' => 60.0], ['flow_chlorine' => false], $stopped);

        $this->assertSame(0, AlarmEvent::count());
        $this->assertSame(1, DB::table('readings')->where('variable_id', Variable::where('key', 'chlorine')->value('id'))->where('stopped', true)->count());
        $this->assertSame(PlantStatus::Conforme, $plant->fresh()->status);
        $card = collect(app(PlantPresenter::class)->variables($plant))->firstWhere('key', 'chlorine');
        $this->assertSame('ok', $card['state']);
        $this->assertSame('Lavadora', $card['stoppedEquipment']);
        $this->assertSame(2, $card['inhibition']['number']);
        $this->assertNull(collect(app(PlantPresenter::class)->variables($plant))->firstWhere('key', 'temperature')['inhibition']);

        // Vuelve el flujo con la lavadora todavía parada: la marca se va.
        $this->send($gateway, $t->addMinutes(1), ['chlorine' => 1], ['flow_chlorine' => true], $stopped);
        $this->assertNull($this->state($plant, 'chlorine')->inhibition);

        // Arranca la lavadora sin flujo: ahora sí alarma.
        $this->send($gateway, $t->addMinutes(2), ['chlorine' => 0], ['flow_chlorine' => false]);
        $this->assertSame(Inhibition::SinFlujoCloro, AlarmEvent::sole()->inhibition);
    }

    public function test_exemys_sync_reads_the_condition_inputs(): void
    {
        config([
            'telemetry.exemys.unit_id' => 77,
            'telemetry.exemys.username' => 'u',
            'telemetry.exemys.password' => 'p',
            'telemetry.exemys.data_from' => null,
            'telemetry.exemys.io_map' => [1 => 'peracetic'],
            'telemetry.exemys.cip_map' => [],
            'telemetry.exemys.production_map' => [4 => 'lavadora'],
            'telemetry.exemys.signal_map' => [9 => 'flow_peracetic'],
        ]);
        $this->seed(\Database\Seeders\VariableSeeder::class);

        Http::fake([
            '*historyValues.php*' => ['unitID' => 77, 'unitDesc' => 'GRD', 'ios' => [], 'records' => []],
            '*currentValues.php*' => ['unitID' => 77, 'unitDesc' => 'GRD', 'linkState' => 1, 'lastReport' => '00:00:10', 'ios' => [
                ['id' => 1, 'desc' => 'Acido Peracetico', 'val' => '0', 'unit' => ''],
                ['id' => 4, 'desc' => 'Lavadora', 'val' => 'ON', 'unit' => ''],
                ['id' => 9, 'desc' => 'Sensor de Flujo Peracetic', 'val' => 'OFF', 'unit' => ''],
            ]],
        ]);

        $this->artisan('exemys:sync')->assertSuccessful();
        $plant = Gateway::where('serial', 'EXEMYS-77')->sole()->plant;
        $this->assertSame(Inhibition::SinFlujoPeracetico, $this->state($plant, 'peracetic')->inhibition);
        $this->assertSame(Inhibition::SinFlujoPeracetico, AlarmEvent::sole()->inhibition);
    }

    public function test_a_sensor_that_stops_reporting_is_not_connected_and_does_not_alarm(): void
    {
        config([
            'telemetry.exemys.unit_id' => 77,
            'telemetry.exemys.username' => 'u',
            'telemetry.exemys.password' => 'p',
            'telemetry.exemys.data_from' => null,
            'telemetry.exemys.io_map' => [1 => 'peracetic', 2 => 'temperature'],
            'telemetry.exemys.cip_map' => [],
            'telemetry.exemys.production_map' => [],
            'telemetry.exemys.signal_map' => [],
        ]);
        $this->seed(\Database\Seeders\VariableSeeder::class);

        $peracetic = '0';
        Http::fake([
            '*historyValues.php*' => ['unitID' => 77, 'unitDesc' => 'GRD', 'ios' => [], 'records' => []],
            '*currentValues.php*' => function () use (&$peracetic) {
                return Http::response(['unitID' => 77, 'unitDesc' => 'GRD', 'linkState' => 1, 'lastReport' => '00:00:00', 'ios' => [
                    ['id' => 1, 'desc' => 'Acido Peracetico', 'val' => $peracetic, 'unit' => ''],
                    ['id' => 2, 'desc' => 'Temperatura', 'val' => '70', 'unit' => ''],
                ]]);
            },
        ]);

        $this->artisan('exemys:sync')->assertSuccessful();
        $plant = Gateway::where('serial', 'EXEMYS-77')->sole()->plant;
        $this->assertSame('alarma', $plant->fresh()->status->value);

        // Un error de lectura suelto no borra nada; pasado el margen, el sensor se da por no conectado.
        $peracetic = '2147483647';
        $this->travel(2)->minutes();
        $this->artisan('exemys:sync')->assertSuccessful();
        $this->assertSame('alarma', $plant->fresh()->status->value);

        $this->travel(15)->minutes();
        $this->artisan('exemys:sync')->assertSuccessful();
        $this->assertNotNull(AlarmEvent::sole()->ended_at);
        $this->assertSame('conforme', $plant->fresh()->status->value);
        $cards = collect(app(\App\Services\Panel\PlantPresenter::class)->variables($plant->fresh()))->keyBy('key');
        $this->assertNull($cards['peracetic']['value']);
        $this->assertEquals(70, $cards['temperature']['value']);
    }
}
