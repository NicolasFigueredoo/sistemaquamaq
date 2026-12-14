<?php

namespace App\Enums;

/**
 * Matriz acumulativa de condiciones de inhibición (IVESS Conecta). Bajo estas condiciones
 * operativas la lectura de la variable no es confiable: no se la evalúa contra el setpoint, se la
 * clasifica con la condición. El número de cada caso es el de la matriz.
 */
enum Inhibition: int
{
    case NivelBajoTanque = 1;
    case SinFlujoCloro = 2;
    case SinFlujoDioxido = 3;
    case SinFlujoPeracetico = 4;
    case CloroError = 5;
    case DioxidoError = 6;
    case PeraceticoError = 7;
    case ConductividadError = 8;
    case TemperaturaError = 9;
    case CloroFueraEscala = 10;
    case DioxidoFueraEscala = 11;
    case PeraceticoFueraEscala = 12;
    case ConductividadFueraEscala = 13;
    case SensorConductividad = 14;
    case SensorTemperatura = 15;

    /** Estado de la lectura, como figura en la matriz. */
    public function status(): string
    {
        return match ($this) {
            self::NivelBajoTanque, self::SinFlujoCloro, self::SinFlujoDioxido, self::SinFlujoPeracetico => 'Sin medición',
            self::CloroError, self::DioxidoError, self::PeraceticoError, self::ConductividadError, self::TemperaturaError => 'Error de comunicación',
            // La celda de cloro en enjuague desconectada se clava en el tope (5 ppm): no es una
            // lectura real, es que no hay comunicación con el sensor.
            self::CloroFueraEscala => 'Sin comunicación',
            self::DioxidoFueraEscala, self::PeraceticoFueraEscala, self::ConductividadFueraEscala => 'Fuera de escala',
            self::SensorConductividad => 'Desconexión sensor conductividad',
            self::SensorTemperatura => 'Desconexión sensor temperatura',
        };
    }

    /** Condición que la provoca. */
    public function description(): string
    {
        return match ($this) {
            self::NivelBajoTanque => 'Nivel bajo de tanque de agua caliente',
            self::SinFlujoCloro => 'Ausencia de flujo en celda de cloro',
            self::SinFlujoDioxido => 'Ausencia de flujo en celda de dióxido de cloro',
            self::SinFlujoPeracetico => 'Ausencia de flujo en celda de peracético',
            self::CloroError => 'Cloro > 5 ppm',
            self::DioxidoError => 'Dióxido de cloro > 5 ppm',
            self::PeraceticoError => 'Peracético > 2.000 ppm',
            self::ConductividadError => 'Conductividad > 20 mS/cm',
            self::TemperaturaError => 'Temperatura ≥ 100 °C',
            self::CloroFueraEscala => 'Cloro = 5 ppm (celda desconectada)',
            self::DioxidoFueraEscala => 'Dióxido de cloro = 5 ppm',
            self::PeraceticoFueraEscala => 'Peracético = 2.000 ppm',
            self::ConductividadFueraEscala => 'Conductividad = 20 mS/cm',
            self::SensorConductividad => 'Nivel de agua correcto y conductividad = 0 mS/cm',
            self::SensorTemperatura => 'Nivel de agua correcto, temperatura = 0 °C y conductividad = 20 mS/cm',
        };
    }

    /**
     * Si varias condiciones afectan a la misma variable, gana la de mayor rango: sin agua o sin
     * flujo no hay nada que medir; después, el sensor desconectado; después, el error de
     * comunicación; por último, el fondo de escala.
     */
    public function rank(): int
    {
        return match ($this->status()) {
            'Sin medición' => 4,
            'Error de comunicación', 'Sin comunicación' => 2,
            'Fuera de escala' => 1,
            default => 3,
        };
    }

    /** @return array{number: int, status: string, description: string} */
    public function toArray(): array
    {
        return ['number' => $this->value, 'status' => $this->status(), 'description' => $this->description()];
    }
}
