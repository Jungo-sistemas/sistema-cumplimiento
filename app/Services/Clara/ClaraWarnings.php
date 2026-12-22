<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use App\Models\ClaraSyncRun;
use Illuminate\Support\Collection;

/**
 * Avisos del tablero de Tarjeta Clara (ícono junto a "Exportar Excel"):
 *   - Credenciales vencidas o que vencen en los próximos ClaraAccount::EXPIRY_WARNING_DAYS días.
 *   - Llamadas a la API en el mes (día de Ciudad de México) contra el límite del plan. Se suman
 *     las apartadas para pruebas hechas fuera del sistema (services.clara.reserved_calls), que no
 *     quedan en clara_sync_runs. Es aviso cuando el uso llega a services.clara.calls_warning_pct.
 *
 * El dato oficial de llamadas es el de Clara (portal › Insights); esto es lo que ve el sistema.
 */
class ClaraWarnings
{
    public function for(Collection $accounts): array
    {
        $expired = $accounts->filter->credentialsExpired()->sortBy('credentials_expire_at')->values();
        $expiring = $accounts->filter->credentialsExpireSoon()->sortBy('credentials_expire_at')->values();
        $calls = $this->calls($accounts);

        return [
            'expired'  => $expired,
            'expiring' => $expiring,
            'calls'    => $calls,
            // Un aviso por cada empresa que pasó el % de su límite (o el total, si nadie en particular).
            'count'    => $expired->count() + $expiring->count() + max($calls['warningAccounts'], $calls['isWarning'] ? 1 : 0),
        ];
    }

    /** Totales del mes por tipo de llamada (todas las cuentas visibles). */
    private function kindTotals(Collection $byAccount): array
    {
        $totals = [
            'token'          => (int) $byAccount->sum('token'),
            'transactions'   => (int) $byAccount->sum('transactions'),
            'invoice_list'   => (int) $byAccount->sum('invoice_list'),
            'invoice_single' => (int) $byAccount->sum('invoice_single'),
        ];

        return $totals + ['other' => max(0, (int) $byAccount->sum('calls') - array_sum($totals))];
    }

    private function calls(Collection $accounts): array
    {
        $result = $this->callTotals($accounts);
        $result['warningAccounts'] = count(array_filter($result['byAccount'], fn ($row) => $row['isWarning']));

        return $result;
    }

    private function callTotals(Collection $accounts): array
    {
        $today = ClaraSyncService::today();
        $byAccount = ClaraSyncRun::whereIn('clara_account_id', $accounts->modelKeys())
            ->whereBetween('synced_on', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()])
            ->selectRaw("clara_account_id, SUM(api_calls) AS calls, SUM(CASE WHEN type = 'sync' THEN 1 ELSE 0 END) AS runs,
                SUM(CASE WHEN type = 'manual' THEN 1 ELSE 0 END) AS manual_runs,
                SUM(token_calls) AS token, SUM(transaction_calls) AS transactions,
                SUM(invoice_list_calls) AS invoice_list, SUM(invoice_single_calls) AS invoice_single")
            ->groupBy('clara_account_id')
            ->get()
            ->keyBy('clara_account_id');

        // Cada empresa tiene su límite (ClaraAccount::monthlyCallLimit); el total es la suma.
        $warnPct = (int) config('services.clara.calls_warning_pct', 80);
        $synced = (int) $byAccount->sum('calls');
        $reserved = max(0, (int) config('services.clara.reserved_calls', 15));
        $limit = max(1, (int) $accounts->sum(fn ($a) => $a->monthlyCallLimit()));
        $used = $synced + $reserved;
        $pct = min(100, $used * 100 / $limit);

        return [
            'month'     => $today->locale('es')->isoFormat('MMMM YYYY'),
            'synced'    => $synced,
            'reserved'  => $reserved,
            'used'      => $used,
            'limit'     => $limit,
            'remaining' => max(0, $limit - $used),
            'pct'       => $pct,
            'isWarning' => $pct >= $warnPct,
            'warnPct'   => $warnPct,
            // Desglose por tipo de llamada (ClaraClient::KINDS). "other" = llamadas de corridas
            // anteriores al desglose (11-dic-2026), que solo guardaron el total.
            'byKind'    => $this->kindTotals($byAccount),
            'byAccount' => $accounts
                ->map(function ($a) use ($byAccount, $warnPct) {
                    $row = $byAccount[$a->id] ?? null;
                    $kinds = [
                        'token'          => (int) ($row->token ?? 0),
                        'transactions'   => (int) ($row->transactions ?? 0),
                        'invoice_list'   => (int) ($row->invoice_list ?? 0),
                        'invoice_single' => (int) ($row->invoice_single ?? 0),
                    ];
                    $calls = (int) ($row->calls ?? 0);
                    $accountLimit = $a->monthlyCallLimit();
                    $accountPct = $calls * 100 / $accountLimit;

                    return [
                        'name'        => $a->name,
                        'calls'       => $calls,
                        'limit'       => $accountLimit,
                        'pct'         => $accountPct,
                        'isWarning'   => $accountPct >= $warnPct,
                        'runs'        => (int) ($row->runs ?? 0),
                        'manual_runs' => (int) ($row->manual_runs ?? 0),
                        'other'       => max(0, $calls - array_sum($kinds)),
                    ] + $kinds;
                })
                // Todas las empresas, la más cerca de su límite primero.
                ->sortByDesc('pct')
                ->values()
                ->all(),
        ] + ['warningAccounts' => 0];
    }
}
