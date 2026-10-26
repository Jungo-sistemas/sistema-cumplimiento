<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use RuntimeException;

/**
 * Metas mensuales de CRÉDITO por supervisor (modelo de metas de crédito, JSON
 * "metas_credito_supervisor_*.json"): regiones → zonas → supervisores, cada uno con su número de
 * supervisor FTP (num_sup) y sus metas por mes ("AAAA-MM" => litros; null = no tenía equipo).
 *
 * Es el componente de crédito de la meta de litros del supervisor (SupervisorLitrosTargets). El
 * supervisor se cruza con su nodo por external_key = num_sup. Los supervisores que no están en el
 * árbol del Cascadeo (otras zonas) se cuentan pero no son error. Igual que con contado, se omiten
 * los meses en que la persona no era la supervisora y los meses con meta capturada en pantalla.
 */
class CreditTargetImporter
{
    public function __construct(private SupervisorLitrosTargets $targets) {}

    /**
     * @return array{
     *     run: KpiImportRun,
     *     rows: array<int, array{key: string, supervisor: string, month: int, meta: float, node: OrgNode, status: string}>,
     *     outside: int,
     *     saved: int
     * }
     */
    public function import(string $path, int $year, ?User $user = null, bool $dryRun = false): array
    {
        $data = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data) || ! isset($data['regiones']) || ! is_array($data['regiones'])) {
            throw new RuntimeException("No es un archivo de metas de crédito (falta \"regiones\"): {$path}");
        }

        $nodes = OrgNode::where('is_active', true)
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->where('kind', OrgNode::KIND_SUPERVISOR)
            ->whereNotNull('external_key')
            ->get()
            ->keyBy(fn (OrgNode $n) => SalesCubeLoader::normalizeKey($n->external_key));

        $rows    = [];
        $values  = [];
        $outside = [];

        foreach ($data['regiones'] as $region) {
            foreach ($region['zonas'] ?? [] as $zone) {
                foreach ($zone['supervisores'] ?? [] as $sup) {
                    $key  = SalesCubeLoader::normalizeKey((string) ($sup['num_sup'] ?? ''));
                    $node = $nodes->get($key);
                    if (! $node) {
                        $outside[$key] = true;
                        continue;
                    }

                    foreach ($sup['metas'] ?? [] as $ym => $meta) {
                        if ($meta === null || ! is_numeric($meta) || ! str_starts_with((string) $ym, "{$year}-")) {
                            continue;
                        }
                        $month  = (int) substr((string) $ym, 5, 2);
                        $status = $this->targets->status($node, $year, $month);

                        $rows[] = ['key' => $key, 'supervisor' => (string) ($sup['supervisor'] ?? ''), 'month' => $month, 'meta' => (float) $meta, 'node' => $node, 'status' => $status];
                        if ($status === 'ok') {
                            $values[] = ['node' => $node, 'month' => $month, 'value' => round((float) $meta, 2)];
                        }
                    }
                }
            }
        }

        $run = KpiImportRun::create([
            'file_name' => basename($path),
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => 'ok',
            'rows_read' => count($rows),
        ]);

        $saved = ! $dryRun && $values
            ? $this->targets->save(SupervisorLitrosTargets::CREDITO, $year, $values, $user, $run)
            : 0;

        return ['run' => $run->refresh(), 'rows' => $rows, 'outside' => count($outside), 'saved' => $saved];
    }
}
