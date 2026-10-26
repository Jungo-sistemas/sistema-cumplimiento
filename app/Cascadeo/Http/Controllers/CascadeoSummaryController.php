<?php

namespace App\Cascadeo\Http\Controllers;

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

        return view('cascadeo.summary', [
            'summary'     => $this->summary->build($user, $period->year, $period->month, $annual),
            'annual'      => $annual,
            'vista'       => $annual ? 'anual' : null,
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'monthLabel'  => $period->monthLabel(),
        ]);
    }
}
