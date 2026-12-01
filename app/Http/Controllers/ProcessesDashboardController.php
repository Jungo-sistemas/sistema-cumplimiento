<?php

namespace App\Http\Controllers;

use App\Models\RegulationApproval;
use App\Services\ProcessIndicatorsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ProcessesDashboardController extends Controller
{
    // Prefijo del caché del tablero anterior. RegulationObserver todavía lo usa para invalidar; el
    // tablero nuevo se calcula al momento (son cientos de procedimientos y lleva filtros).
    public const CACHE_PREFIX = 'dashboard:processes:v6:';

    public function index(Request $request, ProcessIndicatorsService $indicators)
    {
        $user = $request->user();

        // Este tablero es "Indicadores de procesos", solo para admins: quien solo es auditado va a
        // Mi espacio y los demás (operativos, auditores) al Inicio de Gestión.
        if ($user->isAuditeeOnly()) {
            return redirect()->route('mi-espacio.home');
        }
        if (! $user->isAdmin()) {
            return redirect()->route('gestion.home');
        }

        $filters = [
            'company_id' => $request->filled('company_id') ? (int) $request->company_id : null,
            'persona'    => $request->filled('persona') ? (int) $request->persona : null,
            'q'          => trim((string) $request->query('q', '')),
        ];

        $data = $indicators->build($user, $filters);

        // Una empresa que no le toca se ignora (no se puede ver por URL).
        if ($filters['company_id'] && ! $data['companies']->contains('id', $filters['company_id'])) {
            $filters['company_id'] = null;
            $data = $indicators->build($user, $filters);
        }

        // Aprobaciones pendientes del usuario — caché corta (2 min) porque cambia frecuente
        $pendingApprovals = Cache::remember(
            "dashboard:processes:approvals:u{$user->id}",
            now()->addMinutes(2),
            fn () => RegulationApproval::where('user_id', $user->id)
                ->where('status', 'pending')
                ->whereHas('regulation')
                ->with(['regulation.company', 'regulation.processType'])
                ->get()
        );

        return view('processes.dashboard', $data + compact('filters', 'pendingApprovals'));
    }
}
