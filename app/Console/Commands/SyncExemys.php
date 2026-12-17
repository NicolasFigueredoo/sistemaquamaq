<?php

namespace App\Console\Commands;

use App\Models\Gateway;
use App\Models\Plant;
use App\Models\PlantSetpoint;
use App\Models\Variable;
use App\Services\Exemys\ExemysClient;
use App\Services\Exemys\SetpointWriter;
use App\Services\Telemetry\CipService;
use App\Services\Telemetry\GatewayPresence;
use App\Services\Telemetry\PlantStatusService;
use App\Services\Telemetry\TelemetryIngestor;
use App\Services\Telemetry\VariableEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Trae los datos de la unidad Exemys y los guarda como lecturas de su planta, por el mismo
 * TelemetryIngestor que usan los gateways MQTT (alarmas, promedios horarios y estado incluidos).
 *
 * Los canales de cip_map son las marcas de etapa del PLC: cada cambio 0/1 alimenta CipService::signal().
 * Los de production_map dicen si cada equipo está produciendo (ver ProductionService) y los de
 * signal_map, si hay flujo en las celdas y agua en el tanque (ver InhibitionRules). Con el equipo
 * en línea, además lleva los límites de la web a sus canales de escritura (ver SetpointWriter).
 *
 * Cada corrida: histórico desde la última lectura (la primera vez, EXEMYS_BACKFILL_DAYS días)
 * + valor actual. Pensado para correr cada minuto desde el scheduler.
 */
class SyncExemys extends Command
{
    public const GATEWAY_MODEL = 'Exemys';

    protected $signature = 'exemys:sync
        {--unit= : unitID de la plataforma (por defecto EXEMYS_UNIT_ID)}
        {--days= : Forzar histórico de los últimos N días}';

    protected $description = 'Sincroniza la unidad Exemys M2M con su planta del panel.';

    public function handle(TelemetryIngestor $ingestor, GatewayPresence $presence, PlantStatusService $status, CipService $cip, SetpointWriter $writer, VariableEvaluator $evaluator): int
    {
        $cfg = config('telemetry.exemys');
        $unitId = (int) ($this->option('unit') ?: $cfg['unit_id']);
        $map = $cfg['io_map'];
        $cipMap = $cfg['cip_map'] ?? [];

        if ($unitId <= 0 || (! $map && ! $cipMap)) {
            $this->error('Falta EXEMYS_UNIT_ID o el mapeo de canales (telemetry.exemys.io_map).');

            return self::FAILURE;
        }

        $gateway = $this->gateway($unitId, $cfg);
        $client = ExemysClient::fromConfig();
        $now = CarbonImmutable::now();

        try {
            $current = $client->currentValues($unitId);

            // ── Histórico: desde la última lectura guardada (con 1 h de solapamiento, los duplicados se descartan) ──
            $last = $gateway->plant->last_reading_at;
            $since = match (true) {
                (bool) $this->option('days') => $now->subDays((int) $this->option('days')),
                $last !== null => CarbonImmutable::parse($last)->subHour(),
                default => $now->subDays($cfg['backfill_days']),
            };
            // Lo anterior a esta fecha no es comparable (canales sin convertir): no se importa.
            if ($cfg['data_from']) {
                $since = $since->max(CarbonImmutable::parse($cfg['data_from'], config('telemetry.gateway_timezone')));
            }

            $history = $client->historyValues($unitId, $since, $now);
            $records = [];
            $cipChanges = 0;
            foreach ($history['records'] as $row) {
                $cipChanges += $this->cipSignals($cip, $gateway, $row['values'], $cipMap, $row['date'], $row['flagged']);
                // "*" = registro todavía abierto en Exemys: se toma en la próxima corrida.
                $records[] = $this->record($row['values'], $cfg, $row['date'], $row['flagged']);
            }
            // Con el equipo desconectado el histórico lo entrega la plataforma: no cuenta como señal de vida.
            // El histórico solo guarda los canales analógicos (sin "en producción" ni sensores de flujo):
            // se guarda para los gráficos, pero las alarmas salen únicamente del valor actual.
            $saved = $records ? $ingestor->telemetry($gateway, ['records' => $records], $now, $current['online'], evaluate: false) : 0;

            // ── Valor actual ──
            if ($current['online']) {
                $byIo = array_column($current['ios'], 'value', 'id');
                $at = $now->subSeconds($this->seconds($current['last_report']));
                $cipChanges += $this->cipSignals($cip, $gateway, $byIo, $cipMap, $at);
                $saved += $ingestor->telemetry($gateway, $this->record($byIo, $cfg, $at), $now);
                $silent = $this->dismissSilent($evaluator, $gateway->plant, $at);
                if ($cipChanges || $silent) {
                    $presence->seen($gateway->refresh(), $now);
                    $status->refresh($gateway->plant, $now);
                }
                $this->writeSetpoints($writer, $gateway->plant, $unitId, $byIo, $client);
            } else {
                $presence->offline($gateway->refresh(), $now->subSeconds($this->seconds($current['last_report'])));
                $status->refresh($gateway->plant, $now);
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s: %d registros históricos, %d lecturas nuevas, %d cambios de etapa CIP · equipo %s',
            $gateway->plant->name, count($records), $saved, $cipChanges, $current['online'] ? 'en línea' : 'desconectado',
        ));

        return self::SUCCESS;
    }

    /**
     * Sensor que dejó de informar con el equipo en línea: se descarta su último valor (y su alarma),
     * así la tarjeta queda en gris, "No conectado", y no cuenta para el estado de la planta. Se espera
     * el mismo margen que para dar por desconectado el equipo, para no reaccionar a un error de lectura suelto.
     *
     * @return int cuántas variables se descartaron
     */
    private function dismissSilent(VariableEvaluator $evaluator, Plant $plant, CarbonImmutable $at): int
    {
        $limit = $at->subMinutes($plant->settingsOrDefault()->offline_after_minutes ?? 10);
        $silent = $plant->variableStates()->where('last_measured_at', '<', $limit)->pluck('variable_id');
        foreach (Variable::whereIn('id', $silent)->get() as $variable) {
            $evaluator->dismiss($plant->id, $variable, $at);
        }

        return $silent->count();
    }

    /**
     * Límites de la web → canales de escritura del módulo (solo con EXEMYS_WRITE_SETPOINTS y el equipo
     * en línea). Un error acá no corta la sincronización de lecturas.
     */
    private function writeSetpoints(SetpointWriter $writer, Plant $plant, int $unitId, array $byIo, ExemysClient $client): void
    {
        if (! config('telemetry.exemys.write_setpoints')) {
            return;
        }

        try {
            foreach ($writer->sync($plant, $unitId, $byIo, $client) as $w) {
                $w['error']
                    ? $this->warn("No se pudo escribir {$w['value']} en {$w['channel']}: {$w['error']}")
                    : $this->line("Escrito {$w['value']} en {$w['channel']}");
            }
        } catch (Throwable $e) {
            $this->warn('Límites al módulo: '.$e->getMessage());
        }
    }

    /** Planta y gateway de la unidad; se crean la primera vez. */
    private function gateway(int $unitId, array $cfg): Gateway
    {
        $serial = "EXEMYS-{$unitId}";
        $gateway = Gateway::with('plant')->where('serial', $serial)->first();
        if ($gateway) {
            return $gateway;
        }

        $plant = Plant::firstOrCreate(
            ['code' => Str::slug($cfg['plant_name'])],
            ['name' => $cfg['plant_name'], 'location' => $cfg['plant_location'], 'active' => true],
        );
        $plant->settingsOrDefault();
        foreach (Variable::all() as $v) {
            PlantSetpoint::firstOrCreate(['plant_id' => $plant->id, 'variable_id' => $v->id], ['setpoint' => $v->default_setpoint, 'setpoint_high' => $v->default_setpoint_high]);
        }

        $this->info("Planta creada: {$plant->name} (/plantas/{$plant->code})");

        return Gateway::create(['plant_id' => $plant->id, 'serial' => $serial, 'model' => self::GATEWAY_MODEL])->load('plant');
    }

    /** Una muestra en el formato del TelemetryIngestor. */
    private function record(array $byIo, array $cfg, CarbonImmutable $at, array $skip = []): array
    {
        return [
            'ts' => $at->toIso8601String(),
            'values' => $this->mapValues($byIo, $cfg['io_map'], $skip),
            'producing' => array_map(fn (float $v) => $v >= 0.5, $this->mapValues($byIo, $cfg['production_map'] ?? [], $skip)),
            'signals' => array_map(fn (float $v) => $v >= 0.5, $this->mapValues($byIo, $cfg['signal_map'] ?? [], $skip)),
        ];
    }

    /** @return array<string, float> key del mapa => valor */
    private function mapValues(array $byIo, array $map, array $skip = []): array
    {
        $out = [];
        foreach ($map as $ioId => $key) {
            if (isset($byIo[$ioId]) && ! in_array($ioId, $skip, true)) {
                $out[$key] = $byIo[$ioId];
            }
        }

        return $out;
    }

    /** @return int cuántas marcas cambiaron algún ciclo */
    private function cipSignals(CipService $cip, Gateway $gateway, array $byIo, array $cipMap, CarbonImmutable $at, array $skip = []): int
    {
        $marks = [];
        foreach ($cipMap as $ioId => $target) {
            if (! isset($byIo[$ioId]) || in_array($ioId, $skip, true)) {
                continue;
            }
            [$equipment, $stage] = explode('.', $target, 2);
            $marks[] = ['equipment' => $equipment, 'stage' => $stage, 'on' => $byIo[$ioId] >= 0.5];
        }

        $modes = [];
        foreach (config('telemetry.exemys.cip_hold_map', []) as $ioId => $equipment) {
            if (isset($byIo[$ioId]) && ! in_array($ioId, $skip, true)) {
                $modes[$equipment] = $byIo[$ioId] >= 0.5;
            }
        }

        // Modo CIP: el que se enciende va antes que las etapas (para que un saneado que arranca en
        // la misma muestra cuente); el que se apaga, después (un enjuague final que termina en la
        // misma muestra cierra el ciclo como finalizado).
        $changes = 0;
        foreach (array_filter($modes) as $equipment => $on) {
            $changes += (int) $cip->hold($gateway, $equipment, true, $at);
        }
        $changes += $cip->signals($gateway, $marks, $at);
        foreach (array_keys(array_filter($modes, fn ($on) => ! $on)) as $equipment) {
            $changes += (int) $cip->hold($gateway, $equipment, false, $at);
        }

        return $changes;
    }

    private function seconds(string $hms): int
    {
        $parts = array_map('intval', explode(':', $hms));

        return count($parts) === 3 ? $parts[0] * 3600 + $parts[1] * 60 + $parts[2] : 0;
    }
}
