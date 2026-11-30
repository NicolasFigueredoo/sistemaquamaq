<?php

namespace App\Services\Telemetry;

use App\Enums\Inhibition;

/**
 * Aplica la matriz de condiciones de inhibición a una muestra.
 *
 * Señales digitales (entradas I13–I16 del módulo): true = condición normal (hay flujo / el nivel es
 * correcto), false = condición de inhibición. Una señal que no llega (planta sin ese sensor) no
 * inhibe nada y, en las reglas 14 y 15, el nivel se da por correcto.
 *
 * Sin el control de flujo un cero no dice nada: el sensor marca cero tanto sin desinfectante como
 * sin agua pasando por la celda. Los sensores analógicos, pasado su rango, se quedan clavados en el
 * máximo: un valor igual al máximo es "fuera de escala" y uno mayor es un error de comunicación.
 */
class InhibitionRules
{
    public const SIGNALS = ['flow_chlorine', 'flow_chlorine_dioxide', 'flow_peracetic', 'level_hot_water'];

    /** Tope de escala de cada sensor. */
    private const SCALE = ['chlorine' => 5, 'chlorine_dioxide' => 5, 'peracetic' => 2000, 'alkaline' => 20];

    private const EPS = 0.001;

    /**
     * @param  array<string, float>  $values  valores de la muestra por key de variable
     * @param  array<string, bool>  $signals
     */
    public function detect(string $key, array $values, array $signals): ?Inhibition
    {
        $found = [];
        foreach ($this->candidates($key, $values, $signals) as $inhibition) {
            if ($inhibition) {
                $found[] = $inhibition;
            }
        }

        usort($found, fn (Inhibition $a, Inhibition $b) => [$b->rank(), $a->value] <=> [$a->rank(), $b->value]);

        return $found[0] ?? null;
    }

    /** @return list<?Inhibition> */
    private function candidates(string $key, array $values, array $signals): array
    {
        $value = $values[$key] ?? null;
        $levelLow = ($signals['level_hot_water'] ?? true) === false;
        $at = fn (?float $v, float $target) => $v !== null && abs($v - $target) <= self::EPS;
        // Regla 15: el sensor de conductividad y temperatura es uno solo; temperatura en 0 con la
        // conductividad en el tope (o pasada) es el sensor desconectado.
        $sensorOff = ! $levelLow && $at($values['temperature'] ?? null, 0)
            && ($values['alkaline'] ?? null) !== null && $values['alkaline'] >= self::SCALE['alkaline'] - self::EPS;

        return match ($key) {
            'alkaline' => [
                $levelLow ? Inhibition::NivelBajoTanque : null,
                $sensorOff ? Inhibition::SensorTemperatura : null,
                ! $levelLow && $value !== null && $value <= self::EPS ? Inhibition::SensorConductividad : null,
                ...$this->scale($value, $key, Inhibition::ConductividadError, Inhibition::ConductividadFueraEscala),
            ],
            'temperature' => [
                $levelLow ? Inhibition::NivelBajoTanque : null,
                $sensorOff ? Inhibition::SensorTemperatura : null,
                $value !== null && $value >= 100 - self::EPS ? Inhibition::TemperaturaError : null,
            ],
            'chlorine' => [
                ($signals['flow_chlorine'] ?? true) === false ? Inhibition::SinFlujoCloro : null,
                ...$this->scale($value, $key, Inhibition::CloroError, Inhibition::CloroFueraEscala),
            ],
            'chlorine_dioxide' => [
                ($signals['flow_chlorine_dioxide'] ?? true) === false ? Inhibition::SinFlujoDioxido : null,
                ...$this->scale($value, $key, Inhibition::DioxidoError, Inhibition::DioxidoFueraEscala),
            ],
            'peracetic' => [
                ($signals['flow_peracetic'] ?? true) === false ? Inhibition::SinFlujoPeracetico : null,
                ...$this->scale($value, $key, Inhibition::PeraceticoError, Inhibition::PeraceticoFueraEscala),
            ],
            default => [],
        };
    }

    /** @return list<?Inhibition> [mayor al tope, igual al tope] */
    private function scale(?float $value, string $key, Inhibition $over, Inhibition $at): array
    {
        if ($value === null) {
            return [];
        }
        $top = self::SCALE[$key];

        return [
            $value > $top + self::EPS ? $over : null,
            abs($value - $top) <= self::EPS ? $at : null,
        ];
    }
}
