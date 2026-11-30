<?php

namespace App\Cascadeo\Http\Controllers;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiResultSubmission;
use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\ImportLog;
use App\Cascadeo\Services\Period;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Pantalla "Cargas" (solo admin): qué datos tiene el mes por fuente y la bitácora de cada carga
 * (cubo, Plataforma KPI, Finanzas, metas, capturas), con quién la corrió, qué guardó y sus avisos.
 * Es de consulta: las cargas se corren con cascadeo:cierre o desde Captura de KPIs.
 */
class CascadeoImportLogController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, ImportLog $log)
    {
        abort_unless($request->user()->canManageCascadeo(), 403);

        $companies = $request->user()->cascadeoCompanies();
        $company   = $companies->firstWhere('id', (int) $request->input('empresa')) ?? $companies->first();
        $period    = Period::fromRequest($request);

        $source = array_key_exists($request->input('fuente'), ImportLog::SOURCES) ? $request->input('fuente') : null;
        $status = in_array($request->input('estado'), ['ok', 'failed', 'avisos'], true) ? $request->input('estado') : null;
        $tests  = $request->boolean('pruebas');

        // La fuente no es columna (sale del nombre del archivo): se filtra ya leída
        $runs = $log->runs($company)
            ->with('user:id,name')
            ->when(! $tests, fn ($q) => $q->where('dry_run', false))
            ->when($status === 'ok' || $status === 'failed', fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')
            ->get()
            ->when($status === 'avisos', fn ($c) => $c->filter(fn (KpiImportRun $r) => ! empty($r->errors)))
            ->when($source, fn ($c) => $c->filter(fn (KpiImportRun $r) => ImportLog::source($r) === $source))
            ->values();

        $page  = LengthAwarePaginator::resolveCurrentPage();
        $pager = new LengthAwarePaginator(
            $runs->forPage($page, self::PER_PAGE)->values(), $runs->count(), self::PER_PAGE, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        $nodes = OrgNode::where('company_id', $company->id)->select('id');

        return view('cascadeo.imports', [
            'company'     => $company,
            'companies'   => $companies,
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'month'       => $log->month($company, $period->year, $period->month),
            'closure'     => KpiPeriodClosure::with('closedBy:id,name')->where('company_id', $company->id)
                ->where('year', $period->year)->where('month', $period->month)->first(),
            'pending'     => KpiResultSubmission::whereIn('org_node_id', $nodes)
                ->where('year', $period->year)->where('month', $period->month)
                ->where('status', KpiResultSubmission::PENDING)->count(),
            'runs'        => $pager,
            'filters'     => ['fuente' => $source, 'estado' => $status, 'pruebas' => $tests],
        ]);
    }
}
