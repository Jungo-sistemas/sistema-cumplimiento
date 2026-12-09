<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiDriverTarget;
use App\Cascadeo\Models\KpiImportRun;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Metas mensuales de CONTADO por supervisor (export de la base de metas). Dos archivos:
 *
 *   supervisores  tipo, perfil, correo, supervisor, empleados, meta_supervisor
 *   choferes      tipo, supervisor_correo, supervisor, chofer, chofer_nombre, meta_chofer, porcentaje
 *
 * Con columna "mes" un archivo trae varios meses del año; sin ella, es del mes que se indica.
 * La de supervisor es el componente de contado de la meta de su KPI de litros
 * (SupervisorLitrosTargets: contado + crédito); la de chofer alimenta la palanca de cumplimiento
 * por chofer.
 *
 * El supervisor se cruza con su nodo por el correo de la persona asignada: igual, o con el mismo
 * usuario antes de la @ (las cuentas del piloto son @example.com); si no, por nombre.
 *
 * Archivo de todas las zonas (con zona_id y zona): un supervisor con ratios en dos zonas suma sus
 * metas del mes (su real del cubo también es de todas sus zonas); los renglones sin supervisor
 * (NULL) son puestos vacantes y se omiten sin error; la columna "tipo" (ATQ/EC) fija el segmento
 * del nodo, que decide su ficha (11 nov 2026).
 *
 * La boleta es de la PERSONA. La base de metas trabaja por puesto (perfil) y pone el nombre de
 * quien lo ocupa hoy, así que trae metas de meses en que esa persona todavía no era la
 * supervisora (p. ej. los meses en que la ratio estaba a nombre de otro supervisor en FTP).
 * Esos meses se omiten: si el cubo del mes ya está cargado y la persona no tiene venta en él,
 * no era la supervisora ese mes. Una meta capturada en pantalla nunca se sobrescribe.
 */
class ContadoTargetImporter
{
    private const REQUIRED         = ['correo', 'supervisor', 'meta_supervisor'];
    private const REQUIRED_DRIVERS = ['supervisor_correo', 'supervisor', 'chofer', 'chofer_nombre', 'meta_chofer'];

    public function __construct(private SupervisorLitrosTargets $targets) {}

    /**
     * @param int|null $month null = todos los meses del archivo (columna "mes")
     * @return array{run: KpiImportRun, rows: array<int, array{month: int, supervisor: string, meta: ?float, node: ?OrgNode, status: string}>}
     */
    public function import(string $path, int $year, ?int $month, ?User $user = null, bool $dryRun = false): array
    {
        $supervisors = $this->supervisors();

        $rows     = [];
        $values   = [];   // "nodo-mes" => meta (un supervisor con ratios en dos zonas suma las dos)
        $errors   = [];
        $segments = [];   // nodo => [mes => atq|ec] según la columna "tipo" (el puesto)

        foreach ($this->readCsv($path, self::REQUIRED, $month) as $line => $row) {
            $m    = $row['_month'];
            $meta = KpiValueWriter::parseNumber($row['meta_supervisor']);

            // Metas del puesto sin nadie asignado (supervisor/correo NULL): esa venta cuenta para la zona
            if (self::isBlank($row['supervisor']) && self::isBlank($row['correo'])) {
                $rows[] = ['month' => $m, 'supervisor' => '(sin supervisor' . (isset($row['zona']) ? ", {$row['zona']}" : '') . ')', 'meta' => $meta, 'node' => null, 'status' => 'sin_supervisor'];
                continue;
            }

            $node = $this->match($supervisors, trim($row['correo']), trim($row['supervisor']));

            $status = match (true) {
                $meta === null => 'error',
                ! $node        => 'sin_cruce',
                default        => $this->targets->status($node, $year, $m),
            };

            if ($status === 'error') {
                $errors[] = "Fila {$line}: meta no numérica (\"{$row['meta_supervisor']}\")";
            } elseif ($status === 'sin_cruce') {
                $errors[] = "Fila {$line}: {$row['supervisor']} ({$row['correo']}) no corresponde a ningún supervisor del Cascadeo";
            } elseif ($status === 'ok') {
                $acc = &$values["{$node->id}-{$m}"];
                $acc ??= ['node' => $node, 'month' => $m, 'value' => 0.0];
                $acc['value'] += $meta;
                unset($acc);
            }

            if ($node && in_array($tipo = Str::lower(trim($row['tipo'] ?? '')), ['atq', 'ec'], true)) {
                $segments[$node->id][$m] = $tipo;
            }

            $rows[] = ['month' => $m, 'supervisor' => $row['supervisor'] . (isset($row['zona']) ? " ({$row['zona']})" : ''), 'meta' => $meta, 'node' => $node, 'status' => $status];
        }
        $values = array_values($values);

        // El segmento del supervisor (qué ficha le toca) es el de su puesto en la base de metas, el
        // del último mes del archivo. El organigrama lo deduce del cubo y puede diferir con quien
        // lleva ATQs y estaciones (p. ej. un supervisor EC con más venta de ATQ).
        $notes = [];
        foreach ($segments as $nodeId => $byMonth) {
            ksort($byMonth);
            $node    = $supervisors->firstWhere('id', $nodeId);
            $segment = end($byMonth);
            if ($node->segment !== $segment) {
                $notes[] = "{$node->name}: su puesto en la base de metas es " . Str::upper($segment) . " y en el Cascadeo estaba " . Str::upper((string) $node->segment)
                    . ($dryRun ? ' (se corregiría)' : ' (se corrige: cambia su ficha)');
                if (! $dryRun) {
                    $node->update(['segment' => $segment]);
                }
            }
        }

        $run = KpiImportRun::create([
            'file_name' => basename($path),
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => $errors ? 'failed' : 'ok',
            'rows_read' => count($rows),
            'errors'    => $errors ?: null,
        ]);

        // Los supervisores que no se encuentran se reportan pero no frenan a los demás.
        if (! $dryRun && $values) {
            $this->targets->save(SupervisorLitrosTargets::CONTADO, $year, $values, $user, $run);
        }

        return ['run' => $run->refresh(), 'rows' => $rows, 'notes' => $notes];
    }

    private static function isBlank(?string $value): bool
    {
        return in_array(Str::upper(trim((string) $value)), ['', 'NULL', 'N/A'], true);
    }

    /**
     * Metas de contado por chofer. Reemplaza las de cada mes que trae el archivo. Se omiten los
     * choferes cuyo supervisor no está en el Cascadeo o no era el supervisor ese mes.
     *
     * @param int|null $month null = todos los meses del archivo (columna "mes")
     * @return array{run: KpiImportRun, saved: int, by_supervisor: array<string, array{node: ?OrgNode, drivers: int, target: float, skipped_months: array<int, int>}>}
     */
    public function importDrivers(string $path, int $year, ?int $month, ?User $user = null, bool $dryRun = false): array
    {
        $supervisors = $this->supervisors();
        $records     = [];   // mes => chofer => datos
        $bySup       = [];
        $errors      = [];

        foreach ($this->readCsv($path, self::REQUIRED_DRIVERS, $month) as $line => $row) {
            $m      = $row['_month'];
            $meta   = KpiValueWriter::parseNumber($row['meta_chofer']);
            $driver = trim($row['chofer']);

            // Choferes de un puesto sin supervisor: no tienen a quién sumarse en el Cascadeo
            if (self::isBlank($row['supervisor']) && self::isBlank($row['supervisor_correo'])) {
                continue;
            }
            $node   = $this->match($supervisors, trim($row['supervisor_correo']), trim($row['supervisor']));

            $sup = &$bySup[$row['supervisor']];
            $sup ??= ['node' => $node, 'drivers' => 0, 'target' => 0.0, 'skipped_months' => []];

            if ($meta === null || $driver === '') {
                $errors[] = "Fila {$line}: chofer o meta inválidos";
            } elseif ($node && $this->targets->heldBy($node, $year, $m) === false) {
                $sup['skipped_months'][$m] = $m;
            } elseif ($node) {
                $records[$m][$driver] = ['org_node_id' => $node->id, 'driver_name' => trim($row['chofer_nombre']) ?: null, 'target' => $meta];
                $sup['drivers']++;
                $sup['target'] += $meta;
            }
            unset($sup);
        }

        foreach ($bySup as $name => $sup) {
            if (! $sup['node']) {
                $errors[] = "{$name} no corresponde a ningún supervisor del Cascadeo: sus choferes se omiten";
            }
        }

        $run = KpiImportRun::create([
            'file_name' => basename($path),
            'origin'    => KpiTarget::ORIGIN_CUBO,
            'user_id'   => $user?->id,
            'dry_run'   => $dryRun,
            'status'    => $errors ? 'failed' : 'ok',
            'rows_read' => array_sum(array_map('count', $records)),
            'errors'    => $errors ?: null,
        ]);

        if (! $dryRun) {
            DB::transaction(function () use ($records, $year, $run) {
                foreach ($records as $m => $drivers) {
                    KpiDriverTarget::where('year', $year)->where('month', $m)->delete();
                    foreach ($drivers as $driver => $record) {
                        KpiDriverTarget::create($record + ['year' => $year, 'month' => $m, 'driver_key' => (string) $driver, 'import_run_id' => $run->id]);
                    }
                }
            });
        }

        return ['run' => $run, 'saved' => $dryRun ? 0 : array_sum(array_map('count', $records)), 'by_supervisor' => $bySup];
    }

    private function supervisors(): Collection
    {
        return OrgNode::with('users:id,name,email')
            ->measured()
            ->whereIn('company_id', config('cascadeo.company_ids', []))
            ->where('kind', OrgNode::KIND_SUPERVISOR)
            ->get();
    }

    private function match(Collection $supervisors, string $email, string $name): ?OrgNode
    {
        $email     = Str::lower($email);
        $localPart = Str::before($email, '@');
        $name      = self::normalize($name);

        return $supervisors->first(fn (OrgNode $n) => $n->users->contains(fn ($u) => Str::lower($u->email) === $email))
            ?? $supervisors->first(fn (OrgNode $n) => $localPart !== '' && $n->users->contains(fn ($u) => Str::before(Str::lower($u->email), '@') === $localPart))
            ?? $supervisors->first(fn (OrgNode $n) => self::normalize($n->name) === $name || $n->users->contains(fn ($u) => self::normalize($u->name) === $name));
    }

    private static function normalize(string $name): string
    {
        return preg_replace('/\s+/', ' ', Str::upper(Str::ascii(trim($name))));
    }

    /**
     * Renglones del CSV con su mes en "_month": el de la columna "mes" o, si no la trae, $month.
     * Con $month y columna "mes", solo los renglones de ese mes.
     *
     * @return array<int, array<string, mixed>> número de fila => columnas
     */
    private function readCsv(string $path, array $required, ?int $month): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }

        $handle  = fopen($path, 'r');
        $header  = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($handle));
        $columns = array_map(fn ($c) => Str::lower(trim($c)), str_getcsv(trim($header), ',', '"', ''));

        if ($missing = array_diff($required, $columns)) {
            fclose($handle);
            throw new RuntimeException('Faltan columnas en el archivo: ' . implode(', ', $missing));
        }

        $hasMonth = in_array('mes', $columns, true);
        if (! $hasMonth && $month === null) {
            fclose($handle);
            throw new RuntimeException('El archivo no trae columna "mes": indica el periodo como AAAA-MM.');
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if (count(array_filter($values, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $values = array_pad(array_slice($values, 0, count($columns)), count($columns), '');
            $row    = array_combine($columns, array_map('strval', $values));
            $rowMonth = $hasMonth ? (int) $row['mes'] : $month;

            if ($rowMonth < 1 || $rowMonth > 12 || ($month !== null && $rowMonth !== $month)) {
                continue;
            }

            $rows[$line] = $row + ['_month' => $rowMonth];
        }
        fclose($handle);

        return $rows;
    }
}
