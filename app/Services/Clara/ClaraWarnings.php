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
            'count'    => $expired->count() + $expiring->count() + ($calls['isWarning'] ? 1 : 0),
        ];
    }

    private function calls(Collection $accounts): array
    {
        $today = ClaraSyncService::today();
        $byAccount = ClaraSyncRun::whereIn('clara_account_id', $accounts->modelKeys())
            ->whereBetween('synced_on', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()])
            ->selectRaw('clara_account_id, SUM(api_calls) AS calls, COUNT(*) AS runs')
            ->groupBy('clara_account_id')
            ->get()
            ->keyBy('clara_account_id');

        $synced = (int) $byAccount->sum('calls');
        $reserved = max(0, (int) config('services.clara.reserved_calls', 15));
        $limit = max(1, (int) config('services.clara.monthly_call_limit', 2000));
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
            'isWarning' => $pct >= (int) config('services.clara.calls_warning_pct', 80),
            'byAccount' => $accounts
                ->map(fn ($a) => [
                    'name'  => $a->name,
                    'calls' => (int) ($byAccount[$a->id]->calls ?? 0),
                    'runs'  => (int) ($byAccount[$a->id]->runs ?? 0),
                ])
                ->filter(fn ($row) => $row['calls'] > 0)
                ->sortByDesc('calls')
                ->values()
                ->all(),
        ];
    }
}
