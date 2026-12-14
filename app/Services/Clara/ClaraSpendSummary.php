<?php

namespace App\Services\Clara;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Filtros e indicadores del tablero de gasto de Tarjeta Clara.
 *
 * Trabaja sobre filas con la forma que arma ClaraDashboardData (una por transacción). Reglas (las
 * mismas del reporte que hoy se arma a mano):
 *   - Gasto = monto > 0 y no rechazada (las devoluciones y lo declinado no cuentan).
 *   - Con información fiscal = la transacción tiene factura en Clara.
 */
class ClaraSpendSummary
{
    public const STATUSES = [
        'authorized'   => 'Autorizada',
        'rejected'     => 'Rechazada',
        'pending'      => 'Pendiente',
        'notification' => 'Notificación',
        'other'        => 'Otro',
    ];

    /** Valor del filtro de empresa para "Todas las empresas". */
    public const ALL_COMPANIES = 'todas';

    public const APPROVAL_STATUSES = [
        'approved'       => 'Aprobado',
        'needs_approval' => 'Necesita aprobación',
        'rejected'       => 'Rechazado',
    ];

    /**
     * Filtros del tablero, ya limpios: solo valores que existen. $options es el de
     * ClaraDashboardData::options() (empresas id => nombre, categorías).
     *
     * empresas: lista de ids de cuentas elegidas, ALL_COMPANIES si se eligieron todas, o null si
     * todavía no se elige ninguna (el tablero pide elegir y no consulta ni actualiza nada).
     * Acepta también ?empresa= (una sola) de las ligas anteriores.
     */
    public function filtersFrom(Request $request, array $options): array
    {
        $date = fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
        $inList = fn ($value, array $list) => is_string($value) && in_array($value, $list, true) ? $value : null;
        $raw = $request->query('empresas', $request->query('empresa'));
        // Sin fechas en la URL (primera entrada o "Limpiar filtros"): el mes en curso. Si la persona
        // borra la fecha a propósito, llega vacía y no se filtra por ella.
        $today = CarbonImmutable::now(config('services.clara.timezone', 'America/Mexico_City'));
        // Periodo de facturación: se identifica por su fecha de inicio (billing_period_start).
        $periodo = $date($request->query('periodo'));
        $periodo = $periodo && array_key_exists($periodo, $options['periods'] ?? []) ? $periodo : null;

        return [
            'empresas'  => $raw === self::ALL_COMPANIES
                ? self::ALL_COMPANIES
                : $this->accountIds($raw, $options['companies'], $options['blocked'] ?? []),
            'categoria' => $inList($request->query('categoria'), $options['categories']),
            // Con periodo de facturación elegido no se pone el mes en curso por defecto: el corte ya acota.
            'desde'     => $request->query->has('desde') ? $date($request->query('desde')) : ($periodo ? null : $today->startOfMonth()->toDateString()),
            'hasta'     => $request->query->has('hasta') ? $date($request->query('hasta')) : ($periodo ? null : $today->toDateString()),
            'periodo'   => $periodo,
            'fiscal'    => $inList($request->query('fiscal'), ['con', 'sin']),
            'estado'    => $inList($request->query('estado'), array_keys(self::STATUSES)),
            'q'         => mb_substr(trim((string) $request->query('q')), 0, 100) ?: null,
        ];
    }

    /**
     * Ids de cuenta válidos de lo que vino en la URL: que el usuario las vea y que se puedan
     * consultar (no bloqueadas). null si ninguno.
     */
    private function accountIds(mixed $raw, array $companies, array $blocked): ?array
    {
        $ids = [];
        foreach ((array) $raw as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id !== false && array_key_exists($id, $companies) && ! array_key_exists($id, $blocked)) {
                $ids[$id] = $id;
            }
        }

        return $ids === [] ? null : array_values($ids);
    }

    public function apply(Collection $rows, array $f): Collection
    {
        $q = $f['q'] ? mb_strtolower($f['q']) : null;

        return $rows->filter(fn (array $r) =>
            (! is_array($f['empresas']) || in_array($r['account_id'], $f['empresas'], true))
            && (! $f['categoria'] || $r['category'] === $f['categoria'])
            && (! $f['desde'] || $r['operation_date'] >= $f['desde'])
            && (! $f['hasta'] || $r['operation_date'] <= $f['hasta'])
            && (empty($f['periodo']) || ($r['billing_period_start'] ?? null) === $f['periodo'])
            && (! $f['fiscal'] || $r['has_invoice'] === ($f['fiscal'] === 'con'))
            && (! $f['estado'] || $r['status'] === $f['estado'])
            && (! $q || str_contains(mb_strtolower($r['holder_name'] . ' ' . $r['merchant']), $q))
        )->values();
    }

    public function build(Collection $rows): array
    {
        $spend = $rows->filter(fn ($r) => $r['amount_mxn'] > 0 && $r['status'] !== 'rejected');
        $total = $spend->sum('amount_mxn');
        $withInvoice = $spend->where('has_invoice', true)->sum('amount_mxn');

        return [
            'kpis' => [
                'total'             => $total,
                'count'             => $spend->count(),
                'average'           => $spend->count() ? $total / $spend->count() : 0,
                'people'            => $spend->pluck('holder_name')->unique()->count(),
                'fiscal_pct'        => $total > 0 ? $withInvoice * 100 / $total : null,
                'fiscal_amount'     => $withInvoice,
                'unverified_amount' => $total - $withInvoice,
                'rejected_count'    => $rows->where('status', 'rejected')->count(),
                'all_count'         => $rows->count(),
            ],
            'by_company'  => $this->sumBy($spend, 'company'),
            'by_category' => $this->topWithRest($this->sumBy($spend, 'category'), 8),
            'by_group'    => array_slice($this->sumBy($spend, 'group'), 0, 10),
            'by_month'    => $this->byMonth($spend),
            'top_people'  => $this->topPeople($spend),
            'unverified'  => $spend->where('has_invoice', false)->sortByDesc('amount_mxn')->take(50)->values()->all(),
            'latest'      => $rows->take(30)->all(),
        ];
    }

    /** [['label', 'total', 'count']] de mayor a menor. */
    private function sumBy(Collection $rows, string $key): array
    {
        return $rows->groupBy($key)
            ->map(fn ($g, $label) => ['label' => $label, 'total' => $g->sum('amount_mxn'), 'count' => $g->count()])
            ->sortByDesc('total')->values()->all();
    }

    /** Las primeras $limit y el resto sumado en "Otras". */
    private function topWithRest(array $items, int $limit): array
    {
        if (count($items) <= $limit) {
            return $items;
        }

        $rest = array_slice($items, $limit - 1);

        return [...array_slice($items, 0, $limit - 1), [
            'label' => 'Otras',
            'total' => array_sum(array_column($rest, 'total')),
            'count' => array_sum(array_column($rest, 'count')),
        ]];
    }

    private function byMonth(Collection $spend): array
    {
        return $spend->groupBy(fn ($r) => substr($r['operation_date'], 0, 7))
            ->sortKeys()
            ->map(fn ($g, $month) => [
                'label' => CarbonImmutable::parse("$month-01")->locale('es')->isoFormat('MMM YY'),
                'total' => $g->sum('amount_mxn'),
                'count' => $g->count(),
            ])->values()->all();
    }

    private function topPeople(Collection $spend): array
    {
        return $spend->groupBy('holder_name')
            ->map(function (Collection $g, $name) {
                $total = $g->sum('amount_mxn');
                $months = $g->pluck('operation_date')->map(fn ($d) => substr($d, 0, 7))->unique()->count();

                return [
                    'name'       => $name,
                    'company'    => $g->first()['company'],
                    'group'      => $g->first()['group'],
                    'total'      => $total,
                    'count'      => $g->count(),
                    'monthly'    => $months ? $total / $months : $total,
                    'fiscal_pct' => $total > 0 ? $g->where('has_invoice', true)->sum('amount_mxn') * 100 / $total : null,
                ];
            })
            ->sortByDesc('total')->take(15)->values()->all();
    }
}
