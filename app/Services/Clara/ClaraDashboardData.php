<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use App\Models\ClaraTransaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lo que el tablero de Tarjeta Clara lee de la base: las cuentas que el usuario puede ver (según
 * las empresas a las que tiene acceso) y sus transacciones con la forma que espera
 * ClaraSpendSummary.
 */
class ClaraDashboardData
{
    /** Estados de la API → los del tablero (ClaraSpendSummary::STATUSES). */
    private const STATUS_MAP = [
        'AUTHORIZED'     => 'authorized',
        'REJECTED'       => 'rejected',
        'PRE_AUTHORIZED' => 'pending',
        'NOTIFICATION'   => 'notification',
    ];

    /**
     * Cuentas que el usuario ve en este tablero: las de sus empresas, salvo los administradores,
     * que en este módulo ven todas las cuentas de Clara aunque su alcance en el resto del portal
     * sea de un solo grupo (pedido 27-nov-2026: el gasto de Clara se administra de forma central).
     * Solo aplica aquí; los permisos del resto del sistema no cambian.
     *
     * @return Collection<int, ClaraAccount>
     */
    public function accounts(User $user): Collection
    {
        $query = $user->isAdmin() ? ClaraAccount::query() : ClaraAccount::visibleTo($user);

        return $query
            ->with('company:id,name')
            ->orderBy('name')
            ->get();
    }

    /** Opciones de los filtros: empresas (id => razón social), categorías y periodo con datos. */
    public function options(Collection $accounts): array
    {
        $ids = $accounts->modelKeys();
        $base = ClaraTransaction::query()->whereIn('clara_account_id', $ids);

        return [
            'companies'  => $accounts->pluck('name', 'id')->all(),
            'categories' => (clone $base)->whereNotNull('merchant_category')->distinct()
                ->orderBy('merchant_category')->pluck('merchant_category')->all(),
            // Cortes de la tarjeta (billing_period_*): inicio => "3 nov – 2 dic 2026", más reciente primero.
            'periods'    => (clone $base)->whereNotNull('billing_period_start')
                ->select('billing_period_start', 'billing_period_end')->distinct()
                ->orderByDesc('billing_period_start')->limit(36)->toBase()->get()
                ->mapWithKeys(fn ($p) => [substr((string) $p->billing_period_start, 0, 10) => self::periodLabel($p->billing_period_start, $p->billing_period_end)])
                ->all(),
            'from'       => (clone $base)->min('operation_date'),
            'to'         => (clone $base)->max('operation_date'),
        ];
    }

    /**
     * Transacciones de las cuentas elegidas en el periodo del filtro. Los demás filtros
     * (categoría, factura, estado, búsqueda) los aplica ClaraSpendSummary::apply().
     */
    public function rows(Collection $accounts, array $filters): Collection
    {
        $names = $accounts->pluck('name', 'id');

        return ClaraTransaction::query()
            ->whereIn('clara_account_id', $accounts->modelKeys())
            ->when($filters['desde'], fn ($q, $d) => $q->whereDate('operation_date', '>=', $d))
            ->when($filters['hasta'], fn ($q, $d) => $q->whereDate('operation_date', '<=', $d))
            ->when($filters['periodo'] ?? null, fn ($q, $d) => $q->whereDate('billing_period_start', $d))
            ->orderByDesc('operation_date')
            ->orderByDesc('id')
            ->toBase()
            ->get([
                'uuid', 'clara_account_id', 'operation_date', 'accounting_date', 'holder_name', 'holder_groups',
                'location', 'card_last4', 'merchant_category', 'merchant_name', 'amount_mxn', 'original_amount',
                'original_currency', 'status', 'approval_status', 'has_invoice', 'has_attachments', 'invoice_uuid', 'billing_period_start',
            ])
            ->map(fn ($t) => [
                'uuid'              => $t->uuid,
                'account_id'        => (int) $t->clara_account_id,
                'company'           => $names[$t->clara_account_id] ?? '—',
                'operation_date'    => substr((string) ($t->operation_date ?? $t->accounting_date), 0, 10),
                'holder_name'       => $t->holder_name ?: 'Sin titular',
                'group'             => $t->holder_groups ?: 'Sin grupo',
                'zone'              => $t->location,
                'card_last4'        => $t->card_last4,
                'category'          => $t->merchant_category ?: 'Sin categoría',
                'merchant'          => $t->merchant_name ?: '—',
                'amount_mxn'        => (float) $t->amount_mxn,
                'original_amount'   => $t->original_amount !== null ? (float) $t->original_amount : null,
                'original_currency' => $t->original_currency ?: 'MXN',
                'status'            => self::STATUS_MAP[$t->status] ?? 'other',
                'approval_status'   => $t->approval_status,
                'has_invoice'       => (bool) $t->has_invoice,
                'invoice_uuid'      => $t->invoice_uuid,
                'billing_period_start' => $t->billing_period_start ? substr((string) $t->billing_period_start, 0, 10) : null,
                'has_attachments'   => (bool) $t->has_attachments,
            ]);
    }

    /** "2026-11-03" + "2026-12-02" → "3 nov – 2 dic 2026" (el año del inicio solo si cambia). */
    public static function periodLabel(mixed $start, mixed $end): string
    {
        $s = Carbon::parse($start)->locale('es');
        $e = $end ? Carbon::parse($end)->locale('es') : null;
        if (! $e) {
            return 'Desde el ' . $s->isoFormat('D MMM YYYY');
        }

        return $s->isoFormat($s->year === $e->year ? 'D MMM' : 'D MMM YYYY') . ' – ' . $e->isoFormat('D MMM YYYY');
    }
}
