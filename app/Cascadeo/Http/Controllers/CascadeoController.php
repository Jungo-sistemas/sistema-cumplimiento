<?php

namespace App\Cascadeo\Http\Controllers;

use App\Cascadeo\Models\GroupUnit;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\Levers;
use App\Cascadeo\Services\Period;
use App\Cascadeo\Services\Scorecard;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class CascadeoController extends Controller
{
    public function __construct(private Scorecard $scorecard) {}

    /** Pantalla de inicio: la boleta del nodo propio (o la raíz, para admin y superadmin). */
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->canAccessCascadeo(), 403);

        // Director de grupo y superadmin: su inicio es la vista de grupo (si ya se cargó)
        if ($user->seesCascadeoGroup()) {
            return redirect()->route('cascadeo.grupo');
        }

        $root = $user->cascadeoRootNodes()->first();

        if (! $root) {
            // Sin nodo propio pero con algo que capturar (RH, proyectos): directo a su captura
            if (app(\App\Cascadeo\Services\CaptureRights::class)->capturable($user)->isNotEmpty()) {
                return redirect()->route('cascadeo.submissions.index', $request->only('periodo'));
            }

            return view('cascadeo.empty');
        }

        return $this->render($request, $root);
    }

    /** Boleta de un nodo de la rama del usuario (al bajar desde "Ver detalle"). */
    public function show(Request $request, OrgNode $orgNode)
    {
        $user = $request->user();

        abort_unless($user->canAccessCascadeo(), 403);
        abort_unless($user->visibleOrgNodeIds()->contains($orgNode->id), 403);

        return $this->render($request, $orgNode);
    }

    private function render(Request $request, OrgNode $node)
    {
        $period = Period::fromRequest($request);
        // Vista anual: acumulado de enero al mes elegido (switch Mensual / Anual).
        $annual = $request->input('vista') === 'anual';

        $node->load(['users:id,name', 'parent']);

        return view('cascadeo.index', [
            'annual'      => $annual,
            'vista'       => $annual ? 'anual' : null,
            'card'        => $this->scorecard->build($node, $period->year, $period->month, $annual),
            'children'    => $this->scorecard->children($node, $period->year, $period->month, $annual),
            'levers'      => Levers::forNode($node, $period->year, $period->month, $annual),
            'trail'       => Scorecard::trail($node, $request->user()),
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'monthLabel'  => $period->monthLabel(),
            'isRoot'      => $node->id === $request->user()->cascadeoRootNodes()->first()?->id,
            // Arriba de la ruta: la vista de grupo, para quien la ve
            'groupName'   => $request->user()->seesCascadeoGroup() ? config('cascadeo.grupo.nombre') : null,
            // Dirección y perfiles tipo admin: qué incluyen los objetivos de su unidad de negocio
            'unitLegend'  => $request->user()->cascadeoSeesUnitLegend() ? GroupUnit::legendForCompany($node->company_id) : null,
            // Perfiles de arriba: los supervisores también contra el plan (el supervisor no ve el suyo)
            'planFirst'   => $request->user()->cascadeoSeesSupervisorPlan(),
            // Dirección y regionales: saltar directo a la boleta de una zona
            'zoneOptions' => $request->user()->cascadeoZoneOptions(),
        ]);
    }
}
