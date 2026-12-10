<?php

namespace App\Console\Commands;

use App\Models\Gateway;
use App\Services\Exemys\ExemysClient;
use App\Services\Exemys\SetpointWriter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Compara los límites de la web con lo que tiene el módulo en sus canales de escritura y, con
 * --write, manda los que difieren (con --force, todos). Sirve para la prueba inicial con el PLC.
 */
class ExemysSetpoints extends Command
{
    protected $signature = 'exemys:setpoints
        {--unit= : unitID de la plataforma (por defecto EXEMYS_UNIT_ID)}
        {--write : Escribir en el módulo los canales que no coinciden}
        {--force : Con --write, escribir todos los canales aunque coincidan}';

    protected $description = 'Muestra (y con --write escribe) los límites de alarma en los canales del módulo Exemys.';

    public function handle(SetpointWriter $writer): int
    {
        $unitId = (int) ($this->option('unit') ?: config('telemetry.exemys.unit_id'));
        $gateway = Gateway::with('plant')->where('serial', "EXEMYS-{$unitId}")->first();
        if (! $gateway) {
            $this->error("No hay planta vinculada a la unidad Exemys {$unitId}.");

            return self::FAILURE;
        }

        try {
            $client = ExemysClient::fromConfig();
            $current = $client->currentValues($unitId);
            $byIo = array_column($current['ios'], 'value', 'id');

            $this->info(sprintf('%s · unidad %d %s', $gateway->plant->name, $unitId, $current['online'] ? 'en línea' : 'DESCONECTADA'));
            $rows = [];
            foreach ($writer->desired($gateway->plant) as $ioId => $row) {
                $rows[] = [$ioId, $row['channel'], $row['label'], $row['value'] ?? '-', $writer->fromModule($row, $byIo[$ioId] ?? null) ?? '-'];
            }
            $this->table(['ioID', 'Canal', 'Límite', 'Web', 'Módulo'], $rows);

            if (! $this->option('write')) {
                return self::SUCCESS;
            }
            if (! $current['online'] && ! $this->confirm('El módulo está desconectado. ¿Escribir igual?')) {
                return self::SUCCESS;
            }

            $writes = $writer->sync($gateway->plant, $unitId, $byIo, $client, (bool) $this->option('force'));
            foreach ($writes as $w) {
                $w['error']
                    ? $this->error("{$w['channel']} = {$w['value']}: {$w['error']}")
                    : $this->info("{$w['channel']} = {$w['value']}: OK");
            }
            if (! $writes) {
                $this->info('Nada para escribir: el módulo ya tiene los mismos valores.');
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
