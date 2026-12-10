<?php

namespace App\Services\Telemetry;

use App\Models\ConnectionEvent;
use App\Models\Gateway;
use App\Models\MqttInbox;
use App\Models\PlantSetpoint;
use App\Models\Variable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Punto de entrada único de los datos del gateway, venga por MQTT o por HTTP.
 */
class TelemetryIngestor
{
    public function __construct(
        private PayloadParser $parser,
        private VariableEvaluator $evaluator,
        private PlantStatusService $status,
        private GatewayPresence $presence,
        private CipService $cip,
        private ProductionService $production,
        private InhibitionRules $inhibitions,
    ) {}

    /**
     * Mensaje MQTT crudo: lo guarda en mqtt_inbox, lo procesa y anota el resultado.
     * Topic: {prefix}/{serial}/{telemetry|cip|status}
     */
    public function handleMqtt(string $topic, string $payload, ?CarbonImmutable $receivedAt = null): MqttInbox
    {
        $receivedAt ??= CarbonImmutable::now();
        $parts = explode('/', trim($topic, '/'));
        $serial = $parts[count($parts) - 2] ?? null;
        $kind = $parts[count($parts) - 1] ?? null;

        $gateway = $serial ? Gateway::where('serial', $serial)->first() : null;

        $inbox = MqttInbox::create([
            'gateway_id' => $gateway?->id,
            'topic' => mb_substr($topic, 0, 255),
            'payload' => $payload,
            'received_at' => $receivedAt,
        ]);

        $this->process($inbox, $gateway, (string) $kind, $receivedAt);

        return $inbox;
    }

    /** Procesa (o reprocesa) un mensaje guardado en la bandeja. */
    public function process(MqttInbox $inbox, ?Gateway $gateway, string $kind, CarbonImmutable $receivedAt): void
    {
        try {
            if (! $gateway) {
                throw new InvalidArgumentException('Gateway no registrado para el topic '.$inbox->topic);
            }

            match ($kind) {
                'telemetry' => $this->telemetry($gateway, $inbox->payload, $receivedAt),
                'cip' => $this->cipCycle($gateway, $inbox->payload, $receivedAt),
                'status' => $this->statusMessage($gateway, $inbox->payload, $receivedAt),
                default => throw new InvalidArgumentException("Tipo de mensaje desconocido: {$kind}"),
            };

            $inbox->forceFill(['processed_at' => CarbonImmutable::now(), 'error' => null])->save();
        } catch (\Throwable $e) {
            $inbox->forceFill(['error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            Log::warning('telemetry: mensaje rechazado', ['inbox_id' => $inbox->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Lo que llega con un corte abierto (histórico del período desconectado) se guarda para los
     * gráficos, pero no se evalúa: durante un corte no se registran alarmas.
     *
     * La lectura bajo condición de inhibición se guarda marcada, pero no entra en los promedios ni
     * en los gráficos. Con el equipo detenido se guarda marcada (stopped): sigue en la tarjeta y en los
     * gráficos (en gris), pero no se compara con el setpoint ni dispara alarmas.
     *
     * Con $evaluate = false las lecturas se guardan pero no tocan alarmas ni el estado de las
     * variables: es para el histórico de Exemys, que no trae la señal "en producción" ni los
     * sensores de flujo y por lo tanto no se puede juzgar (las alarmas salen del valor actual).
     *
     * @param  bool  $linked  false si los datos vienen de la plataforma con el equipo desconectado
     * @param  bool  $evaluate  false para guardar sin evaluar alarmas
     * @return int cantidad de lecturas nuevas guardadas (los duplicados no cuentan)
     */
    public function telemetry(Gateway $gateway, mixed $payload, ?CarbonImmutable $receivedAt = null, bool $linked = true, bool $evaluate = true): int
    {
        $receivedAt ??= CarbonImmutable::now();
        $records = $this->parser->telemetry($payload, $receivedAt);

        return DB::transaction(function () use ($gateway, $records, $receivedAt, $linked, $evaluate) {
            $plant = $gateway->plant()->lockForUpdate()->firstOrFail();
            $judge = $evaluate && ! ConnectionEvent::where('gateway_id', $gateway->id)->whereNull('online_at')->exists();
            $variables = Variable::catalog();
            $setpoints = $this->setpointsFor($plant->id, $variables);
            $disinfectant = $plant->settingsOrDefault()->disinfectant;
            $inserted = 0;
            $latest = $plant->last_reading_at ? CarbonImmutable::parse($plant->last_reading_at) : null;

            foreach ($records as $record) {
                $measuredAt = $record['measured_at'];
                $stopped = $this->production->stopped($plant, $record['producing'], $measuredAt);

                $values = [];
                foreach ($record['values'] as $key => $value) {
                    $key = $key === Variable::DISINFECTANT_CHANNEL ? $disinfectant : $key;
                    if (in_array($key, Variable::DISINFECTANTS, true) && $key !== $disinfectant) {
                        continue; // la planta usa el otro desinfectante
                    }
                    $values[$key] = $value;
                }

                foreach ($values as $key => $value) {
                    $variable = $variables->get($key);
                    if (! $variable) {
                        continue; // variable desconocida: se ignora sin romper el resto del mensaje
                    }
                    $inhibition = $this->inhibitions->detect($key, $values, $record['signals'] ?? []);

                    $isStopped = in_array($variable->equipmentType(), $stopped, true);

                    $isNew = DB::table('readings')->insertOrIgnore([
                        'plant_id' => $plant->id,
                        'variable_id' => $variable->id,
                        'gateway_id' => $gateway->id,
                        'value' => $value,
                        'measured_at' => $measuredAt,
                        'received_at' => $receivedAt,
                        'inhibition' => $inhibition?->value,
                        'stopped' => $isStopped,
                    ]) > 0;

                    if (! $isNew) {
                        continue;
                    }

                    $inserted++;
                    if (! $inhibition) {
                        $this->addToHourly($plant->id, $variable->id, $measuredAt, $value, $isStopped);
                    }
                    if ($judge && $isStopped) {
                        // Equipo encendido sin producir: se muestra el valor y la condición, sin alarma.
                        $this->evaluator->mark($plant->id, $variable, $value, $inhibition, $measuredAt);
                    } elseif ($judge) {
                        $this->evaluator->evaluate($plant->id, $variable, $setpoints[$variable->id], $value, $measuredAt, $inhibition);
                    }
                }

                if (! $latest || $measuredAt->greaterThan($latest)) {
                    $latest = $measuredAt;
                }
            }

            if ($latest) {
                $plant->last_reading_at = $latest;
                $plant->save();
            }

            if ($linked) {
                $this->presence->seen($gateway, $receivedAt);
            }
            $this->status->refresh($plant, $receivedAt);

            return $inserted;
        });
    }

    public function cipCycle(Gateway $gateway, mixed $payload, ?CarbonImmutable $receivedAt = null): void
    {
        $receivedAt ??= CarbonImmutable::now();
        $data = $this->parser->cip($payload, $receivedAt);

        $this->cip->record($gateway, $data);
        $this->presence->seen($gateway, $receivedAt);
        $this->status->refresh($gateway->plant, $receivedAt);
    }

    /** Mensaje de presencia: "online" / "offline" (ideal como Last Will del gateway). */
    public function statusMessage(Gateway $gateway, mixed $payload, ?CarbonImmutable $receivedAt = null): void
    {
        $receivedAt ??= CarbonImmutable::now();
        $text = is_string($payload) ? trim($payload) : json_encode($payload);
        $decoded = is_string($payload) ? json_decode($payload, true) : $payload;
        $state = strtolower((string) (is_array($decoded) ? ($decoded['status'] ?? $decoded['state'] ?? '') : $text));

        if (in_array($state, ['offline', '0', 'false', 'disconnected'], true)) {
            $this->presence->offline($gateway, $gateway->last_seen_at ? CarbonImmutable::parse($gateway->last_seen_at) : $receivedAt);
        } else {
            $this->presence->seen($gateway, $receivedAt);
        }

        $this->status->refresh($gateway->plant, $receivedAt);
    }

    /**
     * @return array<int, PlantSetpoint> indexado por variable_id; crea los que falten con el valor por defecto.
     */
    public function setpointsFor(int $plantId, $variables): array
    {
        $existing = PlantSetpoint::where('plant_id', $plantId)->get()->keyBy('variable_id');
        $out = [];
        foreach ($variables as $variable) {
            $out[$variable->id] = $existing->get($variable->id) ?? PlantSetpoint::create([
                'plant_id' => $plantId,
                'variable_id' => $variable->id,
                'setpoint' => $variable->default_setpoint,
                'setpoint_high' => $variable->default_setpoint_high,
            ])->refresh();
        }

        return $out;
    }

    private function addToHourly(int $plantId, int $variableId, CarbonImmutable $measuredAt, float $value, bool $stopped = false): void
    {
        $hour = $measuredAt->startOfHour();
        $key = ['plant_id' => $plantId, 'variable_id' => $variableId, 'hour' => $hour];

        $row = DB::table('readings_hourly')->where($key)->lockForUpdate()->first();

        if (! $row) {
            DB::table('readings_hourly')->insert($key + [
                'avg_value' => $value, 'min_value' => $value, 'max_value' => $value, 'samples' => 1,
                'stopped_samples' => (int) $stopped,
            ]);

            return;
        }

        $samples = (int) $row->samples + 1;
        DB::table('readings_hourly')->where($key)->update([
            'avg_value' => round(((float) $row->avg_value * ($samples - 1) + $value) / $samples, 4),
            'min_value' => min((float) $row->min_value, $value),
            'max_value' => max((float) $row->max_value, $value),
            'samples' => $samples,
            'stopped_samples' => (int) $row->stopped_samples + (int) $stopped,
        ]);
    }
}
