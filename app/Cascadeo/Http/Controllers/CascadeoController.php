<?php

namespace App\Cascadeo\Http\Controllers;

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

        $root = $user->cascadeoRootNodes()->first();

        if (! $root) {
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
            'planFirst'   => $request->user()->cascadeoPlanFirst(),
        ]);
    }
}
