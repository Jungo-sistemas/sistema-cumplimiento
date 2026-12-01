<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Regulation;
use App\Models\RegulationApproval;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Indicadores de procesos (tablero de admins). Cada procedimiento (sin anexos) cae en una etapa:
 *
 *   liberado     aprobado
 *   flujo        en flujo de aprobación (en revisión o en autorización)
 *   revision     en preparación o corrección: rechazado o todavía sin enviar a aprobar
 *   obsoleto     enviado a Obsoleto
 *   pausa        desactualizado (documento viejo de referencia, REG): no se cuenta
 *   sin_iniciar  sin documento cargado todavía: no se cuenta
 *
 * "En seguimiento" = liberado + flujo + revision + obsoleto. Los abiertos = flujo + revision.
 */
class ProcessIndicatorsService
{
    public const STAGES = [
        'liberado'    => 'Liberado',
        'flujo'       => 'Flujo de aprobación',
        'revision'    => 'En revisión / Análisis',
        'obsoleto'    => 'Obsoleto',
        'pausa'       => 'En pausa',
        'sin_iniciar' => 'Sin iniciar',
    ];

    public const TRACKED = ['liberado', 'flujo', 'revision', 'obsoleto'];

    /**
     * @param  array{company_id?: ?int, persona?: ?int, q?: ?string}  $filters
     */
    public function build(User $user, array $filters): array
    {
        $now = now();
        $plazo = (int) config('procesos.plazo_autorizacion_dias', 14);

        $companies = $this->companiesFor($user);
        $all = $this->regulationsFor($user, $companies->pluck('id'))
            ->map(fn (Regulation $r) => $this->describe($r, $now));

        // Personas del filtro: quien autoriza, da seguimiento o creó algún procedimiento.
        $people = $all->flatMap(fn ($d) => $d['people'])->unique('id')->sortBy('name')->values();

        // El filtro de persona y el buscador aplican a todo; el de empresa a todo menos a la gráfica
        // por empresa (que sirve justo para elegir la empresa).
        $byPersonAndText = $all
            ->when($filters['persona'] ?? null, fn ($c, $id) => $c->filter(fn ($d) => $d['people']->contains('id', $id)))
            ->when(trim((string) ($filters['q'] ?? '')) !== '', function ($c) use ($filters) {
                $term = Str::upper(Str::ascii(trim($filters['q'])));
                return $c->filter(fn ($d) => str_contains(Str::upper(Str::ascii($d['code'] . ' ' . $d['name'])), $term));
            });
        $docs = $byPersonAndText->when($filters['company_id'] ?? null, fn ($c, $id) => $c->where('company_id', $id))->values();

        $counts = collect(array_keys(self::STAGES))->mapWithKeys(fn ($s) => [$s => $docs->where('stage', $s)->count()]);
        $tracked = collect(self::TRACKED)->sum(fn ($s) => $counts[$s]);

        $inFlow = $docs->where('stage', 'flujo')
            ->sortBy([fn ($a, $b) => ($a['flow_days'] === null) <=> ($b['flow_days'] === null), fn ($a, $b) => $b['flow_days'] <=> $a['flow_days']])
            ->values();
        $overdue = $inFlow->filter(fn ($d) => $d['flow_days'] !== null && $d['flow_days'] > $plazo)->count();

        return [
            'plazo'      => $plazo,
            'thresholds' => config('procesos.antiguedad_dias', [30, 60]),
            'companies'  => $companies,
            'people'     => $people,
            'counts'     => $counts,
            'tracked'    => $tracked,
            'untracked'  => $counts['pausa'] + $counts['sin_iniciar'],
            'universe'   => $docs->count(),
            'inFlow'     => $inFlow,
            'overdue'    => $overdue,
            'noFlowDate' => $inFlow->whereNull('flow_days')->count(),
            'byCompany'  => $this->byCompany($companies, $byPersonAndText),
            'byPerson'   => $this->byPerson($docs->whereIn('stage', ['flujo', 'revision'])->values(), $filters['persona'] ?? null),
            'open'       => $docs->whereIn('stage', ['flujo', 'revision'])->count(),
        ];
    }

    /** Empresas que el usuario ve en Procesos (más DIRECCIÓN si le toca), igual que la lista. */
    public function companiesFor(User $user): Collection
    {
        return Company::query()
            ->where('group_id', $user->group_id)
            ->where('show_in_processes', true)
            ->where('otras', false)
            // Mismo alcance que la lista de Procesos (RegulationController::index).
            ->when(! $user->hasGroupScope(), fn ($q) => $user->hasProcessCompanyList()
                ? $q->whereIn('id', $user->accessibleCompanyIds())
                : $q->where('id', $user->company_id))
            ->orderByDesc('is_restricted')
            ->orderByRaw(Company::PROCESOS_NAME_SQL)
            ->get();
    }

    private function regulationsFor(User $user, Collection $companyIds): Collection
    {
        // Eloquent (no DB::table) para que el filtro de procesos confidenciales aplique.
        return Regulation::query()
            ->where('group_id', $user->group_id)
            ->where('is_active', true)
            ->where('is_annex', false)
            ->whereIn('company_id', $companyIds)
            ->with([
                'company:id,name,process_name',
                'currentVersion:regulation_versions.id,regulation_versions.regulation_id,regulation_versions.created_at',
                'responsables:id,name',
                'creator:id,name',
                'approvals' => fn ($q) => $q->with('user:id,name'),
            ])
            ->get(['id', 'company_id', 'code', 'name', 'approval_status', 'obsoleted_at', 'created_by', 'created_at']);
    }

    private function describe(Regulation $r, Carbon $now): array
    {
        $stage = match (true) {
            $r->obsoleted_at !== null                                                     => 'obsoleto',
            $r->approval_status === 'outdated'                                            => 'pausa',
            $r->currentVersion === null                                                   => 'sin_iniciar',
            $r->approval_status === 'approved'                                            => 'liberado',
            in_array($r->approval_status, ['pending_review', 'pending_authorization'], true) => 'flujo',
            default                                                                       => 'revision',
        };

        // El flujo vigente empieza con sus aprobaciones (al re-enviar se borran y se crean otra vez).
        $flowStart = $stage === 'flujo' ? $r->approvals->min('created_at') : null;
        $flowStart = $flowStart ? Carbon::parse($flowStart) : null;

        $pendingApprovers = $r->approvals->where('status', 'pending')
            ->pluck('user')->filter()->unique('id')->values();
        $followers = $r->responsables->isNotEmpty() ? $r->responsables : collect([$r->creator])->filter();

        // Quién lo tiene ahora: en flujo, quien debe autorizar; si no, quien da seguimiento.
        $holders = ($stage === 'flujo' && $pendingApprovers->isNotEmpty()) ? $pendingApprovers : $followers;

        // Días abiertos: en flujo desde que se envió a autorizar; en revisión desde la versión que se
        // está trabajando (o desde que se dio de alta).
        $openedAt = $flowStart ?? $r->currentVersion?->created_at ?? $r->created_at;

        return [
            'id'          => $r->id,
            'company_id'  => $r->company_id,
            'company'     => $r->company?->procesos_name ?? '—',
            'code'        => (string) $r->code,
            'name'        => (string) $r->name,
            'stage'       => $stage,
            'flow_start'  => $flowStart,
            'flow_days'   => $flowStart ? (int) $flowStart->diffInDays($now) : null,
            'open_days'   => $openedAt ? (int) Carbon::parse($openedAt)->diffInDays($now) : 0,
            'approvers'   => $pendingApprovers->pluck('name')->all(),
            'followers'   => $followers->pluck('name')->all(),
            'holders'     => $holders->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'people'      => $pendingApprovers->concat($followers)->concat(collect([$r->creator])->filter())
                ->unique('id')->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
        ];
    }

    private function byCompany(Collection $companies, Collection $docs): Collection
    {
        $rows = $companies->map(function (Company $company) use ($docs) {
            $mine = $docs->where('company_id', $company->id);

            return [
                'id'         => $company->id,
                'name'       => $company->procesos_name,
                'restricted' => (bool) $company->is_restricted,
                'total'      => $mine->count(),
                'liberado'   => $mine->where('stage', 'liberado')->count(),
                'curso'      => $mine->whereIn('stage', ['flujo', 'revision'])->count(),
                'pausa'      => $mine->where('stage', 'pausa')->count(),
                'obsoleto'   => $mine->where('stage', 'obsoleto')->count(),
                'sin_iniciar' => $mine->where('stage', 'sin_iniciar')->count(),
            ];
        });

        return $rows->sortBy([['total', 'desc'], ['name', 'asc']])->values();
    }

    private function byPerson(Collection $open, ?int $onlyPerson): Collection
    {
        [$green, $yellow] = config('procesos.antiguedad_dias', [30, 60]);

        return $open
            ->flatMap(fn ($d) => $d['holders']->map(fn ($p) => ['person' => $p, 'doc' => $d]))
            ->when($onlyPerson, fn ($c) => $c->filter(fn ($row) => $row['person']['id'] === $onlyPerson))
            ->groupBy(fn ($row) => $row['person']['id'])
            ->map(function (Collection $rows) use ($green, $yellow) {
                $docs = $rows->pluck('doc')->sortByDesc('open_days')->values();
                $days = $docs->pluck('open_days');

                return [
                    'id'     => $rows->first()['person']['id'],
                    'name'   => $rows->first()['person']['name'],
                    'count'  => $docs->count(),
                    'avg'    => (int) round($days->avg()),
                    'max'    => (int) $days->max(),
                    'green'  => $days->filter(fn ($d) => $d <= $green)->count(),
                    'yellow' => $days->filter(fn ($d) => $d > $green && $d <= $yellow)->count(),
                    'red'    => $days->filter(fn ($d) => $d > $yellow)->count(),
                    'docs'   => $docs->all(),
                ];
            })
            ->sortBy([['count', 'desc'], ['max', 'desc']])
            ->values();
    }
}
