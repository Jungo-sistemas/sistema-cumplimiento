<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiProfileKpi;
use App\Cascadeo\Models\OrgNode;

/**
 * Plantilla CSV de captura del Cascadeo para un mes: una fila de meta y una de resultado por
 * cada nodo activo y cada KPI de su perfil (solo los manuales, salvo $includeAuto). Las columnas
 * de nombres son de referencia para quien captura; KpiCsvImporter las ignora.
 */
class KpiCsvTemplate
{
    public const COLUMNS = ['tipo', 'anio', 'mes', 'corte', 'nodo_id', 'nodo', 'responsable', 'kpi', 'kpi_nombre', 'unidad', 'valor'];

    /**
     * @param  array<int>  $companyIds
     * @return array<int, array<int, string|int>>
     */
    public function rows(array $companyIds, int $year, int $month, bool $includeAuto = false): array
    {
        $nodes = OrgNode::where('is_active', true)
            ->whereIn('company_id', $companyIds)
            ->with('users:id,name')
            ->orderBy('id')
            ->get();

        $rows = [];

        foreach ($nodes as $node) {
            $catalog = $node->kpiCatalog()
                ->when(! $includeAuto, fn ($c) => $c->where('source', KpiProfileKpi::SOURCE_MANUAL));

            $responsible = $node->users->pluck('name')->join(', ');

            foreach ($catalog as $kpi) {
                foreach (['meta', 'resultado'] as $type) {
                    $rows[] = [
                        $type, $year, $month, '', $node->id, $node->name, $responsible,
                        $kpi->definition->key, $kpi->display_name, $kpi->definition->unit, '',
                    ];
                }
            }
        }

        return $rows;
    }

    /** Escribe el CSV (con BOM, para que Excel respete los acentos) en un recurso abierto. */
    public function write($handle, array $rows): void
    {
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
    }
}
