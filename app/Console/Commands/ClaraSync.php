<?php

namespace App\Console\Commands;

use App\Models\ClaraAccount;
use App\Services\Clara\ClaraSyncService;
use Illuminate\Console\Command;

/**
 * Actualiza cuentas de Clara desde la consola (pruebas y soporte). En el día a día la
 * actualización la dispara el tablero al consultar una empresa; este comando respeta la misma
 * regla de una vez al día por empresa, salvo con --force.
 *
 *   php artisan clara:sync 9            → solo la cuenta 9
 *   php artisan clara:sync --all        → todas las activas que no se han actualizado hoy
 *   php artisan clara:sync 9 --force    → aunque ya se haya actualizado hoy (gasta llamadas)
 */
class ClaraSync extends Command
{
    protected $signature = 'clara:sync
                            {accounts?* : IDs de clara_accounts}
                            {--all : Todas las cuentas activas}
                            {--force : Actualiza aunque ya se haya hecho hoy (gasta llamadas de Clara)}';

    protected $description = 'Baja de la API de Clara las transacciones nuevas o modificadas (máximo una vez al día por empresa)';

    public function handle(ClaraSyncService $sync): int
    {
        $ids = $this->argument('accounts');

        if ($ids === [] && ! $this->option('all')) {
            $this->error('Indica los IDs de las cuentas o usa --all.');
            $this->line('Cuentas: ' . ClaraAccount::orderBy('id')->get()->map(fn ($a) => "$a->id={$a->name}")->implode(', '));

            return self::FAILURE;
        }

        $accounts = ClaraAccount::with('company')
            ->when($ids !== [], fn ($q) => $q->whereIn('id', $ids))
            ->when($ids === [], fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->get();

        if ($this->option('force') && ! $this->confirm('Con --force se gastan llamadas aunque ya se haya actualizado hoy. ¿Continuar?', true)) {
            return self::SUCCESS;
        }

        $rows = [];
        $totalCalls = 0;

        foreach ($accounts as $account) {
            $this->line("· {$account->name}…");
            $run = $sync->sync($account, null, (bool) $this->option('force'));
            $account->refresh();

            if (! $run) {
                $rows[] = [$account->id, $account->name, '—', '—', '—', '—', $sync->blockedReason($account)
                    ?? ($sync->syncedToday($account) ? 'Ya se actualizó hoy' : 'Otra actualización en curso')];
                continue;
            }

            $totalCalls += $run->api_calls;
            $rows[] = [
                $account->id,
                $account->name,
                strtoupper($run->status),
                $run->api_calls,
                "{$run->fetched} ({$run->created_count} nuevas)",
                $run->invoices_found,
                $run->error ?? 'Desde ' . $run->window_start?->format('d/m/Y'),
            ];
        }

        $this->table(['ID', 'Cuenta', 'Resultado', 'Llamadas', 'Transacciones', 'Folios', 'Detalle'], $rows);
        $this->info("Llamadas a Clara en esta corrida: $totalCalls");

        return self::SUCCESS;
    }
}
