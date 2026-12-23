<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiSupervisorTarget;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Meta de litros del supervisor armada con sus dos componentes (cascadeo_supervisor_targets):
 * contado (base de metas, ContadoTargetImporter) y crédito (modelo de metas de crédito,
 * CreditTargetImporter). Cada carga guarda su componente y vuelve a escribir la meta del KPI:
 *
 *   litros_supervisor_contado = true   meta = contado (el real del cubo es solo contado)
 *   litros_supervisor_contado = false  meta = contado + crédito; si falta alguno de los dos, el
 *                                      mes queda sin meta (no se compara venta total contra una
 *                                      meta parcial)
 *
 * Una meta capturada en pantalla nunca se toca: los importadores omiten esos meses.
 */
class SupervisorLitrosTargets
{
    public const CONTADO = 'contado';
    public const CREDITO = 'credito';

    /** @var array<string, bool|null> "nodo-año-mes" => ¿era el supervisor? (null = cubo no cargado) */
    private array $holders = [];

    public function __construct(private KpiValueWriter $writer) {}

    /**
     * Guarda un componente y reescribe la meta del KPI de litros de esos meses.
     *
     * @param array<int, array{node: OrgNode, month: int, value: float}> $values
     * @return int metas de litros escritas o borradas
     */
    public function save(string $component, int $year, array $values, ?User $user, KpiImportRun $run): int
    {
        if (! in_array($component, [self::CONTADO, self::CREDITO], true)) {
            throw new RuntimeException("Componente de meta desconocido: {$component}");
        }

        return DB::transaction(function () use ($component, $year, $values, $user, $run) {
            $entries = [];
            foreach ($values as $v) {
                $row = KpiSupervisorTarget::updateOrCreate(
                    ['org_node_id' => $v['node']->id, 'year' => $year, 'month' => $v['month']],
                    [$component => $v['value']]
                );

                $entries[] = [
                    'type' => 'meta', 'year' => $year, 'month' => $v['month'], 'week' => 0,
                    'node_id' => $v['node']->id, 'definition_id' => $this->litrosId(),
                    'value' => self::total($row->contado, $row->credito),
                ];
            }

            $counts = $this->writer->save($entries, KpiTarget::ORIGIN_CUBO, $user, $run);

            return $counts['targets'] + $counts['deleted'];
        });
    }

    /** Meta de litros a partir de los componentes (ver la regla en la descripción de la clase). */
    public static function total(?float $contado, ?float $credito): ?float
    {
        if (config('cascadeo.litros_supervisor_contado')) {
            return $contado;
        }

        return $contado !== null && $credito !== null ? round($contado + $credito, 2) : null;
    }

    public function litrosId(): int
    {
        return $this->writer->definitionId(SalesCubeLoader::KPI_LITROS)
            ?? throw new RuntimeException('Falta el KPI "' . SalesCubeLoader::KPI_LITROS . '" en el catálogo: corre CascadeoSeeder.');
    }

    public function isManual(OrgNode $node, int $year, int $month): bool
    {
        return KpiTarget::where(['org_node_id' => $node->id, 'kpi_definition_id' => $this->litrosId(), 'year' => $year, 'month' => $month])
            ->where('origin', KpiTarget::ORIGIN_MANUAL)
            ->exists();
    }

    /**
     * ¿La persona era la supervisora en ese mes? Sí, si tiene venta del cubo ese mes; no, si el
     * cubo del mes ya está cargado (su zona tiene litros) y ella no tiene venta; null si el cubo
     * del mes todavía no se carga (no se puede saber: la meta se carga).
     *
     * La boleta es de la PERSONA: las bases de metas trabajan por puesto y traen metas de meses en
     * que la ratio estaba a nombre de otro supervisor.
     */
    public function heldBy(OrgNode $node, int $year, int $month): ?bool
    {
        return $this->holders["{$node->id}-{$year}-{$month}"] ??= (function () use ($node, $year, $month) {
            $litros = $this->litrosId();
            $has    = fn (int $nodeId) => KpiResult::where(['org_node_id' => $nodeId, 'kpi_definition_id' => $litros, 'year' => $year, 'month' => $month])->exists();

            if ($has($node->id)) {
                return true;
            }

            return $node->parent_id && $has($node->parent_id) ? false : null;
        })();
    }

    /** Estado de un mes para un supervisor: si su componente se puede cargar o por qué no. */
    public function status(OrgNode $node, int $year, int $month): string
    {
        return match (true) {
            $this->isManual($node, $year, $month)        => 'manual',
            $this->heldBy($node, $year, $month) === false => 'no_era_supervisor',
            default                                       => 'ok',
        };
    }
}
