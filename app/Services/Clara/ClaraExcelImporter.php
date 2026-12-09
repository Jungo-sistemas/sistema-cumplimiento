<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use App\Models\ClaraImport;
use App\Models\ClaraImportChange;
use App\Models\ClaraTransaction;
use App\Support\StreamingXlsxReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Importa el Excel de transacciones que se descarga del portal de Clara ("Clara-transactions"),
 * para tener el histórico sin gastar llamadas a la API.
 *
 * - Las columnas se buscan por su encabezado (sin importar acentos ni mayúsculas), no por posición.
 * - La columna "Empresa" ("MDI", "PROPANE"…) se relaciona con las cuentas en dos pasos: analyze()
 *   cuenta las filas por empresa y propone la cuenta; quien importa confirma y la equivalencia se
 *   guarda (ClaraAccount::excel_aliases).
 * - Upsert por uuid ("ID de Transacción" = uuid de la API): no duplica. Si la transacción ya vino de
 *   la API, la API manda en montos, estado y factura; el Excel solo completa lo que la API no trae
 *   (correo, grupos, ubicación, aprobación, folio fiscal).
 * - Antes de importar, analyze() avisa qué transacciones ya existen y qué campos les cambiarían;
 *   al importar, lo que no cambia no se toca y cada cambio queda en clara_import_changes.
 * - Si la cuenta no tenía desde dónde seguir con la API (sync_cursor), toma la última fecha del Excel.
 */
class ClaraExcelImporter
{
    private const BATCH = 500;

    /** Llave interna => encabezado del Excel. */
    private const COLUMNS = [
        'empresa'           => 'Empresa',
        'uuid'              => 'ID de Transacción',
        'operation_date'    => 'Fecha de Transacción',
        'authorization_date' => 'Fecha de Autorización',
        'billing_period'    => 'Período de Facturación',
        'holder_email'      => 'Correo del Titular',
        'merchant'          => 'Comercio',
        'original_amount'   => 'Monto Original',
        'original_currency' => 'Moneda Original',
        'amount_mxn'        => 'Monto en MXN',
        'card_last4'        => 'Tarjeta (últimos 4)',
        'holder_name'       => 'Titular',
        'groups'            => 'Grupos',
        'status'            => 'Estado',
        'approval'          => 'Estado de Aprobación',
        'approver'          => 'Nombre del Aprobador',
        'auth_code'         => 'Código de Autorización',
        'category'          => 'Categoría de Compra',
        'location'          => 'Ubicación',
        'labels'            => 'Etiquetas',
        'description'       => 'Descripción',
        'e_invoice'         => 'Factura Electrónica',
        'auto_invoice'      => 'Factura Autovinculada',
        'invoice_uuid'      => 'Folio Fiscal (UUID)',
        'attachments'       => 'Anexos',
        'invoice_files'     => 'Archivos de Factura',
    ];

    private const REQUIRED = ['empresa', 'uuid', 'operation_date', 'amount_mxn', 'status'];

    private const STATUS_MAP = [
        'AUTORIZADA'   => 'AUTHORIZED',
        'RECHAZADA'    => 'REJECTED',
        'PENDIENTE'    => 'PRE_AUTHORIZED',
        'NOTIFICACION' => 'NOTIFICATION',
    ];

    private const APPROVAL_MAP = [
        'APROBADO'            => 'approved',
        'NECESITA APROBACION' => 'needs_approval',
        'RECHAZADO'           => 'rejected',
    ];

    /** Lo que solo trae el Excel: es lo único que se toca en transacciones que vinieron de la API. */
    private const EXCEL_ONLY = ['holder_email', 'holder_groups', 'location', 'approval_status', 'approver_name', 'invoice_uuid'];

    /** Campos que se comparan contra lo que ya existe, con su nombre para mostrar. */
    public const FIELD_LABELS = [
        'status'               => 'Estado',
        'type'                 => 'Tipo',
        'operation_date'       => 'Fecha',
        'accounting_date'      => 'Fecha de autorización',
        'merchant_name'        => 'Comercio',
        'merchant_category'    => 'Categoría',
        'amount_mxn'           => 'Monto MXN',
        'original_amount'      => 'Monto original',
        'original_currency'    => 'Moneda',
        'card_last4'           => 'Tarjeta',
        'holder_name'          => 'Titular',
        'holder_email'         => 'Correo',
        'holder_groups'        => 'Grupos',
        'location'             => 'Ubicación',
        'authorization_number' => 'Código de autorización',
        'has_invoice'          => 'Tiene factura',
        'has_attachments'      => 'Anexos',
        'invoice_uuid'         => 'Folio fiscal',
        'approval_status'      => 'Aprobación',
        'approver_name'        => 'Aprobador',
        'billing_period_start' => 'Inicio del periodo',
        'billing_period_end'   => 'Fin del periodo',
        'labels'               => 'Etiquetas',
        'comment'              => 'Descripción',
    ];

    /** Valores de la base mostrados en español (estado, aprobación, tipo). */
    private const VALUE_LABELS = [
        'AUTHORIZED' => 'Autorizada', 'REJECTED' => 'Rechazada', 'PRE_AUTHORIZED' => 'Pendiente', 'NOTIFICATION' => 'Notificación',
        'approved' => 'Aprobado', 'needs_approval' => 'Necesita aprobación', 'rejected' => 'Rechazado',
        'PURCHASE' => 'Compra', 'REFUND' => 'Devolución',
    ];

    /** Cuántos cambios de ejemplo se muestran antes de importar. */
    private const PREVIEW_CHANGES = 100;

    /**
     * Revisa el archivo sin guardar nada: filas por empresa, periodo, cuenta propuesta y qué
     * cambiaría en las transacciones que ya existen (mismo uuid).
     *
     * @return array{rows: int, duplicates: int, existing: int, changed: int, unchanged: int,
     *               fields: array<string, int>, sample: array, companies: array}
     */
    public function analyze(string $path, Collection $accounts): array
    {
        $columns = null;
        $companies = [];
        $seen = [];
        $buffer = [];
        $summary = ['rows' => 0, 'duplicates' => 0, 'existing' => 0, 'changed' => 0, 'unchanged' => 0, 'fields' => [], 'sample' => []];

        foreach (StreamingXlsxReader::rows($path) as $row) {
            if ($columns === null) {
                $columns = $this->columns($row);
                continue;
            }

            $label = trim((string) ($row[$columns['empresa']] ?? ''));
            $data = $label !== '' ? $this->toRow($row, $columns, 0) : null;
            if (! $data) {
                continue;
            }

            $entry = $companies[$label] ?? ['label' => $label, 'count' => 0, 'from' => null, 'to' => null, 'existing' => 0, 'changed' => 0];
            $entry['count']++;
            if ($date = $data['operation_date']) {
                $entry['from'] = $entry['from'] ? min($entry['from'], $date) : $date;
                $entry['to'] = $entry['to'] ? max($entry['to'], $date) : $date;
            }
            $companies[$label] = $entry;
            $summary['rows']++;

            // Mismo uuid dos veces en el archivo: al importar se queda la última fila.
            if (isset($seen[$data['uuid']])) {
                $summary['duplicates']++;
            }
            $seen[$data['uuid']] = true;

            $buffer[$data['uuid']] = [$label, $data];
            if (count($buffer) >= self::BATCH) {
                $this->compareBuffer($buffer, $companies, $summary);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $this->compareBuffer($buffer, $companies, $summary);
        }

        if ($columns === null || $summary['rows'] === 0) {
            throw new InvalidArgumentException('El archivo no tiene transacciones.');
        }

        $companies = array_values(array_map(fn ($c) => $c + [
            'suggested' => $accounts->first(fn (ClaraAccount $a) => $a->matchesExcelLabel($c['label']))?->id,
        ], $companies));
        usort($companies, fn ($a, $b) => $b['count'] <=> $a['count']);
        arsort($summary['fields']);

        return $summary + ['companies' => $companies];
    }

    /** Compara un lote del análisis contra la base y acumula los conteos y ejemplos de cambios. */
    private function compareBuffer(array $buffer, array &$companies, array &$summary): void
    {
        $existing = $this->existing(array_keys($buffer));

        foreach ($buffer as $uuid => [$label, $data]) {
            if (! isset($existing[$uuid])) {
                continue;
            }

            $summary['existing']++;
            $companies[$label]['existing']++;
            $changes = $this->diff($data, $existing[$uuid]);

            if ($changes === []) {
                $summary['unchanged']++;
                continue;
            }

            $summary['changed']++;
            $companies[$label]['changed']++;
            foreach ($changes as $field => [$old, $new]) {
                $summary['fields'][$field] = ($summary['fields'][$field] ?? 0) + 1;
                if (count($summary['sample']) < self::PREVIEW_CHANGES) {
                    $summary['sample'][] = [
                        'uuid' => $uuid, 'empresa' => $label, 'fecha' => $data['operation_date'],
                        'comercio' => $data['merchant_name'], 'campo' => self::FIELD_LABELS[$field], 'antes' => $old, 'despues' => $new,
                    ];
                }
            }
        }
    }

    /**
     * Importa las filas de las empresas elegidas. $mapping: [etiqueta del Excel => ClaraAccount];
     * las etiquetas que no están se omiten. Lo que no cambia no se toca; cada campo que cambia
     * queda en clara_import_changes de la importación $log.
     *
     * @return array{rows: int, duplicates: int, accounts: array<int, array{account: string, created: int, updated: int, unchanged: int}>}
     */
    public function import(string $path, array $mapping, ClaraImport $log): array
    {
        $byLabel = [];
        foreach ($mapping as $label => $account) {
            $byLabel[ClaraAccount::normalizeLabel($label)] = $account;
        }

        $columns = null;
        $batch = [];
        $stats = [];
        $lastDate = [];
        $rows = $duplicates = 0;
        $seen = [];

        foreach (StreamingXlsxReader::rows($path) as $row) {
            if ($columns === null) {
                $columns = $this->columns($row);
                continue;
            }

            $account = $byLabel[ClaraAccount::normalizeLabel((string) ($row[$columns['empresa']] ?? ''))] ?? null;
            $data = $account ? $this->toRow($row, $columns, $account->id) : null;
            if (! $data) {
                continue;
            }

            $rows++;
            if (isset($seen[$data['uuid']])) {
                $duplicates++;
            }
            $seen[$data['uuid']] = true;

            // Un uuid repetido en el archivo (pasa con rechazadas) se queda con la última fila.
            $batch[$data['uuid']] = $data;
            if ($data['operation_date']) {
                $lastDate[$account->id] = max($lastDate[$account->id] ?? $data['operation_date'], $data['operation_date']);
            }

            if (count($batch) >= self::BATCH) {
                $this->flush($batch, $stats, $log);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->flush($batch, $stats, $log);
        }

        // Desde dónde sigue la API: solo si la cuenta no tenía ya un punto de partida.
        foreach ($mapping as $account) {
            if (! $account->sync_cursor && isset($lastDate[$account->id])) {
                $account->update(['sync_cursor' => $lastDate[$account->id]]);
            }
        }

        $accounts = collect($mapping)->keyBy('id');

        return [
            'rows'       => $rows,
            'duplicates' => $duplicates,
            'accounts'   => collect($stats)->map(fn ($s, $id) => ['account' => $accounts[$id]->name ?? '—'] + $s)->values()->all(),
        ];
    }

    /** Encabezado → índice de columna. Falla con un mensaje claro si falta alguna obligatoria. */
    private function columns(array $header): array
    {
        $found = [];
        foreach ($header as $index => $title) {
            $found[ClaraAccount::normalizeLabel((string) $title)] = $index;
        }

        $columns = [];
        foreach (self::COLUMNS as $key => $title) {
            $index = $found[ClaraAccount::normalizeLabel($title)] ?? null;
            if ($index !== null) {
                $columns[$key] = $index;
            }
        }

        $missing = array_diff(self::REQUIRED, array_keys($columns));
        if ($missing !== []) {
            throw new InvalidArgumentException('El archivo no parece el reporte de transacciones de Clara: faltan las columnas '
                . implode(', ', array_map(fn ($k) => '"' . self::COLUMNS[$k] . '"', $missing)) . '.');
        }

        return $columns;
    }

    private function toRow(array $row, array $c, int $accountId): ?array
    {
        $get = fn (string $key) => isset($c[$key]) ? ($row[$c[$key]] ?? null) : null;
        $text = function (string $key) use ($get): ?string {
            $value = trim(preg_replace('/\s+/u', ' ', (string) $get($key)));

            return $value === '' || strtolower($value) === 'nan' ? null : $value;
        };

        // La columna es uuid en PostgreSQL: un valor que no lo sea rompería el lote completo.
        $uuid = strtolower((string) $text('uuid'));
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
            return null;
        }

        $amount = round((float) $get('amount_mxn'), 2);
        $original = $get('original_amount');
        [$periodStart, $periodEnd] = $this->billingPeriod($text('billing_period'));
        $location = $text('location');
        $labels = $text('labels');
        $last4 = $get('card_last4');
        $now = now();

        return [
            'clara_account_id'     => $accountId,
            'uuid'                 => $uuid,
            'type'                 => $amount < 0 ? 'REFUND' : 'PURCHASE',
            'status'               => self::STATUS_MAP[ClaraAccount::normalizeLabel($text('status'))] ?? ($text('status') ? mb_substr($text('status'), 0, 30) : null),
            'operation_date'       => StreamingXlsxReader::excelDate($get('operation_date')),
            'accounting_date'      => StreamingXlsxReader::excelDate($get('authorization_date')),
            'merchant_name'        => $text('merchant') ? mb_substr($text('merchant'), 0, 255) : null,
            'merchant_category'    => $text('category') ? mb_substr($text('category'), 0, 100) : null,
            'amount_mxn'           => $amount,
            'original_amount'      => is_numeric($original) ? round((float) $original, 2) : null,
            'original_currency'    => $text('original_currency') ? strtoupper(substr($text('original_currency'), 0, 3)) : null,
            'card_last4'           => $last4 !== null && $last4 !== '' ? str_pad((string) (int) $last4, 4, '0', STR_PAD_LEFT) : null,
            'holder_name'          => $text('holder_name') ? mb_substr($text('holder_name'), 0, 255) : null,
            'holder_email'         => $text('holder_email') ? mb_strtolower($text('holder_email')) : null,
            'holder_groups'        => $text('groups') ? mb_substr($text('groups'), 0, 255) : null,
            // El portal a veces deja la plantilla sin llenar ("%{[location_details]…").
            'location'             => $location && ! str_starts_with($location, '%{') ? mb_substr($location, 0, 255) : null,
            'authorization_number' => $text('auth_code') ? mb_substr($text('auth_code'), 0, 30) : null,
            'has_invoice'          => $this->yes($get('e_invoice')) || $this->yes($get('auto_invoice'))
                                      || $text('invoice_uuid') !== null || $text('invoice_files') !== null,
            'has_attachments'      => $this->yes($get('attachments')),
            'invoice_uuid'         => $text('invoice_uuid') ? strtoupper(mb_substr($text('invoice_uuid'), 0, 50)) : null,
            'approval_status'      => self::APPROVAL_MAP[ClaraAccount::normalizeLabel($text('approval'))] ?? null,
            'approver_name'        => $text('approver') ? mb_substr($text('approver'), 0, 255) : null,
            'billing_period_start' => $periodStart,
            'billing_period_end'   => $periodEnd,
            'labels'               => $labels ? json_encode(array_map('trim', explode('|', $labels)), JSON_UNESCAPED_UNICODE) : null,
            'comment'              => $text('description'),
            'source'               => ClaraTransaction::SOURCE_EXCEL,
            'created_at'           => $now,
            'updated_at'           => $now,
        ];
    }

    /**
     * Guarda un lote: inserta las nuevas, actualiza solo las que cambian y registra cada cambio.
     * Lo que ya vino de la API solo recibe los campos que únicamente trae el Excel.
     */
    private function flush(array $batch, array &$stats, ClaraImport $log): void
    {
        $existing = $this->existing(array_keys($batch));
        $groups = [];   // columnas a actualizar => filas
        $changes = [];
        $now = now();

        foreach ($batch as $uuid => $row) {
            $id = $row['clara_account_id'];
            $stats[$id] ??= ['created' => 0, 'updated' => 0, 'unchanged' => 0];
            $old = $existing[$uuid] ?? null;

            if (! $old) {
                $stats[$id]['created']++;
                $groups['__new'][] = $row;
                continue;
            }

            $diff = $this->diff($row, $old);
            if ($diff === []) {
                $stats[$id]['unchanged']++;
                continue;
            }

            $stats[$id]['updated']++;
            $groups[implode(',', $this->updatableFields($row, $old->source))][] = $row;

            foreach ($diff as $field => [$before, $after]) {
                $changes[] = [
                    'clara_import_id'      => $log->getKey(),
                    'clara_transaction_id' => $old->id,
                    'transaction_uuid'     => $uuid,
                    'field'                => $field,
                    'old_value'            => $before,
                    'new_value'            => $after,
                    'created_at'           => $now,
                ];
            }
        }

        foreach ($groups as $columns => $rows) {
            $update = $columns === '__new'
                ? array_values(array_diff(array_keys($rows[0]), ['uuid', 'created_at']))
                : [...explode(',', $columns), 'updated_at'];
            ClaraTransaction::upsert($rows, ['uuid'], $update);
        }

        foreach (array_chunk($changes, 500) as $chunk) {
            ClaraImportChange::insert($chunk);
        }
    }

    /** Transacciones que ya existen, por uuid, con los campos que se comparan. */
    private function existing(array $uuids): Collection
    {
        return ClaraTransaction::query()->toBase()
            ->whereIn('uuid', $uuids)
            ->get(['id', 'uuid', 'source', ...array_keys(self::FIELD_LABELS)])
            ->keyBy(fn ($t) => strtolower($t->uuid));
    }

    /**
     * Qué columnas puede cambiar el Excel en una transacción existente: todas si vino del Excel;
     * si vino de la API, solo lo que la API no trae (y el folio no se borra si el Excel lo trae vacío).
     */
    private function updatableFields(array $row, ?string $source): array
    {
        if ($source !== ClaraTransaction::SOURCE_API) {
            return array_keys(self::FIELD_LABELS);
        }

        return $row['invoice_uuid'] === null ? array_values(array_diff(self::EXCEL_ONLY, ['invoice_uuid'])) : self::EXCEL_ONLY;
    }

    /** Campos que cambiarían: [campo => [antes, después]] ya en texto legible. */
    private function diff(array $row, object $old): array
    {
        $changes = [];
        foreach ($this->updatableFields($row, $old->source) as $field) {
            $before = $this->display($field, $old->{$field} ?? null);
            $after = $this->display($field, $row[$field] ?? null);
            if ($before !== $after) {
                $changes[$field] = [$before, $after];
            }
        }

        return $changes;
    }

    /** Valor normalizado para comparar y mostrar (fechas, montos, banderas, etiquetas). */
    private function display(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'has_invoice', 'has_attachments' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Sí' : 'No',
            'amount_mxn', 'original_amount'  => number_format((float) $value, 2, '.', ''),
            'operation_date', 'accounting_date', 'billing_period_start', 'billing_period_end' => substr((string) $value, 0, 10),
            'labels'       => ($list = is_array($value) ? $value : json_decode((string) $value, true)) ? implode(' | ', $list) : null,
            'invoice_uuid' => strtoupper(trim((string) $value)),
            'status', 'approval_status', 'type' => self::VALUE_LABELS[$value] ?? trim((string) $value),
            default        => trim((string) $value),
        };
    }

    /** "03 May 2026 - 02 Jun 2026" → ['2026-05-03', '2026-06-02']. */
    private function billingPeriod(?string $value): array
    {
        if (! $value || ! str_contains($value, ' - ')) {
            return [null, null];
        }

        try {
            [$start, $end] = array_map('trim', explode(' - ', $value, 2));

            return [
                CarbonImmutable::createFromFormat('d M Y', $start)->toDateString(),
                CarbonImmutable::createFromFormat('d M Y', $end)->toDateString(),
            ];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    private function yes(mixed $value): bool
    {
        return $value === true || in_array(ClaraAccount::normalizeLabel((string) $value), ['SI', 'TRUE', '1'], true);
    }
}
