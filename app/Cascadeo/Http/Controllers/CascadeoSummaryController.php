<?php

namespace App\Cascadeo\Http\Controllers;

use App\Cascadeo\Models\GroupUnit;
use App\Cascadeo\Services\Period;
use App\Cascadeo\Services\Summary;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Resumen del Cascadeo: árbol de cumplimiento y mapa de calor de la rama del usuario. */
class CascadeoSummaryController extends Controller
{
    public function __construct(private Summary $summary) {}

    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->canAccessCascadeo(), 403);

        if ($user->cascadeoRootNodes()->isEmpty()) {
            return view('cascadeo.empty');
        }

        $period = Period::fromRequest($request);
        $annual = $request->input('vista') === 'anual';

        // Filtro de zonas: solo las que el usuario ve
        $zoneOptions = $user->cascadeoZoneOptions();
        $zoneIds     = array_values(array_intersect(
            array_map('intval', (array) $request->input('zonas', [])),
            $zoneOptions->flatten()->pluck('id')->all()
        ));

        return view('cascadeo.summary', [
            'summary'     => $this->summary->build($user, $period->year, $period->month, $annual, $zoneIds),
            'zoneOptions' => $zoneOptions,
            'planFirst'   => $user->cascadeoSeesSupervisorPlan(),
            'zoneIds'     => $zoneIds,
            'annual'      => $annual,
            'vista'       => $annual ? 'anual' : null,
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'monthLabel'  => $period->monthLabel(),
            // Dirección y perfiles tipo admin: qué incluyen los objetivos de su unidad de negocio
            'unitLegend'  => $user->cascadeoSeesUnitLegend() ? GroupUnit::legendForCompany($user->cascadeoRootNodes()->first()?->company_id) : null,
        ]);
    }
}
