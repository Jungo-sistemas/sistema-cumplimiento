<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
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

    /**
     * Revisa el archivo sin guardar nada: filas por empresa, periodo y la cuenta propuesta.
     *
     * @return array{rows: int, companies: array<int, array{label: string, count: int, from: ?string, to: ?string, suggested: ?int}>}
     */
    public function analyze(string $path, Collection $accounts): array
    {
        $columns = null;
        $companies = [];
        $rows = 0;

        foreach (StreamingXlsxReader::rows($path) as $row) {
            if ($columns === null) {
                $columns = $this->columns($row);
                continue;
            }

            $label = trim((string) ($row[$columns['empresa']] ?? ''));
            $uuid = trim((string) ($row[$columns['uuid']] ?? ''));
            if ($label === '' || $uuid === '') {
                continue;
            }

            $date = StreamingXlsxReader::excelDate($row[$columns['operation_date']] ?? null);
            $entry = $companies[$label] ?? ['label' => $label, 'count' => 0, 'from' => $date, 'to' => $date];
            $entry['count']++;
            if ($date) {
                $entry['from'] = $entry['from'] ? min($entry['from'], $date) : $date;
                $entry['to'] = $entry['to'] ? max($entry['to'], $date) : $date;
            }
            $companies[$label] = $entry;
            $rows++;
        }

        if ($columns === null || $rows === 0) {
            throw new InvalidArgumentException('El archivo no tiene transacciones.');
        }

        $companies = array_values(array_map(fn ($c) => $c + [
            'suggested' => $accounts->first(fn (ClaraAccount $a) => $a->matchesExcelLabel($c['label']))?->id,
        ], $companies));
        usort($companies, fn ($a, $b) => $b['count'] <=> $a['count']);

        return ['rows' => $rows, 'companies' => $companies];
    }

    /**
     * Importa las filas de las empresas elegidas. $mapping: [etiqueta del Excel => ClaraAccount];
     * las etiquetas que no están se omiten.
     *
     * @return array<int, array{account: string, created: int, updated: int}> por cuenta
     */
    public function import(string $path, array $mapping): array
    {
        $byLabel = [];
        foreach ($mapping as $label => $account) {
            $byLabel[ClaraAccount::normalizeLabel($label)] = $account;
        }

        $columns = null;
        $batch = [];
        $stats = [];
        $lastDate = [];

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

            // Un uuid repetido en el archivo (pasa con rechazadas) se queda con la última fila.
            $batch[$data['uuid']] = $data;
            if ($data['operation_date']) {
                $lastDate[$account->id] = max($lastDate[$account->id] ?? $data['operation_date'], $data['operation_date']);
            }

            if (count($batch) >= self::BATCH) {
                $this->flush($batch, $stats);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->flush($batch, $stats);
        }

        // Desde dónde sigue la API: solo si la cuenta no tenía ya un punto de partida.
        foreach ($mapping as $account) {
            if (! $account->sync_cursor && isset($lastDate[$account->id])) {
                $account->update(['sync_cursor' => $lastDate[$account->id]]);
            }
        }

        $accounts = collect($mapping)->keyBy('id');

        return collect($stats)->map(fn ($s, $id) => ['account' => $accounts[$id]->name ?? '—'] + $s)->values()->all();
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
            'invoice_uuid'         => $text('invoice_uuid') ? mb_substr($text('invoice_uuid'), 0, 50) : null,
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

    /** Guarda un lote. Lo que ya vino de la API solo recibe los campos que únicamente trae el Excel. */
    private function flush(array $batch, array &$stats): void
    {
        $existing = ClaraTransaction::whereIn('uuid', array_keys($batch))->pluck('source', 'uuid')
            ->mapWithKeys(fn ($source, $uuid) => [strtolower($uuid) => $source]);
        $full = $fromApi = [];

        foreach ($batch as $uuid => $row) {
            $stats[$row['clara_account_id']] ??= ['created' => 0, 'updated' => 0];
            $stats[$row['clara_account_id']][isset($existing[$uuid]) ? 'updated' : 'created']++;

            if (($existing[$uuid] ?? null) === ClaraTransaction::SOURCE_API) {
                $fromApi[] = $row;
            } else {
                $full[] = $row;
            }
        }

        if ($full !== []) {
            ClaraTransaction::upsert($full, ['uuid'], array_values(array_diff(array_keys($full[0]), ['uuid', 'created_at'])));
        }
        if ($fromApi !== []) {
            ClaraTransaction::upsert($fromApi, ['uuid'], [...self::EXCEL_ONLY, 'updated_at']);
        }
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
