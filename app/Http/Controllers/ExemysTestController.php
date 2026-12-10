<?php

namespace App\Http\Controllers;

use App\Console\Commands\SyncExemys;
use App\Models\Plant;
use App\Services\Exemys\ExemysClient;
use App\Services\Exemys\SetpointWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Botón EXEMYS del panel: lo mismo que `php artisan exemys:fetch`, consultado en el momento, más la
 * comparación de los límites de la web con los canales de escritura del módulo (y el envío manual,
 * equivalente a `php artisan exemys:setpoints --write --force`).
 */
class ExemysTestController extends Controller
{
    public function __invoke(Request $request, Plant $plant, SetpointWriter $writer): JsonResponse
    {
        $unitId = $this->unit($request, $plant);
        $started = microtime(true);

        try {
            $data = ExemysClient::fromConfig()->currentValues($unitId);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        // Con la escritura apagada (EXEMYS_WRITE_SETPOINTS) el panel no muestra los límites ni el envío.
        $writes = (bool) config('telemetry.exemys.write_setpoints');

        return response()->json($data + [
            'mapped' => array_map('strval', array_keys(config('telemetry.exemys.io_map'))),
            'limits' => $writes ? $this->limits($writer, $plant, $data['ios']) : [],
            'auto_write' => (bool) config('telemetry.exemys.write_setpoints'),
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }

    /** Manda al módulo todos los límites de la web, coincidan o no. */
    public function write(Request $request, Plant $plant, SetpointWriter $writer): JsonResponse
    {
        $unitId = $this->unit($request, $plant);
        abort_unless(config('telemetry.exemys.write_setpoints'), 403, 'La escritura de límites al módulo está desactivada.');

        try {
            $client = ExemysClient::fromConfig();
            $current = array_column($client->currentValues($unitId)['ios'], 'value', 'id');
            $writes = $writer->sync($plant, $unitId, $current, $client, force: true);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        return response()->json(['writes' => $writes]);
    }

    private function unit(Request $request, Plant $plant): int
    {
        abort_unless($request->user()->isAdmin() && $request->user()->canSeePlant($plant), 403);

        $serial = $plant->gateways()->where('model', SyncExemys::GATEWAY_MODEL)->value('serial');
        abort_unless($serial, 404, 'Esta planta no está vinculada a Exemys.');

        return (int) str_replace('EXEMYS-', '', $serial);
    }

    /** @return list<array{channel: string, label: string, web: ?float, module: ?float}> */
    private function limits(SetpointWriter $writer, Plant $plant, array $ios): array
    {
        $byIo = array_column($ios, 'value', 'id');
        $out = [];
        foreach ($writer->desired($plant) as $ioId => $row) {
            $out[] = ['channel' => $row['channel'], 'label' => $row['label'], 'web' => $row['value'], 'module' => $writer->fromModule($row, $byIo[$ioId] ?? null)];
        }

        return $out;
    }
}
