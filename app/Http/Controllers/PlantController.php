<?php

namespace App\Http\Controllers;

use App\Console\Commands\SyncExemys;
use App\Models\Plant;
use App\Models\Variable;
use App\Services\Panel\PlantPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PlantController extends Controller
{
    public function __construct(private PlantPresenter $presenter) {}

    public function show(Request $request, Plant $plant): Response
    {
        abort_unless($request->user()->canSeePlant($plant), 403);
        $now = CarbonImmutable::now();

        $variables = $this->presenter->variables($plant);
        $cip = $this->presenter->cipStatus($plant, $now);

        return Inertia::render('Plant', [
            'plant' => $this->presenter->summary($plant),
            'variables' => $variables,
            'settings' => $this->presenter->settings($plant),
            'banner' => $this->presenter->banner($plant, $variables, $cip),
            'cip' => $cip,
            'chart' => $this->presenter->series($plant, $now),
            'events' => $this->presenter->events($plant, $now),
            'note' => $request->user()->canWriteNotes() ? $this->presenter->note($plant) : null,
            'can' => $this->presenter->permissions($request->user()),
            'serverNow' => $now->getTimestampMs(),
            'exemysTest' => $request->user()->isAdmin() && $plant->gateways()->where('model', SyncExemys::GATEWAY_MODEL)->exists(),
            'showNetworkLink' => $request->user()->seesAllPlants() || $request->user()->plants()->count() > 1,
        ]);
    }

    /** Tramo del gráfico de una variable para la barra de desplazamiento (from / to en epoch ms). */
    public function chart(Request $request, Plant $plant): JsonResponse
    {
        abort_unless($request->user()->canSeePlant($plant), 403);
        $data = $request->validate([
            'variable' => ['required', 'string'],
            'from' => ['required', 'integer'],
            'to' => ['required', 'integer', 'gt:from'],
        ]);
        $variable = Variable::catalog()->get($data['variable']);
        abort_unless($variable && $variable->chart_sort !== null, 404);

        $now = CarbonImmutable::now();
        $to = CarbonImmutable::createFromTimestampMs($data['to'])->min($now);
        $from = CarbonImmutable::createFromTimestampMs($data['from'])
            ->max($now->subDays(PlantPresenter::WINDOW_BACK_DAYS))
            ->max($to->subDays(PlantPresenter::WINDOW_BACK_DAYS));
        abort_unless($from->lessThan($to), 422);

        return response()->json($this->presenter->window($plant, $variable, $from, $to));
    }

    public function cip(Request $request, Plant $plant): Response
    {
        abort_unless($request->user()->canSeePlant($plant), 403);
        $now = CarbonImmutable::now();

        return Inertia::render('Cip', [
            'plant' => $this->presenter->summary($plant),
            'settings' => $this->presenter->settings($plant),
            'cip' => $this->presenter->cipStatus($plant, $now),
            'history' => $this->presenter->cipHistory($plant, $now),
            'serverNow' => $now->getTimestampMs(),
            'showNetworkLink' => $request->user()->seesAllPlants() || $request->user()->plants()->count() > 1,
        ]);
    }
}
