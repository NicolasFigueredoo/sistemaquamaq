<?php

namespace App\Services\Exemys;

use App\Models\Plant;
use App\Models\Variable;
use App\Services\Telemetry\TelemetryIngestor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lleva los límites de alarma configurados en la web a los canales de escritura del módulo Exemys
 * (telemetry.exemys.setpoint_out_map), para que la pantalla local del PLC use los mismos valores.
 *
 * Compara contra lo que el módulo informa en currentValues y escribe solo los canales que difieren:
 * un cambio en la web llega en la siguiente sincronización, y si el módulo estaba desconectado o el
 * PLC se reinició, se repone solo. Un canal que no toma el valor (escala mal configurada, PLC que
 * redondea) no se reescribe en cada corrida: se reintenta recién pasada una hora.
 */
class SetpointWriter
{
    private const RETRY_MINUTES = 60;

    public function __construct(private readonly TelemetryIngestor $ingestor) {}

    /**
     * Valor que corresponde a cada canal según la configuración de la planta.
     *
     * @return array<int, array{channel: string, source: string, scale?: int, label: string, value: ?float, decimals: int}>
     */
    public function desired(Plant $plant): array
    {
        $catalog = Variable::catalog();
        $settings = $plant->settingsOrDefault();
        $setpoints = $this->ingestor->setpointsFor($plant->id, $catalog);

        $out = [];
        foreach (config('telemetry.exemys.setpoint_out_map', []) as $ioId => $target) {
            $source = $target['source'];

            if ($source === 'cip_period_days') {
                $out[$ioId] = $target + ['label' => 'Periodicidad CIP (días)', 'value' => (float) $settings->cip_period_days, 'decimals' => 0];

                continue;
            }

            $high = str_ends_with($source, '_high');
            $key = $high ? substr($source, 0, -5) : $source;
            if ($key === Variable::DISINFECTANT_CHANNEL) {
                $key = $settings->disinfectant;
            }
            $variable = $catalog->get($key);

            $out[$ioId] = $target + ($variable
                ? $this->limit($variable, $setpoints[$variable->id], $high)
                : ['label' => "¿{$source}?", 'value' => null, 'decimals' => 2]);
        }

        return $out;
    }

    /** @return array{label: string, value: ?float, decimals: int} */
    private function limit(Variable $variable, $setpoint, bool $high): array
    {
        $value = $high ? $setpoint->setpoint_high : $setpoint->setpoint;
        $decimals = (int) $variable->decimals;

        return [
            'label' => $variable->name.($high ? ' (máximo)' : ' (mínimo)'),
            'value' => $value === null ? null : round((float) $value, $decimals),
            'decimals' => $decimals,
        ];
    }

    /**
     * Escribe los canales cuyo valor en el módulo no coincide con la web.
     *
     * @param  array<int, ?float>  $current  ioID => valor actual informado por el módulo
     * @return list<array{channel: string, value: float, error: ?string}> escrituras intentadas
     */
    public function sync(Plant $plant, int $unitId, array $current, ExemysClient $client, bool $force = false): array
    {
        $done = [];
        foreach ($this->desired($plant) as $ioId => $row) {
            if ($row['value'] === null) {
                continue;
            }
            $now = $this->fromModule($row, $current[$ioId] ?? null);
            if (! $force && $now !== null && $this->same($now, $row['value'], $row['decimals'])) {
                continue;
            }

            // Ya se mandó este mismo valor hace poco y el módulo no lo refleja: no insistir cada minuto.
            $cacheKey = "exemys:setpoint:{$unitId}:{$row['channel']}";
            if (! $force && Cache::get($cacheKey) === $row['value']) {
                continue;
            }

            $error = null;
            try {
                $client->setValue($unitId, $row['channel'], round($row['value'] * ($row['scale'] ?? 1)));
            } catch (Throwable $e) {
                $error = $e->getMessage();
                Log::warning("Exemys: no se pudo escribir {$row['label']} en {$row['channel']}: {$error}");
            }
            Cache::put($cacheKey, $row['value'], now()->addMinutes(self::RETRY_MINUTES));
            $done[] = ['channel' => $row['channel'], 'value' => $row['value'], 'error' => $error];
        }

        return $done;
    }

    /** Valor leído del módulo llevado a la unidad de la web (deshace la escala del canal). */
    public function fromModule(array $row, ?float $raw): ?float
    {
        return $raw === null ? null : $raw / ($row['scale'] ?? 1);
    }

    private function same(float $a, float $b, int $decimals): bool
    {
        return abs($a - $b) < 0.5 * 10 ** -max($decimals, 0);
    }
}
