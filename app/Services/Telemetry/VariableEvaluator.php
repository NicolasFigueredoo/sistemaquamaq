<?php

namespace App\Services\Telemetry;

use App\Enums\Inhibition;
use App\Enums\VariableState;
use App\Models\AlarmEvent;
use App\Models\PlantSetpoint;
use App\Models\PlantVariableState;
use App\Models\Variable;
use Carbon\CarbonImmutable;

/**
 * Máquina de estados por planta + variable:
 *
 *   ok ──(fuera de setpoint)──▶ alarma ──(vuelve a cumplir)──▶ ok
 *
 * En las variables con rango (mínimo y máximo) sale de parámetro tanto por baja como por alta.
 * No hay estado intermedio: apenas sale de parámetro es alarma (roja) y queda registrada en
 * alarm_events, con inicio = momento en que salió de parámetro y fin = momento en que se normalizó.
 * Con la planta desconectada no se registran alarmas: al cortarse se cierran las abiertas (release).
 *
 * Una lectura bajo condición de inhibición (InhibitionRules) no se compara con el setpoint: la
 * alarma es la condición misma (sin medición, fuera de escala, etc.). Cada vez que la condición
 * aparece, cambia o se va, se cierra la alarma que hubiera y se evalúa de nuevo.
 */
class VariableEvaluator
{
    public function evaluate(
        int $plantId,
        Variable $variable,
        PlantSetpoint $setpoint,
        float $value,
        CarbonImmutable $measuredAt,
        ?Inhibition $inhibition = null,
    ): PlantVariableState {
        $state = PlantVariableState::query()
            ->where('plant_id', $plantId)
            ->where('variable_id', $variable->id)
            ->first()
            ?? new PlantVariableState(['plant_id' => $plantId, 'variable_id' => $variable->id, 'state' => VariableState::Ok]);

        // Lecturas más viejas que la última evaluada (reenvíos fuera de orden) se guardan pero no cambian el estado.
        if ($state->last_measured_at && $measuredAt->lessThan($state->last_measured_at)) {
            return $state;
        }

        $state->last_value = $value;
        $state->last_measured_at = $measuredAt;

        $this->apply($state, $variable, $setpoint, $value, $measuredAt, $inhibition);

        $state->save();

        return $state;
    }

    /**
     * Equipo detenido: el valor se muestra pero no se compara con el setpoint ni alarma; la condición
     * de inhibición se sigue mostrando (p. ej. la celda sin flujo con la llenadora parada).
     */
    public function mark(int $plantId, Variable $variable, float $value, ?Inhibition $inhibition, CarbonImmutable $measuredAt): void
    {
        $state = PlantVariableState::where('plant_id', $plantId)->where('variable_id', $variable->id)->first()
            ?? new PlantVariableState(['plant_id' => $plantId, 'variable_id' => $variable->id, 'state' => VariableState::Ok]);

        if ($state->last_measured_at && $measuredAt->lessThan($state->last_measured_at)) {
            return;
        }

        // Una alarma que hubiera quedado abierta (p. ej. de antes de detenerse) se cierra: detenido no alarma.
        if ($state->state !== VariableState::Ok) {
            $this->normalize($state, $measuredAt);
        }
        $state->last_value = $value;
        $state->last_measured_at = $measuredAt;
        $this->setInhibition($state, $inhibition, $measuredAt);
        $state->save();
    }

    /**
     * Re-evalúa el último valor conocido con un setpoint nuevo (cuando el admin lo cambia).
     */
    public function reevaluate(PlantVariableState $state, Variable $variable, PlantSetpoint $setpoint, CarbonImmutable $now): void
    {
        if ($state->last_value === null) {
            return;
        }

        $this->apply($state, $variable, $setpoint, $state->last_value, $now, $state->inhibition);
        $state->save();
    }

    /** La variable deja de usarse en la planta: cierra su alarma abierta y borra su estado. */
    public function dismiss(int $plantId, Variable $variable, CarbonImmutable $at): void
    {
        $state = PlantVariableState::where('plant_id', $plantId)->where('variable_id', $variable->id)->first();
        if (! $state) {
            return;
        }

        $this->normalize($state, $at);

        PlantVariableState::where('plant_id', $plantId)->where('variable_id', $variable->id)->delete();
    }

    /** La planta perdió la conexión: cierra sus alarmas abiertas. Se conserva el último valor recibido. */
    public function release(int $plantId, CarbonImmutable $at): void
    {
        PlantVariableState::where('plant_id', $plantId)
            ->where('state', '!=', VariableState::Ok->value)
            ->get()
            ->each(function (PlantVariableState $state) use ($at) {
                $this->normalize($state, $at);
                $state->save();
            });
    }

    /** Cierra la alarma abierta, si la hay, y deja la variable en ok. */
    private function normalize(PlantVariableState $state, CarbonImmutable $at): void
    {
        $event = $state->open_alarm_event_id ? AlarmEvent::find($state->open_alarm_event_id) : null;
        if ($event && $event->ended_at === null) {
            $event->ended_at = $at;
            $event->duration_s = max(0, (int) $event->started_at->diffInSeconds($at));
            $event->save();
        }

        $state->state = VariableState::Ok;
        $state->out_since = null;
        $state->worst_value = null;
        $state->open_alarm_event_id = null;
    }

    private function setInhibition(PlantVariableState $state, ?Inhibition $inhibition, CarbonImmutable $at): void
    {
        if ($state->inhibition !== $inhibition) {
            $state->inhibition = $inhibition;
            $state->inhibited_since = $inhibition ? $at : null;
        }
    }

    private function apply(PlantVariableState $state, Variable $variable, PlantSetpoint $setpoint, float $value, CarbonImmutable $at, ?Inhibition $inhibition): void
    {
        if ($state->inhibition !== $inhibition) {
            // La condición aparece, cambia o se va: la alarma que hubiera responde a otra causa.
            $this->normalize($state, $at);
            $this->setInhibition($state, $inhibition, $at);
        }

        if ($inhibition) {
            if ($state->state !== VariableState::Alarma) {
                $state->state = VariableState::Alarma;
                $state->out_since = $at;
                $state->worst_value = $value;
                $state->open_alarm_event_id = AlarmEvent::create([
                    'plant_id' => $state->plant_id,
                    'variable_id' => $variable->id,
                    'started_at' => $at,
                    'setpoint_at_start' => $setpoint->setpoint,
                    'worst_value' => $value,
                    'inhibition' => $inhibition,
                ])->id;
            }

            return;
        }

        if ($variable->complies($value, $setpoint->setpoint, $setpoint->setpoint_high)) {
            $this->normalize($state, $at);

            return;
        }

        if ($state->out_since === null) {
            $state->out_since = $at;
            $state->worst_value = $value;
        } else {
            $state->worst_value = $variable->worse($state->worst_value ?? $value, $value, $setpoint->setpoint, $setpoint->setpoint_high);
        }

        if ($state->state !== VariableState::Alarma) {
            $state->state = VariableState::Alarma;
            $event = AlarmEvent::create([
                'plant_id' => $state->plant_id,
                'variable_id' => $variable->id,
                'started_at' => $state->out_since,
                'setpoint_at_start' => $variable->breachedLimit($state->worst_value, $setpoint->setpoint, $setpoint->setpoint_high),
                'worst_value' => $state->worst_value,
            ]);
            $state->open_alarm_event_id = $event->id;
        } elseif ($state->open_alarm_event_id) {
            AlarmEvent::whereKey($state->open_alarm_event_id)->update(['worst_value' => $state->worst_value]);
        }
    }
}
