<?php

namespace App\Services\Panel;

use App\Enums\CipStatus;
use App\Enums\PlantStatus;
use App\Enums\VariableState;
use App\Models\AlarmEvent;
use App\Models\CipCycle;
use App\Models\Plant;
use App\Models\User;
use App\Models\Variable;
use App\Services\Telemetry\CipService;
use App\Services\Telemetry\TelemetryIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Arma los datos que consumen las pantallas Vue. Las fechas viajan como epoch en ms
 * y el frontend las formatea en la zona horaria del panel.
 */
class PlantPresenter
{
    public function __construct(private CipService $cip, private TelemetryIngestor $ingestor) {}

    public static function ms($date): ?int
    {
        return $date ? CarbonImmutable::parse($date)->getTimestampMs() : null;
    }

    public function summary(Plant $plant): array
    {
        return [
            'code' => $plant->code,
            'name' => $plant->name,
            'location' => $plant->location,
            'status' => $plant->status->value,
            'lastReadingAt' => self::ms($plant->last_reading_at),
        ];
    }

    public function variables(Plant $plant): array
    {
        $variables = Variable::catalog();
        $setpoints = $this->ingestor->setpointsFor($plant->id, $variables);
        $states = $plant->variableStates()->get()->keyBy('variable_id');
        $disinfectant = $plant->settingsOrDefault()->disinfectant;
        $visible = $variables->reject(fn (Variable $v) => in_array($v->key, Variable::DISINFECTANTS, true) && $v->key !== $disinfectant);
        $stopped = $plant->equipment()->where('producing', false)->pluck('name', 'type');

        return $visible->values()->map(function (Variable $v) use ($setpoints, $states, $stopped) {
            $state = $states->get($v->id);

            return [
                'key' => $v->key,
                'name' => $v->name,
                'shortName' => $v->short_name,
                'alertName' => $v->alert_name,
                'unit' => $v->unit,
                'decimals' => $v->decimals,
                'kind' => $v->kind,
                'rule' => $v->rule,
                'setpoint' => $setpoints[$v->id]->setpoint,
                'setpointHigh' => $setpoints[$v->id]->setpoint_high,
                'setpointMin' => $v->setpoint_min,
                'setpointMax' => $v->setpoint_max,
                'chartMin' => $v->chart_min,
                'chartMax' => $v->chart_max,
                'chartColor' => $v->chart_color,
                'sort' => $v->sort,
                'chartSort' => $v->chart_sort,
                'state' => $state?->state->value ?? 'ok',
                'value' => $state?->last_value,
                'measuredAt' => self::ms($state?->last_measured_at),
                'outSince' => self::ms($state?->out_since),
                'stoppedEquipment' => $stopped->get($v->equipmentType()),
                'equipment' => ucfirst($v->equipmentType()),
                'inhibition' => $state?->inhibition
                    ? $state->inhibition->toArray() + ['since' => self::ms($state->inhibited_since)]
                    : null,
            ];
        })->all();
    }

    /**
     * Banner de desvío (amarillo/rojo/gris) igual al de la maqueta.
     *
     * @param  array<int, array>  $variables  salida de variables()
     * @param  array<int, array>  $cip  salida de cipStatus()
     */
    public function banner(Plant $plant, array $variables, array $cip): ?array
    {
        if ($plant->status === PlantStatus::Conforme) {
            return null;
        }

        if ($plant->status === PlantStatus::SinConexion) {
            return ['kind' => 'offline', 'variable' => null, 'lastReadingAt' => self::ms($plant->last_reading_at)];
        }

        $kind = $plant->status === PlantStatus::Alarma ? 'alarm' : 'warning';
        $expiredRank = PlantStatus::from(config('telemetry.cip.expired_plant_status', 'alarma'))->rank();

        // Causa que explica el estado de la planta: la de mayor severidad (a igualdad, primero las variables).
        $causes = collect();
        foreach ($variables as $v) {
            if ($v['state'] !== VariableState::Ok->value) {
                $rank = $v['state'] === VariableState::Alarma->value ? PlantStatus::Alarma->rank() : PlantStatus::Atencion->rank();
                $causes->push(['rank' => $rank, 'order' => 0, 'variable' => $v['key'], 'cip' => null]);
            }
        }
        foreach ($cip as $c) {
            $rank = match ($c['status']) {
                CipStatus::Vencido->value => $expiredRank,
                CipStatus::Proximo->value => PlantStatus::Atencion->rank(),
                default => null,
            };
            if ($rank !== null) {
                $causes->push(['rank' => $rank, 'order' => 1, 'variable' => null, 'cip' => $c]);
            }
        }

        $cause = $causes->sortBy([['rank', 'desc'], ['order', 'asc']])->first();

        return ['kind' => $kind, 'variable' => $cause['variable'] ?? null, 'cip' => $cause['cip'] ?? null];
    }

    public function cipStatus(Plant $plant, CarbonImmutable $now): array
    {
        $settings = $plant->settingsOrDefault();
        $equipment = $plant->equipment()->with('lastCompleteCycle')->orderBy('type')->get();
        $running = $this->cip->running($equipment->pluck('id')->all());

        return $equipment->map(function ($e) use ($settings, $now, $running) {
            $s = $this->cip->statusFor($e, $settings, $now);
            $r = $running[$e->id] ?? null;

            return [
                'type' => $e->type,
                'name' => $e->name,
                'status' => $s['status']->value,
                'statusLabel' => $s['status']->label(),
                'lastCompleteAt' => self::ms($s['last_complete_at']),
                'dueAt' => self::ms($s['due_at']),
                'running' => $r ? ['label' => CipCycle::STAGE_LABELS[$r['stage']], 'since' => self::ms($r['since'])] : null,
            ];
        })->values()->all();
    }

    /**
     * Rangos de los gráficos: [duración, tamaño del promedio en minutos (0 = lecturas crudas), hueco que corta la línea].
     * 1 día va con lecturas crudas: un promedio de 10 minutos que junta el arranque o la parada del equipo
     * queda debajo del límite aunque las lecturas estuvieran arriba.
     */
    private const RANGES = [
        '1h' => ['1 hour', 0, 15],
        '1d' => ['1 day', 0, 30],
        '7d' => ['7 days', 60, 180],
        '30d' => ['30 days', 60, 180],
    ];

    /**
     * Series de los gráficos por rango. 1 h y 1 día son las lecturas crudas; 7 y 30 días, los promedios horarios.
     * Cada punto es [epoch ms, valor, detenido]: detenido = 1 si en ese tramo el equipo de la variable
     * estaba encendido sin producir (la mayoría de las muestras); el gráfico lo pinta en gris.
     *
     * @return array{ranges: array<string, array{from: int, to: int, gap: int, series: array<string, list<array{0: int, 1: float, 2: int}>>}>}
     */
    public function series(Plant $plant, CarbonImmutable $now): array
    {
        $now = $now->utc();
        $charted = Variable::query()->whereNotNull('chart_sort')->orderBy('chart_sort')->get();
        $keys = $charted->pluck('key', 'id');

        $raw = DB::table('readings')
            ->where('plant_id', $plant->id)
            ->whereIn('variable_id', $keys->keys())
            ->where('measured_at', '>=', $now->subDay())
            ->whereNull('inhibition') // lectura no confiable: no se grafica
            ->orderBy('measured_at')
            ->get(['variable_id', 'measured_at as at', 'value', 'stopped']);

        $hourly = DB::table('readings_hourly')
            ->where('plant_id', $plant->id)
            ->whereIn('variable_id', $keys->keys())
            ->where('hour', '>=', $now->subDays(30)->startOfHour())
            ->orderBy('hour')
            ->get(['variable_id', 'hour as at', 'avg_value as value', 'samples', 'stopped_samples']);

        $ranges = [];
        foreach (self::RANGES as $name => [$length, $bucketMin, $gapMin]) {
            $from = $now->sub($length)->getTimestampMs();
            $series = $this->bucketize($bucketMin === 60 ? $hourly : $raw, $keys, $from, $bucketMin);
            foreach ($charted as $v) {
                $series[$v->key] ??= [];
            }

            $ranges[$name] = ['from' => $from, 'to' => $now->getTimestampMs(), 'gap' => $gapMin * 60000, 'series' => $series];
        }

        return ['ranges' => $ranges];
    }

    /** Ventana más larga que se puede pedir hacia atrás con la barra de desplazamiento de los gráficos. */
    public const WINDOW_BACK_DAYS = 30;

    /**
     * Serie de una variable entre dos instantes (barra de desplazamiento de los gráficos). Usa el mismo
     * nivel de detalle que el rango del mismo largo: hasta 1 día lecturas crudas y más largo, promedios horarios.
     *
     * @return array{from: int, to: int, gap: int, points: list<array{0: int, 1: float, 2: int}>}
     */
    public function window(Plant $plant, Variable $variable, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $minutes = $from->diffInMinutes($to);
        [$bucketMin, $gapMin] = match (true) {
            $minutes <= 60 => [0, 15],
            $minutes <= 1440 => [0, 30],
            default => [60, 180],
        };
        $keys = collect([$variable->id => $variable->key]);

        $rows = $bucketMin === 60
            ? DB::table('readings_hourly')
                ->where('plant_id', $plant->id)->where('variable_id', $variable->id)
                ->whereBetween('hour', [$from->utc()->startOfHour(), $to->utc()])
                ->orderBy('hour')
                ->get(['variable_id', 'hour as at', 'avg_value as value', 'samples', 'stopped_samples'])
            : DB::table('readings')
                ->where('plant_id', $plant->id)->where('variable_id', $variable->id)
                ->whereBetween('measured_at', [$from->utc(), $to->utc()])
                ->whereNull('inhibition')
                ->orderBy('measured_at')
                ->get(['variable_id', 'measured_at as at', 'value', 'stopped']);

        $points = $this->bucketize($rows, $keys, $from->getTimestampMs(), $bucketMin)[$variable->key] ?? [];
        $to = $to->getTimestampMs();

        return [
            'from' => $from->getTimestampMs(),
            'to' => $to,
            'gap' => $gapMin * 60000,
            'points' => array_values(array_filter($points, fn ($p) => $p[0] <= $to)),
        ];
    }

    /**
     * Agrupa lecturas (crudas u horarias) en tramos de $bucketMin minutos (0 = sin agrupar) desde $from.
     * Cada punto es [epoch ms, promedio, detenido]: detenido = 1 si la mayoría de las muestras del tramo
     * eran con el equipo encendido sin producir.
     *
     * @return array<string, list<array{0: int, 1: float, 2: int}>> por key de variable
     */
    private function bucketize($rows, $keys, int $from, int $bucketMin): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $t = CarbonImmutable::parse($row->at, 'UTC')->getTimestampMs();
            if ($t < $from) {
                continue;
            }
            if ($bucketMin > 0) {
                $t -= $t % ($bucketMin * 60000);
            }
            $samples = isset($row->samples) ? (int) $row->samples : 1;
            $stopped = isset($row->samples) ? (int) $row->stopped_samples : (int) $row->stopped;
            $bucket = &$buckets[$keys[$row->variable_id]][$t];
            $bucket['values'][] = (float) $row->value;
            $bucket['samples'] = ($bucket['samples'] ?? 0) + $samples;
            $bucket['stopped'] = ($bucket['stopped'] ?? 0) + $stopped;
            unset($bucket);
        }

        $series = [];
        foreach ($buckets as $key => $byTime) {
            foreach ($byTime as $t => $b) {
                $series[$key][] = [$t, round(array_sum($b['values']) / count($b['values']), 4), (int) ($b['stopped'] * 2 > $b['samples'])];
            }
        }

        return $series;
    }

    public function events(Plant $plant, CarbonImmutable $now): array
    {
        $months = config('telemetry.retention.events_months', 12);

        return AlarmEvent::query()
            ->with('variable:id,name,unit,decimals,kind,rule')
            ->where('plant_id', $plant->id)
            ->where('started_at', '>=', $now->subMonths($months))
            ->orderByDesc('started_at')
            ->limit(500)
            ->get()
            ->map(fn (AlarmEvent $e) => [
                'id' => $e->id,
                'variable' => $e->variable?->name,
                // Por alta si el peor valor quedó arriba del límite que se cruzó; si no, por baja.
                'direction' => $e->worst_value !== null && $e->setpoint_at_start !== null && (float) $e->worst_value > (float) $e->setpoint_at_start ? 'alta' : 'baja',
                'worstValue' => $e->worst_value === null ? null : (float) $e->worst_value,
                'limit' => $e->setpoint_at_start === null ? null : (float) $e->setpoint_at_start,
                'unit' => $e->variable?->unit,
                'decimals' => $e->variable?->decimals ?? 2,
                'kind' => $e->variable?->kind,
                'inhibition' => $e->inhibition?->toArray(),
                'startedAt' => self::ms($e->started_at),
                'endedAt' => self::ms($e->ended_at),
                'durationS' => $e->ended_at
                    ? $e->duration_s
                    : (int) CarbonImmutable::parse($e->started_at)->diffInSeconds($now),
            ])->all();
    }

    public function note(Plant $plant): ?array
    {
        $note = $plant->auditorNotes()->with('user:id,name')->latest('id')->first();

        return $note ? [
            'body' => $note->body,
            'savedAt' => self::ms($note->created_at),
            'author' => $note->user?->name,
        ] : null;
    }

    public function settings(Plant $plant): array
    {
        $s = $plant->settingsOrDefault();

        return [
            'cipPeriodDays' => $s->cip_period_days,
            'cipWarningHours' => $s->cip_warning_hours,
            'disinfectant' => $s->disinfectant,
            'disinfectants' => $this->disinfectants($plant),
        ];
    }

    /**
     * El desinfectante de la planta con sus setpoints. Es uno solo: la planta con dióxido no ve ozono
     * (ni al revés), para no mostrar opciones que no corresponden.
     */
    private function disinfectants(Plant $plant): array
    {
        $variables = Variable::catalog();
        $setpoints = $this->ingestor->setpointsFor($plant->id, $variables);

        return $variables->toBase()->only([$plant->settingsOrDefault()->disinfectant])->values()->map(fn (Variable $v) => [
            'key' => $v->key,
            'name' => $v->name,
            'unit' => $v->unit,
            'setpoint' => $setpoints[$v->id]->setpoint,
            'setpointHigh' => $setpoints[$v->id]->setpoint_high,
            'setpointMin' => $v->setpoint_min,
            'setpointMax' => $v->setpoint_max,
        ])->all();
    }

    /**
     * Historial de CIP: primero los ciclos pendientes (sin terminar), después los cerrados.
     * Cada etapa trae su estado: cumplida (con segundos), en_curso, pendiente, no_inicio o cortada.
     */
    public function cipHistory(Plant $plant, CarbonImmutable $now): array
    {
        $months = config('telemetry.panel.cip_history_months', 13);

        return CipCycle::query()
            ->with(['stages', 'equipment:id,name,type'])
            ->whereHas('equipment', fn ($q) => $q->where('plant_id', $plant->id))
            ->where(fn ($q) => $q->where('finished_at', '>=', $now->subMonths($months))->orWhere('result', CipService::RUNNING))
            ->orderByRaw('finished_at IS NULL DESC')
            ->orderByDesc('finished_at')
            ->orderByDesc('started_at')
            ->get()
            ->map(function (CipCycle $c) {
                $running = $c->result === CipService::RUNNING;
                $byStage = $c->stages->keyBy('stage');

                return [
                    'id' => $c->id,
                    'startedAt' => self::ms($c->started_at),
                    'finishedAt' => self::ms($c->finished_at),
                    'equipment' => $c->equipment->name,
                    'equipmentType' => $c->equipment->type,
                    'result' => $c->result,
                    'closeReason' => $c->close_reason,
                    'totalSeconds' => $c->total_s,
                    'stages' => collect(CipCycle::STAGES)->map(function (string $key) use ($byStage, $running) {
                        $s = $byStage->get($key);

                        return [
                            'stage' => $key,
                            'label' => CipCycle::STAGE_LABELS[$key],
                            'seconds' => $s?->duration_s,
                            'completed' => (bool) $s?->completed,
                            'status' => match (true) {
                                (bool) $s?->completed => 'cumplida',
                                $s?->started_at !== null && $s->ended_at === null => $running ? 'en_curso' : 'cortada',
                                default => $running ? 'pendiente' : 'no_inicio',
                            },
                        ];
                    })->all(),
                ];
            })->all();
    }

    public function permissions(User $user): array
    {
        return [
            'configure' => $user->isAdmin(),
            'writeNotes' => $user->canWriteNotes(),
        ];
    }
}
