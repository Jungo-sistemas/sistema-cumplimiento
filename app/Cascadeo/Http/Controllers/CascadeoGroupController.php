<?php

namespace App\Cascadeo\Http\Controllers;

use App\Cascadeo\Models\GroupKpi;
use App\Cascadeo\Models\GroupObjective;
use App\Cascadeo\Models\GroupUnit;
use App\Cascadeo\Services\Period;
use App\Cascadeo\Services\Scorecard;
use App\Cascadeo\Services\Summary;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Vista de grupo (solo consulta): el grupo y sus unidades de negocio, cada una con la leyenda de qué
 * incluye, sus KPIs con la meta de cada mes (archivos de KPIs y metas mensuales) y sus objetivos del
 * Hoshin. La unidad con el Cascadeo (MDI) muestra su cumplimiento del periodo y liga a su boleta
 * para seguir bajando por el árbol; el resultado del grupo es el promedio de las unidades que
 * tienen resultado (provisional: hoy solo MDI).
 */
class CascadeoGroupController extends Controller
{
    public function __construct(private Scorecard $scorecard) {}

    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->seesCascadeoGroup(), 403);

        // Años con objetivos del Hoshin o con KPIs y metas mensuales
        $years = GroupObjective::query()->distinct()->pluck('year')
            ->merge(GroupKpi::query()->distinct()->pluck('year'))
            ->map(fn ($y) => (int) $y)->unique()->sort()->values();
        $year  = $years->contains((int) $request->input('anio')) ? (int) $request->input('anio') : (int) $years->last();

        $units = GroupUnit::where('is_active', true)
            ->where(fn ($q) => $q->whereHas('objectives', fn ($q) => $q->where('year', $year))
                ->orWhereHas('kpis', fn ($q) => $q->where('year', $year)))
            ->with([
                'company:id,name',
                'objectives' => fn ($q) => $q->where('year', $year),
                'kpis'       => fn ($q) => $q->where('year', $year)->with('targets'),
            ])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        // Periodo de los resultados (el mismo selector Mensual / Anual de la boleta y el resumen)
        $period = Period::fromRequest($request);
        $annual = $request->input('vista') === 'anual';

        // Raíz del Cascadeo por unidad, solo si el usuario la ve (siempre, para director y superadmin),
        // y su boleta del periodo
        $visible = $user->visibleOrgNodeIds();
        $results = $units->mapWithKeys(function (GroupUnit $unit) use ($visible, $period, $annual) {
            $root = $unit->cascadeoRoot();
            if (! $root || ! $visible->contains($root->id)) {
                return [$unit->id => null];
            }

            $card  = $this->scorecard->build($root, $period->year, $period->month, $annual);
            $parts = Summary::contributions($card);
            $links = self::links($unit, $card['items']->keyBy('key'));

            return [$unit->id => [
                'root'     => $root,
                'total'    => $card['total'],
                'status'   => $card['status'],
                'measured' => $parts['weight_total'] > 0 ? round(100 * $parts['weight_measured'] / $parts['weight_total']) : 0,
                'links'    => $links,
                'hoshin'   => self::hoshinTotal($links),
                // Su árbol hasta gerentes de zona para el árbol de INTERA: dirección → regiones → zonas
                'children' => $this->scorecard->children($root, $period->year, $period->month, $annual)
                    ->map(fn (array $region) => [
                        'zones' => $this->scorecard->children($region['node'], $period->year, $period->month, $annual),
                    ] + $region),
            ]];
        });

        $totals = $results->filter()->pluck('total')->filter(fn ($t) => $t !== null);

        return view('cascadeo.group', [
            'groupName'   => config('cascadeo.grupo.nombre'),
            'year'        => $year,
            'years'       => $years,
            'units'       => $units,
            'results'     => $results,
            'groupTotal'  => $totals->isEmpty() ? null : round($totals->avg(), 1),
            'groupCount'  => $totals->count(),
            'selected'    => $units->firstWhere('id', (int) $request->input('unidad'))?->id,
            'annual'      => $annual,
            'vista'       => $annual ? 'anual' : null,
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
            'monthLabel'  => $period->monthLabel(),
            // Mes que se resalta en la tabla de metas mensuales (si el periodo es del mismo año)
            'kpiMonth'    => $period->year === $year ? $period->month : null,
        ]);
    }

    /**
     * KPIs de la boleta ligados a cada objetivo de la unidad (cascadeo.grupo.kpis), con su meta,
     * real y cumplimiento del periodo tal como los calcula la boleta. Un KPI ligado que no está en
     * la boleta de la raíz (p. ej. NPS en dirección) queda fuera.
     *
     * @return array<int, array<int, array>> No. del Excel => ítems de la boleta
     */
    private static function links(GroupUnit $unit, \Illuminate\Support\Collection $items): array
    {
        $config = collect(config('cascadeo.grupo.kpis', []))
            ->first(fn ($links, $name) => mb_strtolower($name) === mb_strtolower($unit->name)) ?? [];

        $out = [];
        foreach ($unit->objectives as $objective) {
            $out[$objective->number] = collect($config[$objective->number] ?? [])
                ->map(fn (string $key) => $items->get($key))
                ->filter()
                ->values()
                ->all();
        }

        return $out;
    }

    /**
     * Cumplimiento de los KPIs del Hoshin: promedio ponderado (con los pesos de la boleta) de los
     * ligados que tienen meta y real, como la calificación de la boleta. null si ninguno tiene.
     */
    private static function hoshinTotal(array $links): ?float
    {
        $items  = collect($links)->flatten(1)->unique('key')->whereNotNull('pct');
        $weight = (float) $items->sum('weight');

        return $weight > 0 ? round($items->sum(fn ($i) => $i['weight'] * $i['pct']) / $weight, 1) : null;
    }
}
