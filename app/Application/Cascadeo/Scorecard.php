<?php

namespace App\Application\Cascadeo;

use App\Models\KpiDefinition;
use App\Models\KpiResult;
use App\Models\KpiTarget;
use App\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Boleta de KPIs de un nodo del Cascadeo para un mes: catálogo de su perfil + meta + resultado
 * del último corte cargado + % de cumplimiento + semáforo + calificación ponderada.
 *
 * Un KPI sin meta o sin resultado queda "Sin datos" y no entra en la calificación; la
 * calificación general se normaliza sobre el peso de los KPIs que sí tienen datos.
 */
class Scorecard
{
    public function build(OrgNode $node, int $year, int $month): array
    {
        $catalog = $node->kpiCatalog();
        $defIds  = $catalog->pluck('kpi_definition_id');

        $targets = KpiTarget::where('org_node_id', $node->id)
            ->where('year', $year)
            ->where('month', $month)
            ->whereIn('kpi_definition_id', $defIds)
            ->pluck('target', 'kpi_definition_id');

        // El valor es acumulado desde el día 1: el resultado del mes es el del último corte.
        $results = KpiResult::where('org_node_id', $node->id)
            ->where('year', $year)
            ->where('month', $month)
            ->whereIn('kpi_definition_id', $defIds)
            ->orderByDesc('week')
            ->get()
            ->unique('kpi_definition_id')
            ->keyBy('kpi_definition_id');

        $objectiveIndex = $catalog->pluck('objective')->filter()->unique()->values()->flip();

        $items = $catalog->map(function ($row) use ($targets, $results, $objectiveIndex) {
            $definition = $row->definition;
            $target     = isset($targets[$row->kpi_definition_id]) ? (float) $targets[$row->kpi_definition_id] : null;
            $result     = $results->get($row->kpi_definition_id);
            $value      = $result ? (float) $result->value : null;

            $pct = ($target !== null && $value !== null)
                ? self::compliance($target, $value, $definition->isLowerBetter())
                : null;

            return [
                'key'             => $definition->key,
                'name'            => $row->display_name,
                'objective'       => $row->objective,
                'objective_index' => $row->objective !== null ? $objectiveIndex[$row->objective] + 1 : null,
                'weight'          => (float) $row->weight,
                'levers'          => $row->levers ?? [],
                'source'          => $row->source,
                'target_note'     => $row->target_note,
                'unit'            => $definition->unit,
                'lower_better'    => $definition->isLowerBetter(),
                'target'          => $target,
                'result'          => $value,
                'week'            => $result?->week,
                'pct'             => $pct,
                'status'          => self::status($pct),
            ];
        });

        $withData    = $items->whereNotNull('pct');
        $weightTotal = $withData->sum('weight');

        $total = $weightTotal > 0
            ? round($withData->sum(fn ($it) => $it['weight'] * $it['pct']) / $weightTotal, 1)
            : null;

        return [
            'node'      => $node,
            'items'     => $items->values(),
            'total'     => $total,
            'status'    => self::status($total),
            'counts'    => [
                'green' => $items->where('status.color', 'green')->count(),
                'gold'  => $items->where('status.color', 'gold')->count(),
                'red'   => $items->where('status.color', 'red')->count(),
                'none'  => $items->where('status.color', 'none')->count(),
            ],
            'with_data' => $withData->count(),
            'top'       => $withData->sortByDesc(fn ($it) => $it['weight'] * $it['pct'])->first(),
            // null = sin resultados · 0 = solo valores mensuales · 1-6 = último corte semanal
            'last_week' => $items->pluck('week')->reject(fn ($w) => $w === null)->max(),
        ];
    }

    /**
     * Boletas de los nodos del nivel inmediato inferior (para el "Desglose del resultado").
     *
     * @return Collection<int, array>
     */
    public function children(OrgNode $node, int $year, int $month): Collection
    {
        return $node->children()
            ->where('is_active', true)
            ->with('users:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (OrgNode $child) => $this->build($child, $year, $month));
    }

    /** % de cumplimiento. Si "menos es mejor" (gasto, cartera) se invierte: meta / real. */
    public static function compliance(float $target, float $result, bool $lowerBetter): ?float
    {
        if ($lowerBetter) {
            if ($result <= 0) {
                return $target >= 0 ? 100.0 : null;
            }

            return round($target / $result * 100, 1);
        }

        if ($target == 0.0) {
            return null;
        }

        return round($result / $target * 100, 1);
    }

    public static function status(?float $pct): array
    {
        if ($pct === null) {
            return ['color' => 'none', 'label' => 'Sin datos'];
        }

        $verde   = config('cascadeo.semaforo.verde', 100);
        $naranja = config('cascadeo.semaforo.naranja', 80);

        return match (true) {
            $pct >= $verde   => ['color' => 'green', 'label' => 'En meta'],
            $pct >= $naranja => ['color' => 'gold', 'label' => 'Requiere atención'],
            default          => ['color' => 'red', 'label' => 'Fuera de meta'],
        };
    }

    public static function format(?float $value, string $unit): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($unit) {
            KpiDefinition::UNIT_MONEDA     => '$' . number_format($value, 0),
            KpiDefinition::UNIT_LITROS     => number_format($value, 0) . ' L',
            KpiDefinition::UNIT_PORCENTAJE => number_format($value, 2) . '%',
            KpiDefinition::UNIT_PUNTOS     => number_format($value, 0) . ' pts',
            default                        => number_format($value, 0),
        };
    }

    /** Nombre a mostrar del nodo: su responsable (o responsables) o, si no tiene, el nombre del nodo. */
    public static function responsibleName(OrgNode $node): string
    {
        $names = $node->relationLoaded('users') ? $node->users->pluck('name') : $node->users()->pluck('name');

        return $names->isNotEmpty() ? $names->join(', ') : $node->name;
    }

    public static function levelLabel(OrgNode $node): string
    {
        return match ($node->cascadeoProfile()) {
            OrgNode::PROFILE_DIRECCION      => 'Dirección',
            OrgNode::PROFILE_REGION         => 'Gerente regional',
            OrgNode::PROFILE_ZONA           => 'Gerente de zona',
            OrgNode::PROFILE_SUPERVISOR_ATQ => 'Supervisor ATQ',
            OrgNode::PROFILE_SUPERVISOR_EC  => 'Supervisor EC',
            default                         => ucfirst($node->kind),
        };
    }

    /** Ruta desde un nodo raíz visible hasta el nodo actual, para el breadcrumb. */
    public static function trail(OrgNode $node, User $user): Collection
    {
        $visible = $user->visibleOrgNodeIds();
        $trail   = collect();

        for ($current = $node; $current && $visible->contains($current->id); $current = $current->parent) {
            $trail->prepend($current);
        }

        return $trail;
    }
}
