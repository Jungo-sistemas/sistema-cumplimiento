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
    public function __construct(private Scorecard $scorecard) {}

    /**
     * @return array{
     *     tree: array<int, array>,
     *     rows: Collection<int, array>,
     *     columns: array<string, string>,
     *     hidden_columns: int
     * }
     */
    public function build(User $user, int $year, int $month, bool $annual = false): array
    {
        $rows = collect();
        $tree = $user->cascadeoRootNodes()
            ->map(fn (OrgNode $root) => $this->branch($root, $year, $month, $annual, 0, $rows))
            ->all();

        [$columns, $hidden] = $this->columns($rows);

        return ['tree' => $tree, 'rows' => $rows, 'columns' => $columns, 'hidden_columns' => $hidden];
    }

    /** Nodo con su boleta, tendencia y puntos medidos; sus hijos activos debajo (recursivo). */
    private function branch(OrgNode $node, int $year, int $month, bool $annual, int $depth, Collection $rows): array
    {
        $node->loadMissing('users:id,name');

        $card     = $this->scorecard->build($node, $year, $month, $annual);
        $previous = $month > 1 ? $this->scorecard->build($node, $year, $month - 1, $annual)['total'] : null;
        $weight   = $card['items']->sum('weight');

        $entry = [
            'node'     => $node,
            'card'     => $card,
            'depth'    => $depth,
            // Puntos de la ficha (normalizada a 100) que hoy tienen meta y resultado
            'measured' => $weight > 0 ? round($card['items']->whereNotNull('pct')->sum('weight') / $weight * 100) : 0,
            // Diferencia en puntos de % contra el mes anterior (en anual: contra el acumulado al mes anterior)
            'trend'    => $card['total'] !== null && $previous !== null ? round($card['total'] - $previous, 1) : null,
        ];
        $rows->push($entry);

        $entry['children'] = $node->children()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(fn (OrgNode $child) => $this->branch($child, $year, $month, $annual, $depth + 1, $rows))
            ->all();

        return $entry;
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
