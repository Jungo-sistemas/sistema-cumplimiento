<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\OrgNode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Organigrama completo de la empresa en el árbol del Cascadeo: dirección → regiones → zonas →
 * supervisores, aunque solo se midan las zonas de cascadeo.zonas_medidas. Fuentes:
 *
 *   regiones y zonas    catálogo del cubo (cascadeo_zones, lo llena cascadeo:cubo)
 *   gerentes de zona    CSV mes, zona_id, zona, perfil, gerente, correo, numempleado (el último mes)
 *   gerentes regionales CSV zona_id, zona, perfil_regional, regional, correo, ultimo_cambio
 *   supervisores        JSON de metas de crédito (regiones → zonas → supervisores): los que tienen
 *                       meta en el mes de referencia; si uno aparece en dos zonas, queda en la de
 *                       mayor meta
 *   ATQ o EC            tipo de sus medidores en el cubo del último mes cargado (cascadeo_meter_months)
 *
 * Los nodos que ya existen conservan su nombre, padre, segmento y usuarios: solo se les actualiza
 * el responsable del organigrama y la marca de medido. Se puede correr las veces que haga falta.
 */
class OrgChartImporter
{
    /** @return array{created: array<string, int>, measured: int, unmeasured: int, notes: array<int, string>} */
    public function import(string $zoneManagersCsv, string $regionalManagersCsv, string $supervisorsJson, ?string $refMonth = null, bool $dryRun = false): array
    {
        $companyId = config('cascadeo.company_ids')[0] ?? throw new RuntimeException('No hay empresa del Cascadeo (CASCADEO_COMPANY_IDS).');
        $empresa   = (string) config('cascadeo.kpi_empresa');
        $zones     = DB::table('cascadeo_zones')->where('empresa', $empresa)->orderBy('zone_key')->get();
        if ($zones->isEmpty()) {
            throw new RuntimeException("No hay catálogo de zonas de la empresa {$empresa}: corre cascadeo:cubo primero.");
        }

        $zoneManagers     = $this->zoneManagers($zoneManagersCsv, $empresa);
        $regionalManagers = $this->regionalManagers($regionalManagersCsv, $empresa);
        $notes            = [];
        [$supervisors, $supNotes] = $this->supervisors($supervisorsJson, $zones, $refMonth);
        $notes   = array_merge($notes, $supNotes);
        $segments = $this->segments();

        $created = ['region' => 0, 'zona' => 0, 'supervisor' => 0];

        DB::beginTransaction();
        try {
            $direction = OrgNode::firstOrCreate(
                ['company_id' => $companyId, 'kind' => OrgNode::KIND_DIRECCION, 'external_key' => $empresa],
                ['name' => 'Dirección MDI', 'is_measured' => false]
            );

            $zoneNodes = [];
            foreach ($zones->groupBy('region') as $region => $regionZones) {
                $regionNode = $this->upsert($companyId, OrgNode::KIND_REGION, "{$empresa}-" . Str::upper($region), [
                    'name' => 'Región ' . self::title($region), 'parent_id' => $direction->id,
                ], $created);
                $manager = $regionZones->map(fn ($z) => $regionalManagers[$z->zone_key] ?? null)->filter()->countBy()->sortDesc()->keys()->first();
                $regionNode->update(['responsible' => $manager]);
                if (! $manager) {
                    $notes[] = "Región {$region}: sin gerente regional en el CSV";
                }

                foreach ($regionZones as $zone) {
                    $number = Str::after($zone->zone_key, '-');
                    $zoneNode = $this->upsert($companyId, OrgNode::KIND_ZONA, $zone->zone_key, [
                        'name' => "Zona {$number} · " . self::title($zone->name), 'parent_id' => $regionNode->id,
                    ], $created);
                    $zm = $zoneManagers[$zone->zone_key] ?? null;
                    $zoneNode->update(['responsible' => $zm['name'] ?? null, 'responsible_key' => $zm['key'] ?? null]);
                    if (! $zm) {
                        $notes[] = "Zona {$zone->name}: sin gerente de zona en el CSV";
                    }
                    $zoneNodes[$zone->zone_key] = $zoneNode;
                }
            }

            foreach ($supervisors as $key => $sup) {
                $segment = $segments[$key] ?? null;
                if (! $segment) {
                    $notes[] = "Supervisor {$sup['name']} ({$key}): sin medidores en el cubo para saber si es ATQ o EC (queda ATQ)";
                }
                $node = $this->upsert($companyId, OrgNode::KIND_SUPERVISOR, $key, [
                    'name' => $sup['name'], 'parent_id' => $zoneNodes[$sup['zone_key']]->id, 'segment' => $segment ?? 'atq',
                ], $created);
                $node->update(['responsible' => $sup['name'], 'responsible_key' => $key]);
            }

            [$measured, $unmeasured] = $this->markMeasured($companyId);

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return ['created' => $created, 'measured' => $measured, 'unmeasured' => $unmeasured, 'notes' => $notes];
    }

    /** Nodo por (empresa, tipo, clave): lo crea fuera del piloto si no existe; si existe, no lo toca. */
    private function upsert(int $companyId, string $kind, string $key, array $attributes, array &$created): OrgNode
    {
        $node = OrgNode::firstOrCreate(
            ['company_id' => $companyId, 'kind' => $kind, 'external_key' => $key],
            $attributes + ['is_measured' => false]
        );
        if ($node->wasRecentlyCreated) {
            $created[$kind]++;
        }

        return $node;
    }

    /**
     * Marca de medido según cascadeo.zonas_medidas: la zona y sus supervisores; la región y la
     * dirección si tienen alguna zona medida debajo.
     *
     * @return array{0: int, 1: int} [medidos, no medidos]
     */
    private function markMeasured(int $companyId): array
    {
        $measuredZones = config('cascadeo.zonas_medidas', []);
        $nodes = OrgNode::where('company_id', $companyId)->get()->keyBy('id');

        $all     = in_array('*', $measuredZones, true);   // CASCADEO_ZONAS_MEDIDAS=* : todas las zonas
        $zoneIds = $nodes->where('kind', OrgNode::KIND_ZONA)->filter(fn ($n) => $all || in_array($n->external_key, $measuredZones, true))->keys();
        $flags   = $nodes->map(fn (OrgNode $n) => match ($n->kind) {
            OrgNode::KIND_ZONA       => $zoneIds->contains($n->id),
            OrgNode::KIND_SUPERVISOR => $zoneIds->contains($n->parent_id),
            default                  => false,
        });

        // Región y dirección: medidas si algún descendiente lo está (de abajo hacia arriba)
        foreach ([OrgNode::KIND_REGION, OrgNode::KIND_DIRECCION] as $kind) {
            foreach ($nodes->where('kind', $kind) as $node) {
                $flags[$node->id] = $nodes->where('parent_id', $node->id)->contains(fn ($child) => $flags[$child->id]);
            }
        }

        foreach ($nodes as $id => $node) {
            if ($node->is_measured !== $flags[$id]) {
                $node->update(['is_measured' => $flags[$id]]);
            }
        }

        return [$flags->filter()->count(), $flags->reject()->count()];
    }

    /** @return array<string, array{name: string, key: string}> zone_key => gerente de zona (último mes del CSV) */
    private function zoneManagers(string $path, string $empresa): array
    {
        $out = [];
        $rows = collect($this->csv($path, ['mes', 'zona_id', 'gerente', 'numempleado']))->sortBy(fn ($r) => (int) $r['mes']);
        foreach ($rows as $r) {
            $name = trim($r['gerente']);
            $key  = trim($r['numempleado']);
            $zone = sprintf('%s-%02d', $empresa, (int) $r['zona_id']);
            if ($name === '' || Str::upper($name) === 'NULL' || ! ctype_digit($key)) {
                unset($out[$zone]); // sin gerente (p. ej. "Gerente Administrativo58")
                continue;
            }
            $out[$zone] = ['name' => $name, 'key' => $key];
        }

        return $out;
    }

    /** @return array<string, string> zone_key => gerente regional */
    private function regionalManagers(string $path, string $empresa): array
    {
        $out = [];
        foreach ($this->csv($path, ['zona_id', 'regional']) as $r) {
            $name = trim($r['regional']);
            if ($name !== '' && Str::upper($name) !== 'NULL') {
                $out[sprintf('%s-%02d', $empresa, (int) $r['zona_id'])] = $name;
            }
        }

        return $out;
    }

    /**
     * Supervisores del JSON de metas de crédito con meta en el mes de referencia.
     *
     * @return array{0: array<string, array{name: string, zone_key: string, meta: float}>, 1: array<int, string>}
     */
    private function supervisors(string $path, Collection $zones, ?string $refMonth): array
    {
        $data = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data) || ! isset($data['regiones'])) {
            throw new RuntimeException("No es un JSON de supervisores (falta \"regiones\"): {$path}");
        }
        $ref    = $refMonth ?? ($data['ultimo_mes_registrado'] ?? null) ?? throw new RuntimeException('Indica el mes de referencia (--mes=AAAA-MM).');
        $byName = $zones->keyBy(fn ($z) => XlsxReader::key($z->name));

        $out   = [];
        $notes = [];
        foreach ($data['regiones'] as $region) {
            foreach ($region['zonas'] ?? [] as $zone) {
                $zoneKey = $byName->get(XlsxReader::key($zone['zona'] ?? ''))?->zone_key;
                if (! $zoneKey) {
                    $notes[] = "Zona {$zone['zona']} del JSON: no está en el catálogo del cubo (se omiten sus supervisores)";
                    continue;
                }
                foreach ($zone['supervisores'] ?? [] as $sup) {
                    $key  = SalesCubeLoader::normalizeKey((string) ($sup['num_sup'] ?? ''));
                    $meta = $sup['metas'][$ref] ?? null;
                    if (! ctype_digit($key) || ! is_numeric($meta)) {
                        continue; // sin equipo ese mes, o clave que no es persona
                    }
                    if (isset($out[$key]) && $out[$key]['zone_key'] !== $zoneKey) {
                        $notes[] = "Supervisor {$sup['supervisor']} ({$key}) aparece en dos zonas: queda en la de mayor meta";
                        if ($out[$key]['meta'] >= (float) $meta) {
                            continue;
                        }
                    }
                    $out[$key] = ['name' => trim((string) $sup['supervisor']), 'zone_key' => $zoneKey, 'meta' => (float) $meta];
                }
            }
        }

        return [$out, $notes];
    }

    /** @return array<string, string> clave de supervisor => 'atq' o 'ec', según los litros de sus medidores en el último mes del cubo */
    private function segments(): array
    {
        $last = DB::table('cascadeo_meter_months')->orderByDesc('year')->orderByDesc('month')->first(['year', 'month']);
        if (! $last) {
            return [];
        }

        $liters = [];
        foreach (DB::table('cascadeo_meter_months')->where(['year' => $last->year, 'month' => $last->month])->whereNotNull('supervisor_key')->get() as $m) {
            $type = match (true) {
                (bool) preg_match('/^\d+$/', $m->meter_key)        => 'atq',
                (bool) preg_match('/^E\.?\s?C\b/i', $m->meter_key) => 'ec',
                default                                            => null, // plantas, muelles, renglones de venta
            };
            if ($type) {
                $liters[SalesCubeLoader::normalizeKey($m->supervisor_key)][$type] = ($liters[SalesCubeLoader::normalizeKey($m->supervisor_key)][$type] ?? 0) + (float) $m->liters;
            }
        }

        return array_map(fn ($byType) => ($byType['ec'] ?? 0) > ($byType['atq'] ?? 0) ? 'ec' : 'atq', $liters);
    }

    /** @return array<int, array<string, string>> */
    private function csv(string $path, array $required): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }
        $handle  = fopen($path, 'r');
        $header  = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($handle));
        $columns = array_map(fn ($c) => Str::lower(trim($c)), str_getcsv(trim($header), ',', '"', ''));
        if ($missing = array_diff($required, $columns)) {
            fclose($handle);
            throw new RuntimeException(basename($path) . ': faltan columnas ' . implode(', ', $missing));
        }

        $rows = [];
        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if (count(array_filter($values, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $values = array_pad(array_slice($values, 0, count($columns)), count($columns), '');
            $rows[] = array_combine($columns, array_map('strval', $values));
        }
        fclose($handle);

        return $rows;
    }

    /** "SALINASVICTORIA" → "Salinasvictoria", "CD. VICTORIA" → "Cd. Victoria" */
    private static function title(string $name): string
    {
        return mb_convert_case(mb_strtolower(trim($name)), MB_CASE_TITLE, 'UTF-8');
    }
}
