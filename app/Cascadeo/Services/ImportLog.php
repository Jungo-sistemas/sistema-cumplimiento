<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDriverTarget;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiLeverValue;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiSalesPlan;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Bitácora de cargas en pantalla (cascadeo_import_runs). La tabla no guarda la fuente ni el mes:
 * la fuente sale del nombre del archivo que pone cada cargador, y el mes de los datos que la carga
 * dejó (metas, reales y palancas con su import_run_id).
 */
final class ImportLog
{
    /** Fuentes en el orden del cierre (cascadeo:cierre). "when": cuándo se espera. */
    public const SOURCES = [
        'cubo'     => ['label' => 'Cubo de ventas',             'when' => 'Cada corte semanal y al cierre'],
        'kpi'      => ['label' => 'Plataforma KPI',             'when' => 'Cada corte semanal y al cierre'],
        'contado'  => ['label' => 'Metas de contado',           'when' => 'Al arrancar el mes'],
        'credito'  => ['label' => 'Metas de crédito',           'when' => 'Cuando llega un archivo nuevo (todo el año)'],
        'finanzas' => ['label' => 'Reportes de Finanzas',       'when' => 'Cuando Finanzas entrega el mes'],
        'utilidad' => ['label' => 'Utilidad de supervisores',   'when' => 'Cuando Finanzas entrega el archivo del mes'],
        'plan'     => ['label' => 'Plan de venta',              'when' => 'Una vez al año'],
        'nuevos'   => ['label' => 'Metas de nuevos clientes',   'when' => 'Una vez al año'],
        'captura'  => ['label' => 'Captura (pantalla y Excel)', 'when' => 'Durante el mes'],
        'otro'     => ['label' => 'Otra carga',                 'when' => ''],
    ];

    /** Fuente de una carga según el nombre que le pone su cargador. */
    public static function source(KpiImportRun $run): string
    {
        $name = mb_strtolower((string) $run->file_name);

        return match (true) {
            str_contains($name, 'ventassup')                        => 'cubo',
            str_starts_with($name, 'dashboard kpi')                 => 'kpi',
            str_starts_with($name, mb_strtolower(SalesPlan::RUN_PREFIX)) => 'plan',
            str_starts_with($name, mb_strtolower(NewCustomerTargets::RUN_PREFIX)) => 'nuevos',
            str_starts_with($name, 'finanzas')                      => 'finanzas',
            str_contains($name, 'utilidad')                         => 'utilidad',
            str_contains($name, 'credito') || str_contains($name, 'crédito') => 'credito',
            str_contains($name, 'meta') && str_ends_with($name, '.csv') => 'contado',
            $run->origin === KpiTarget::ORIGIN_MANUAL               => 'captura',
            default                                                 => 'otro',
        };
    }

    public static function label(string $source): string
    {
        return self::SOURCES[$source]['label'] ?? self::SOURCES['otro']['label'];
    }

    /**
     * Cargas que dejaron datos de nodos de la empresa, más las que no dejaron nada (pruebas,
     * fallidas, sin cambios), que no tienen empresa y se muestran a todos los admin.
     */
    public function runs(Company $company): Builder
    {
        $models = [KpiResult::class, KpiTarget::class, KpiLeverValue::class, KpiDriverTarget::class, KpiSalesPlan::class];
        $any    = fn (string $model) => $model::query()->whereNotNull('import_run_id')->select('import_run_id');
        // El plan de venta va por zona (external_key), lo demás por nodo
        $mine   = fn (string $model) => $any($model)->when(
            $model === KpiSalesPlan::class,
            fn ($q) => $q->whereIn('zone_key', OrgNode::where('company_id', $company->id)->select('external_key')),
            fn ($q) => $q->whereIn('org_node_id', OrgNode::where('company_id', $company->id)->select('id')),
        );

        return KpiImportRun::query()->where(function (Builder $q) use ($models, $mine, $any) {
            foreach ($models as $model) {
                $q->orWhereIn('id', $mine($model));
            }
            $q->orWhere(function (Builder $q) use ($models, $any) {
                foreach ($models as $model) {
                    $q->whereNotIn('id', $any($model));
                }
            });
        });
    }

    /**
     * Qué tiene el mes, por fuente: cuántas metas, reales y renglones de detalle (palancas, metas por
     * chofer, plan por zona) del mes dejó cada fuente y la última carga que escribió algo. Si una
     * carga vuelve a escribir un dato, el dato queda a su nombre. La meta de contado del supervisor
     * (cascadeo_supervisor_targets) no guarda su carga: la fuente se ve por las metas por chofer.
     *
     * @return Collection<string, array{key:string, label:string, when:string, targets:int, results:int, detail:int, last:?KpiImportRun}>
     */
    public function month(Company $company, int $year, int $month): Collection
    {
        $nodes = OrgNode::where('company_id', $company->id)->select('id');
        $count = fn (string $model, ?callable $extra = null) => $model::query()
            ->whereIn('org_node_id', clone $nodes)
            ->where('year', $year)->where('month', $month)
            ->whereNotNull('import_run_id')
            ->when($extra, $extra)
            ->groupBy('import_run_id')
            ->selectRaw('import_run_id, count(*) as n')
            ->pluck('n', 'import_run_id');

        // Detalle: palancas, metas por chofer (metas de contado) y plan por zona (plan de venta)
        $detail = $count(KpiLeverValue::class);
        foreach ([$count(KpiDriverTarget::class), KpiSalesPlan::query()
            ->whereIn('zone_key', OrgNode::where('company_id', $company->id)->select('external_key'))
            ->where('year', $year)->where('month', $month)->whereNotNull('import_run_id')
            ->groupBy('import_run_id')->selectRaw('import_run_id, count(*) as n')->pluck('n', 'import_run_id')] as $more) {
            foreach ($more as $runId => $n) {
                $detail[$runId] = ($detail[$runId] ?? 0) + $n;
            }
        }

        $byRun = [
            'targets' => $count(KpiTarget::class),
            'results' => $count(KpiResult::class),
            'detail'  => $detail,
        ];

        $runIds = collect($byRun)->flatMap(fn ($c) => $c->keys())->unique();
        $runs   = KpiImportRun::with('user:id,name')->whereIn('id', $runIds)->get();

        $rows = collect(self::SOURCES)->map(fn ($s, $key) => [
            'key' => $key, 'label' => $s['label'], 'when' => $s['when'],
            'targets' => 0, 'results' => 0, 'detail' => 0, 'last' => null,
        ]);

        foreach ($runs as $run) {
            $row = $rows[self::source($run)];
            foreach ($byRun as $kind => $counts) {
                $row[$kind] += (int) ($counts[$run->id] ?? 0);
            }
            if (! $row['last'] || $run->created_at > $row['last']->created_at) {
                $row['last'] = $run;
            }
            $rows[self::source($run)] = $row;
        }

        // "Otra carga" solo si la hubo
        return $rows->reject(fn ($r) => $r['key'] === 'otro' && ! $r['last']);
    }
}
