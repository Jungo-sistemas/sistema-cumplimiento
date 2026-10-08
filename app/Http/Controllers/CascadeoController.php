<?php

namespace App\Http\Controllers;

use App\Application\Cascadeo\Period;
use App\Application\Cascadeo\Scorecard;
use App\Models\OrgNode;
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

        $node->load(['users:id,name', 'parent']);

        return view('cascadeo.index', [
            'card'        => $this->scorecard->build($node, $period->year, $period->month),
            'children'    => $this->scorecard->children($node, $period->year, $period->month),
            'trail'       => Scorecard::trail($node, $request->user()),
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'monthLabel'  => $period->monthLabel(),
            'isRoot'      => $node->id === $request->user()->cascadeoRootNodes()->first()?->id,
        ]);
    }
}
