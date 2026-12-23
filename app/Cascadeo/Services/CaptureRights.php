<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiCapturePermission;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiResultSubmission;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quién captura y quién valida los reales de captura manual, y la validación (decisión del 25 nov
 * 2026, Excel de permisos del piloto):
 *
 *   - Metas: solo el admin de la empresa (pantalla "Captura de KPIs"), como siempre.
 *   - Reales de KPIs manuales: el admin los guarda directo. Los demás capturan en "Mis capturas"
 *     lo que tienen permitido (reglas por nivel de cascadeo.captura.por_nivel y permisos de
 *     cascadeo_capture_permissions); queda "por validar" y no cuenta en la boleta.
 *   - Validan: los responsables del nivel cascadeo.captura.valida_nivel (dirección) en su rama,
 *     quien tenga permiso "valida" y el admin. Al validar se escribe el real (a nombre de quien lo
 *     capturó) y se vuelven a sumar los niveles de arriba (rollup()).
 *
 * No se capturan los KPIs que todavía no se miden (cascadeo.kpis_no_medidos) ni los automáticos.
 */
class CaptureRights
{
    /** @var array<string, Collection> KPIs manuales por perfil */
    private array $manual = [];

    public function __construct(private KpiValueWriter $writer) {}

    /**
     * Nodos y KPIs que el usuario puede capturar (sin contar al admin, que captura todo en su pantalla).
     *
     * @return Collection<int, array{node: OrgNode, kpis: Collection<int, KpiProfileKpi>}> por id de nodo, en orden del árbol
     */
    public function capturable(User $user): Collection
    {
        if (! $user->canAccessCascadeo()) {
            return collect();
        }

        $out = collect();
        $add = function (Collection $nodes, ?array $keys) use (&$out) {
            foreach ($nodes as $node) {
                $kpis = $this->manualCatalog($node)->filter(fn ($row) => $keys === null || in_array($row->definition->key, $keys, true));
                if ($kpis->isEmpty()) {
                    continue;
                }
                $previous = $out->get($node->id)['kpis'] ?? collect();
                $out->put($node->id, ['node' => $node, 'kpis' => $previous->merge($kpis)->unique('id')->sortBy('sort_order')->values()]);
            }
        };

        // Por nivel: el responsable de un nodo de ese nivel, en su rama
        $byLevel = collect(config('cascadeo.captura.por_nivel', []))->groupBy(fn ($kind) => $kind, preserveKeys: true);
        foreach ($user->orgNodes()->where('is_active', true)->get() as $own) {
            if ($keys = $byLevel->get($own->kind)?->keys()->all()) {
                $add($this->subtree($own), $keys);
            }
        }

        // Permisos asignados a la persona
        foreach ($this->permissions($user, KpiCapturePermission::ROLE_CAPTURE) as $permission) {
            $add($permission->node ? $this->subtree($permission->node) : $this->allNodes($user), $permission->definition ? [$permission->definition->key] : null);
        }

        // Orden del árbol (por id) con Región Administración y sus zonas al final
        return $out->sortBy(fn ($entry, $id) => [OrgNode::atEnd((int) $id), (int) $id]);
    }

    public function canCapture(User $user, OrgNode $node, int $definitionId): bool
    {
        return ($this->capturable($user)->get($node->id)['kpis'] ?? collect())->contains('kpi_definition_id', $definitionId);
    }

    /** ¿Valida algo? (admin, responsables del nivel validador o con permiso "valida") */
    public function isValidator(User $user): bool
    {
        // Primero el acceso al Cascadeo: un nodo o permiso ligado no basta si ya no puede entrar
        if (! $user->canAccessCascadeo()) {
            return false;
        }

        return $user->canManageCascadeo()
            || $user->orgNodes()->where('kind', config('cascadeo.captura.valida_nivel'))->exists()
            || $this->permissions($user, KpiCapturePermission::ROLE_VALIDATE)->isNotEmpty();
    }

    public function canValidate(User $user, KpiResultSubmission $submission): bool
    {
        $node = $submission->node;
        if (! $node || ! $user->canAccessCascadeo() || ! $user->cascadeoCompanies()->contains('id', $node->company_id)) {
            return false;
        }
        if ($user->canManageCascadeo()) {
            return true;
        }

        $branch = $node->ancestorIds()->push($node->id);
        if ($user->orgNodes()->where('kind', config('cascadeo.captura.valida_nivel'))->whereIn('cascadeo_org_nodes.id', $branch)->exists()) {
            return true;
        }

        return $this->permissions($user, KpiCapturePermission::ROLE_VALIDATE)->contains(fn ($p) =>
            ($p->org_node_id === null || $branch->contains($p->org_node_id))
            && ($p->kpi_definition_id === null || $p->kpi_definition_id === $submission->kpi_definition_id));
    }

    /** Capturas pendientes que el usuario puede validar, de la más vieja a la más nueva. */
    public function pendingFor(User $user): Collection
    {
        if (! $this->isValidator($user)) {
            return collect();
        }

        return KpiResultSubmission::with(['node.parent', 'node.users:id,name', 'definition', 'submittedBy:id,name'])
            ->where('status', KpiResultSubmission::PENDING)
            ->orderBy('year')->orderBy('month')->orderBy('id')
            ->get()
            ->filter(fn ($s) => $this->canValidate($user, $s))
            ->values();
    }

    /**
     * Valida capturas: escribe el real (a nombre de quien lo capturó) y suma los niveles de arriba.
     * Un mes cerrado no se toca (hay que reabrirlo).
     *
     * @param Collection<int, KpiResultSubmission> $submissions
     * @return array{validated: int, errors: array<int, string>}
     */
    public function approve(Collection $submissions, User $reviewer): array
    {
        $errors    = [];
        $validated = 0;

        foreach ($submissions->groupBy(fn ($s) => "{$s->year}-{$s->month}") as $group) {
            $first = $group->first();
            if (KpiPeriodClosure::isMonthClosed($first->node->company_id, $first->year, $first->month)) {
                $errors[] = sprintf('%02d/%d está cerrado: reábrelo para validar sus capturas.', $first->month, $first->year);
                continue;
            }

            DB::transaction(function () use ($group, $reviewer, &$validated) {
                $run = KpiImportRun::create([
                    'file_name' => 'Validación de capturas',
                    'origin'    => KpiTarget::ORIGIN_MANUAL,
                    'user_id'   => $reviewer->id,
                    'status'    => 'ok',
                    'rows_read' => $group->count(),
                ]);

                foreach ($group as $submission) {
                    if ($submission->status !== KpiResultSubmission::PENDING || ! $this->canValidate($reviewer, $submission)) {
                        continue;
                    }
                    $this->writer->save([[
                        'type' => 'resultado', 'year' => $submission->year, 'month' => $submission->month, 'week' => KpiResult::WEEK_MONTHLY,
                        'node_id' => $submission->org_node_id, 'definition_id' => $submission->kpi_definition_id, 'value' => (float) $submission->value,
                    ]], KpiTarget::ORIGIN_MANUAL, $submission->submittedBy, $run);

                    $submission->update(['status' => KpiResultSubmission::VALIDATED, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()]);
                    $validated++;
                }

                $this->rollup($group->pluck('org_node_id')->unique(), $group->first()->year, $group->first()->month, $run);
            });
        }

        return ['validated' => $validated, 'errors' => $errors];
    }

    /**
     * Capturas pendientes que quedan sin efecto porque el admin escribió directo ese real (en
     * "Captura de KPIs" o con el Excel): se cierran como rechazadas, con motivo, para que una
     * validación posterior no pise lo del admin. Quien capturó ve el motivo en "Mis capturas".
     *
     * @param KpiImportRun $run la corrida que escribió los reales
     * @return int cuántas se cerraron
     */
    public function supersede(KpiImportRun $run, ?User $admin): int
    {
        $pending = KpiResultSubmission::where('status', KpiResultSubmission::PENDING)->get();
        if ($pending->isEmpty()) {
            return 0;
        }

        $cell    = fn ($row) => "{$row->org_node_id}-{$row->kpi_definition_id}-{$row->year}-{$row->month}";
        $written = KpiResult::with('definition')
            ->where('import_run_id', $run->id)
            ->where('week', KpiResult::WEEK_MONTHLY)
            ->whereIn('org_node_id', $pending->pluck('org_node_id')->unique())
            ->get()
            ->keyBy($cell);

        $closed = 0;
        foreach ($pending as $submission) {
            if (! $result = $written->get($cell($submission))) {
                continue;
            }
            $submission->update([
                'status'      => KpiResultSubmission::REJECTED,
                'reviewed_by' => $admin?->id,
                'reviewed_at' => now(),
                'review_note' => 'El admin capturó directo este real: ' . Scorecard::format((float) $result->value, $result->definition->unit) . '. Tu captura ya no aplica.',
            ]);
            $closed++;
        }

        return $closed;
    }

    public function reject(KpiResultSubmission $submission, User $reviewer, string $note): void
    {
        $submission->update([
            'status' => KpiResultSubmission::REJECTED, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note,
        ]);
    }

    /**
     * Vuelve a sumar accidentes e incidentes hacia arriba con lo ya guardado, igual que el Excel
     * de captura: zona = sus supervisores; región y dirección = sus zonas (accidentes + incidentes
     * donde la ficha los junta). Solo si todos tienen valor; si falta alguno se deja el que hubiera.
     *
     * @param Collection<int, int> $nodeIds nodos que cambiaron
     */
    public function rollup(Collection $nodeIds, int $year, int $month, KpiImportRun $run): void
    {
        $ids = $nodeIds->merge(OrgNode::whereIn('id', $nodeIds)->get()->flatMap(fn ($n) => $n->ancestorIds()))->unique();
        $levels = [OrgNode::KIND_ZONA, OrgNode::KIND_REGION, OrgNode::KIND_DIRECCION];

        foreach ($levels as $kind) {
            foreach (OrgNode::measured()->where('kind', $kind)->whereIn('id', $ids)->get() as $node) {
                $parts = $kind === OrgNode::KIND_ZONA
                    ? OrgNode::measured()->where('parent_id', $node->id)->where('kind', OrgNode::KIND_SUPERVISOR)->get()
                    : OrgNode::measured()->where('kind', OrgNode::KIND_ZONA)->whereIn('id', $node->subtreeIds())->get();
                if ($parts->isEmpty()) {
                    continue;
                }

                $sums = [
                    'accidentes'            => [['accidentes']],
                    'incidentes'            => [['incidentes']],
                    'accidentes_incidentes' => [['accidentes', 'incidentes']],
                ];
                foreach ($sums as $key => [$sources]) {
                    if (! $this->writer->catalogRow($node, $key) || ($kind === OrgNode::KIND_ZONA && $key === 'accidentes_incidentes')) {
                        continue;
                    }
                    $values = $parts->flatMap(fn ($part) => array_map(fn ($source) => $this->stored($part, $source, $year, $month), $sources));
                    // Estricto: 0 accidentes es un valor, no "sin dato"
                    if ($values->containsStrict(null)) {
                        continue;
                    }
                    $this->writer->save([[
                        'type' => 'resultado', 'year' => $year, 'month' => $month, 'week' => KpiResult::WEEK_MONTHLY,
                        'node_id' => $node->id, 'definition_id' => $this->writer->definitionId($key), 'value' => (float) $values->sum(),
                    ]], KpiTarget::ORIGIN_MANUAL, null, $run);
                }
            }
        }
    }

    private function stored(OrgNode $node, string $key, int $year, int $month): ?float
    {
        $value = KpiResult::where([
            'org_node_id' => $node->id, 'kpi_definition_id' => $this->writer->definitionId($key),
            'year' => $year, 'month' => $month, 'week' => KpiResult::WEEK_MONTHLY,
        ])->value('value');

        return $value === null ? null : (float) $value;
    }

    /** KPIs de captura manual del perfil del nodo que sí se miden. */
    private function manualCatalog(OrgNode $node): Collection
    {
        $profile = $node->cascadeoProfile();
        if (! $profile) {
            return collect();
        }

        return $this->manual[$profile] ??= KpiProfileKpi::forProfile($profile)
            ->where('source', KpiProfileKpi::SOURCE_MANUAL)
            ->with('definition')
            ->get()
            ->reject(fn ($row) => in_array($row->definition->key, config('cascadeo.kpis_no_medidos', []), true))
            ->values();
    }

    private function subtree(OrgNode $node): Collection
    {
        return OrgNode::measured()->whereIn('id', $node->subtreeIds())->orderBy('id')->get();
    }

    private function allNodes(User $user): Collection
    {
        return OrgNode::measured()->whereIn('company_id', $user->cascadeoCompanies()->pluck('id'))->orderBy('id')->get();
    }

    /** @return Collection<int, KpiCapturePermission> */
    private function permissions(User $user, string $role): Collection
    {
        return KpiCapturePermission::with(['definition', 'node'])->where(['user_id' => $user->id, 'role' => $role])->get();
    }
}
