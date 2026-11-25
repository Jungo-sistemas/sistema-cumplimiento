<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDefinition;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Resumen del Cascadeo: el árbol que ve el usuario con la boleta de cada nodo (la misma de
 * Scorecard, calculada al momento desde metas y resultados) y un mapa de calor personas × KPIs.
 *
 * Cada nivel se calcula por separado: el % de un nodo no es la suma del de sus hijos.
 */
class Summary
{
    /** @var array<int, mixed>|null ids de nodo permitidos por el filtro de zonas (null = todos) */
    private ?array $allowed = null;

    /** @var array<int, mixed>|null con filtro: los niveles de arriba, que solo muestran parte de su equipo */
    private ?array $partial = null;

    public function __construct(private Scorecard $scorecard) {}

    /**
     * @return array{
     *     tree: array<int, array>,
     *     rows: Collection<int, array>,
     *     columns: array<string, string>,
     *     hidden_columns: int
     * }
     */
    public function build(User $user, int $year, int $month, bool $annual = false, array $zoneIds = []): array
    {
        // Muchas boletas de los mismos nodos (una por mes para la tendencia): se leen una sola vez
        $this->scorecard->remember();

        // Filtro de zonas (dirección y regionales): solo esas zonas con su equipo y los niveles
        // de arriba que las contienen
        $this->allowed = $this->partial = null;
        if ($zoneIds) {
            $zones   = OrgNode::whereIn('id', $zoneIds)->get();
            $inside  = $zones->flatMap(fn (OrgNode $zone) => $zone->subtreeIds());
            $above   = $zones->flatMap(fn (OrgNode $zone) => $zone->ancestorIds())->diff($inside);
            $this->allowed = $inside->merge($above)->flip()->all();
            // Niveles de arriba con solo parte de su equipo a la vista
            $this->partial = $above->flip()->all();
        }

        $rows = collect();
        $tree = $user->cascadeoRootNodes()
            ->map(fn (OrgNode $root) => $this->branch($root, $year, $month, $annual, 0, $rows))
            ->all();

        [$columns, $hidden] = $this->columns($rows);

        return ['tree' => $tree, 'rows' => $rows, 'columns' => $columns, 'hidden_columns' => $hidden];
    }

    /**
     * Nodo con su boleta, tendencia y puntos medidos; sus hijos activos debajo (recursivo). Los
     * nodos fuera del piloto (is_measured = false) van sin boleta y no entran al mapa de calor.
     */
    private function branch(OrgNode $node, int $year, int $month, bool $annual, int $depth, Collection $rows): array
    {
        $node->loadMissing('users:id,name', 'parent');

        if (! $node->is_measured) {
            $entry = [
                'node' => $node, 'in_pilot' => false, 'depth' => $depth, 'measured' => 0, 'trend' => null, 'series' => [],
                'card' => ['node' => $node, 'items' => collect(), 'total' => null],
            ];
        } else {
            $card   = $this->scorecard->build($node, $year, $month, $annual);
            $weight = $card['items']->sum('weight');

            // Cumplimiento general de cada mes del año hasta el elegido (en anual: acumulado a cada mes)
            $series = [];
            foreach (range(1, $month) as $m) {
                $series[$m] = $m === $month ? $card['total'] : $this->scorecard->build($node, $year, $m, $annual, withReference: false)['total'];
            }
            $previous = $series[$month - 1] ?? null;

            $entry = [
                'node'     => $node,
                'in_pilot' => true,
                'card'     => $card,
                'depth'    => $depth,
                // Puntos de la ficha (normalizada a 100) que hoy tienen meta y resultado
                'measured' => $weight > 0 ? round($card['items']->whereNotNull('pct')->sum('weight') / $weight * 100) : 0,
                // Diferencia en puntos de % contra el mes anterior (en anual: contra el acumulado al mes anterior)
                'trend'    => $card['total'] !== null && $previous !== null ? round($card['total'] - $previous, 1) : null,
                'series'   => $series,
            ];
            // Se reserva su lugar (orden del árbol) y se completa al final, ya con el aporte de su equipo
            $position = $rows->count();
            $rows->push($entry);
        }
        $card = $entry['card'];

        // Primero lo medido (el piloto) y luego el resto del organigrama
        $entry['children'] = $node->children()
            ->where('is_active', true)
            ->orderByDesc('is_measured')
            ->orderBy('id')
            ->get()
            ->filter(fn (OrgNode $child) => $this->allowed === null || isset($this->allowed[$child->id]))
            ->map(fn (OrgNode $child) => $this->branch($child, $year, $month, $annual, $depth + 1, $rows))
            ->values()
            ->all();

        // En el árbol se abren por omisión las ramas con datos (con el organigrama completo, la del piloto)
        $entry['has_data'] = $card['total'] !== null || collect($entry['children'])->contains('has_data', true);

        $entry['team'] = $entry['in_pilot']
            ? self::team($card, collect($entry['children'])->where('in_pilot', true)->pluck('card'))
            : [];
        // Con filtro de zonas, el resto de un nivel de arriba incluye zonas no elegidas: no se muestra
        if (isset($this->partial[$node->id])) {
            $entry['team'] = array_map(fn ($kpi) => ['rest' => null] + $kpi, $entry['team']);
        }

        if (isset($position)) {
            $rows->put($position, $entry);
        }

        return $entry;
    }

    /**
     * Aporte de cada persona del equipo al resultado del jefe, en los KPIs que se reparten (litros,
     * nuevos clientes, utilidad, margen, gasto; Scorecard::splitsAmong): su resultado y qué % es
     * del total del jefe, de mayor a menor, más el resto que no está a nombre de nadie del equipo
     * (en la zona: planta, ajustes, ventas sin supervisor).
     *
     * @param Collection<int, array> $children boletas de los hijos medidos
     * @return array<int, array{key: string, name: string, unit: string, total: float, rows: array<int, array>, rest: ?array}>
     */
    public static function team(array $card, Collection $children): array
    {
        $team = [];

        foreach ($card['items'] as $item) {
            if ($item['result'] === null || ! Scorecard::splitsAmong($item, $children)) {
                continue;
            }

            $rows = $children
                ->map(function (array $child) use ($item) {
                    $match = $child['items']->firstWhere('key', $item['key']);

                    return $match && $match['result'] !== null ? [
                        'node'  => $child['node'],
                        'name'  => Scorecard::responsibleName($child['node']),
                        'value' => $match['result'],
                        'share' => Scorecard::shareOf($item, $match),
                        'pct'   => $match['pct'],
                        // Plan de la Plataforma KPI de cada supervisor (litros), para los perfiles de arriba
                        'plan'     => $match['plan_cut'] ?? null,
                        'plan_pct' => $match['plan_pct'] ?? null,
                    ] : null;
                })
                ->filter()
                ->sortByDesc('value')
                ->values();

            if ($rows->isEmpty()) {
                continue;
            }

            $team[] = [
                'key'   => $item['key'],
                'name'  => $item['name'],
                'unit'  => $item['unit'],
                'total' => $item['result'],
                'rows'  => $rows->all(),
                'rest'  => Scorecard::remainder($item, $children),
            ];
        }

        return $team;
    }

    /**
     * Columnas del mapa de calor: los KPIs de los perfiles del árbol, en orden de aparición. Se
     * ocultan los que no tienen dato en ningún nodo (p. ej. capturas manuales pendientes).
     *
     * @return array{0: array<string, string>, 1: int} [clave => nombre del KPI, cuántos se ocultaron]
     */
    private function columns(Collection $rows): array
    {
        $keys = $rows->flatMap(fn ($row) => $row['card']['items']->pluck('key'))->unique()->values();
        $withData = $rows->flatMap(fn ($row) => $row['card']['items']->whereNotNull('pct')->pluck('key'))->unique();
        $names = KpiDefinition::whereIn('key', $keys)->pluck('name', 'key');

        $columns = $keys->filter(fn ($key) => $withData->contains($key))
            ->mapWithKeys(fn ($key) => [$key => $names[$key] ?? $key])
            ->all();

        return [$columns, $keys->count() - count($columns)];
    }

    /**
     * De dónde salen los puntos de un nodo. El general es el promedio de los KPIs medidos ponderado
     * por su peso, así que cada KPI aporta peso × cumplimiento ÷ peso medido; la suma de los
     * aportes es el general.
     *
     * @return array{measured: Collection<int, array>, unmeasured: Collection<int, array>, weight_measured: float, weight_total: float}
     */
    public static function contributions(array $card): array
    {
        $measured = $card['items']->whereNotNull('pct');
        $weight   = (float) $measured->sum('weight');

        return [
            'measured' => $measured
                ->map(fn ($item) => $item + ['points' => $weight > 0 ? round($item['weight'] * $item['pct'] / $weight, 1) : 0.0])
                ->sortByDesc('points')
                ->values(),
            'unmeasured'      => $card['items']->whereNull('pct')->values(),
            'weight_measured' => $weight,
            'weight_total'    => (float) $card['items']->sum('weight'),
        ];
    }

    /**
     * Tono del semáforo para el resumen: hasta 100 % el semáforo normal; arriba de 100 % el verde
     * se intensifica (la barra ya no crece).
     */
    public static function heat(?float $pct): string
    {
        $verde   = config('cascadeo.semaforo.verde', 100);
        $naranja = config('cascadeo.semaforo.naranja', 80);

        return match (true) {
            $pct === null    => 'none',
            $pct >= 150      => 'green-3',
            $pct >= 120      => 'green-2',
            $pct >= $verde   => 'green',
            $pct >= $naranja => 'gold',
            default          => 'red',
        };
    }

    /** Ancho de la barra: de 0 a 100 % (lo que pase de 100 se ve en el tono, no en el largo). */
    public static function barWidth(?float $pct): float
    {
        return $pct === null ? 0.0 : max(0.0, min(100.0, $pct));
    }
}
