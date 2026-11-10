<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reglas comunes para escribir metas y resultados del Cascadeo, las use la plantilla CSV
 * (KpiCsvImporter) o la pantalla de captura (CascadeoCaptureController):
 *
 *   - el nodo existe, está activo y su empresa tiene el Cascadeo;
 *   - el KPI aplica al perfil del nodo (y, en captura manual, es un KPI manual cuando se pide);
 *   - el mes no está cerrado — salvo cargas desde los cubos, que no se bloquean;
 *   - todo o nada: se guarda en una sola transacción.
 *
 * Una entrada válida es: [type, year, month, week, node_id, definition_id, value]
 * con value = null para borrar el valor existente.
 */
class KpiValueWriter
{
    /** @var array<int, OrgNode|null> */
    private array $nodes = [];

    /** @var array<string, array<string, KpiProfileKpi>> perfil => [kpi key => fila del catálogo] */
    private array $catalogs = [];

    /** @var array<string, int>|null */
    private ?array $definitionIds = null;

    /** @var array<string, bool> "empresa-año-mes" => cerrado */
    private array $closed = [];

    /** @var array<int>|null empresas permitidas; null = todas las habilitadas en config */
    private ?array $companyIds = null;

    /** Limita la escritura a ciertas empresas (p. ej. las del admin que captura). */
    public function onlyCompanies(array $companyIds): self
    {
        $this->companyIds = $companyIds;
        $this->nodes      = [];

        return $this;
    }

    public function node(int|string $id): ?OrgNode
    {
        if (! ctype_digit((string) $id)) {
            return null;
        }

        $id = (int) $id;

        if (! array_key_exists($id, $this->nodes)) {
            $allowed = array_intersect(
                config('cascadeo.company_ids', []),
                $this->companyIds ?? config('cascadeo.company_ids', [])
            );

            $this->nodes[$id] = OrgNode::where('id', $id)
                ->where('is_active', true)
                ->whereIn('company_id', $allowed)
                ->first();
        }

        return $this->nodes[$id];
    }

    public function definitionId(string $key): ?int
    {
        $this->definitionIds ??= KpiDefinition::pluck('id', 'key')->all();

        return $this->definitionIds[$key] ?? null;
    }

    /** Fila del catálogo del perfil del nodo para ese KPI (visible), o null si no aplica. */
    public function catalogRow(OrgNode $node, string $key): ?KpiProfileKpi
    {
        return $this->catalog($node)[$key] ?? null;
    }

    /** @return array<string, KpiProfileKpi> catálogo (visible) del perfil del nodo, por clave del KPI */
    public function catalog(OrgNode $node): array
    {
        $profile = $node->cascadeoProfile();

        if (! $profile) {
            return [];
        }

        return $this->catalogs[$profile] ??= KpiProfileKpi::forProfile($profile)
            ->with('definition')
            ->get()
            ->keyBy(fn ($row) => $row->definition->key)
            ->all();
    }

    public function isClosed(int $companyId, int $year, int $month): bool
    {
        return $this->closed["{$companyId}-{$year}-{$month}"]
            ??= KpiPeriodClosure::isMonthClosed($companyId, $year, $month);
    }

    public static function parseNumber(?string $raw): ?float
    {
        $clean = str_replace(['$', '%', ',', ' '], '', trim((string) $raw));

        return is_numeric($clean) ? (float) $clean : null;
    }

    /**
     * Guarda las entradas en una transacción. value = null borra el registro.
     *
     * @return array{targets:int, results:int, deleted:int}
     */
    public function save(array $entries, string $origin, ?User $user, KpiImportRun $run): array
    {
        return DB::transaction(function () use ($entries, $origin, $user, $run) {
            $counts = ['targets' => 0, 'results' => 0, 'deleted' => 0];
            $audit  = ['origin' => $origin, 'captured_by' => $user?->id, 'import_run_id' => $run->id];

            foreach ($entries as $e) {
                $keys = [
                    'org_node_id'       => $e['node_id'],
                    'kpi_definition_id' => $e['definition_id'],
                    'year'              => $e['year'],
                    'month'             => $e['month'],
                ];

                $isTarget = $e['type'] === 'meta';
                $query    = $isTarget ? KpiTarget::where($keys) : KpiResult::where($keys + ['week' => $e['week']]);

                if ($e['value'] === null) {
                    $counts['deleted'] += $query->delete();
                    continue;
                }

                if ($isTarget) {
                    KpiTarget::updateOrCreate($keys, ['target' => $e['value']] + $audit);
                    $counts['targets']++;
                } else {
                    KpiResult::updateOrCreate($keys + ['week' => $e['week']], ['value' => $e['value']] + $audit);
                    $counts['results']++;
                }
            }

            $run->update([
                'targets_saved' => $counts['targets'],
                'results_saved' => $counts['results'],
            ]);

            return $counts;
        });
    }
}
