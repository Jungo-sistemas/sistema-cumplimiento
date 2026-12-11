<?php

namespace App\Http\Controllers;

use App\Jobs\SyncClaraAccount;
use App\Services\Clara\ClaraDashboardData;
use App\Services\Clara\ClaraSpendSummary;
use App\Services\Clara\ClaraSyncService;
use App\Services\Clara\ClaraWarnings;
use App\Support\PortalModules;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Flujos › Administración de Gastos de Tarjeta Clara.
 *
 * Se abre desde /proximamente/tarjeta-clara (ver ComingSoonController::PREVIEWS) hasta que tenga
 * ruta propia. Cada quien ve solo las cuentas de sus empresas (ClaraAccount::visibleTo).
 *
 * Actualización bajo demanda (regla acordada 27-nov-2026): al entrar no se consulta nada; la
 * persona elige una o varias empresas (o todas), y las que no se han actualizado hoy se piden a
 * Clara —máximo una vez al día por empresa—. Una sola empresa se actualiza en la misma petición
 * (unos segundos); varias se mandan a la cola para no dejar la página esperando, y la página se
 * recarga sola una vez para mostrar lo nuevo.
 */
class TarjetaClaraController extends Controller
{
    public function index(
        Request $request,
        ClaraDashboardData $data,
        ClaraSpendSummary $summary,
        ClaraSyncService $sync,
        ClaraWarnings $warnings,
    ) {
        $user = $request->user();
        $accounts = $data->accounts($user);

        // Cuentas que no se pueden consultar (credenciales vencidas o faltantes, desactivadas):
        // salen en el selector deshabilitadas, con el motivo, y no entran en "Todas".
        $blocked = $accounts->mapWithKeys(fn ($a) => [$a->id => $sync->blockedReason($a)])->filter()->all();
        $options = $data->options($accounts) + ['blocked' => $blocked];
        $filters = $summary->filtersFrom($request, $options);

        $view = [
            'section'       => PortalModules::COMING_SOON['tarjeta-clara'],
            'filters'       => $filters,
            'options'       => $options,
            'hasAccounts'   => $accounts->isNotEmpty(),
            'needsSelection' => $filters['empresas'] === null,
            // Credenciales por vencer y llamadas del mes: asunto de administración.
            'warnings'      => $user->isAdmin() ? $warnings->for($accounts) : null,
            // Importar el Excel histórico de Clara (ClaraImportController): solo administradores.
            'canImport'     => $user->isAdmin() && $accounts->isNotEmpty(),
            // Buscar el folio de una compra a mano (1 llamada, con confirmación): solo administradores.
            'canFetchFolio' => $user->isAdmin(),
            // Solo compras anteriores a esta fecha llevan el botón; las de la ventana
            // (services.clara.invoice_window_days) se resuelven solas con la lista de facturas.
            'folioCutoff'   => app(\App\Services\Clara\ClaraInvoiceFetcher::class)->windowStart()->toDateString(),
        ];

        // Hasta que se elige una empresa (o "Todas") no se consulta ni se actualiza nada.
        if ($view['needsSelection']) {
            return view('tarjeta-clara.index', $view + [
                'report' => $summary->build(collect()), 'syncStatus' => [], 'updating' => [], 'queueStuck' => false,
            ]);
        }

        $selected = is_array($filters['empresas'])
            ? $accounts->whereIn('id', $filters['empresas'])->values()
            : $accounts->reject(fn ($a) => isset($blocked[$a->id]))->values();
        $updating = $this->refreshIfDue($selected, $sync, $user->id);

        // Una sola empresa se actualiza aquí mismo: se recarga su estado y el periodo con datos.
        if ($selected->count() === 1) {
            $selected->first()->refresh();
            $view['options'] = $data->options($accounts) + ['blocked' => $blocked];
        }

        $rows = $data->rows($selected, $filters);

        return view('tarjeta-clara.index', $view + [
            'report'     => $summary->build($summary->apply($rows, $filters)),
            'syncStatus' => $this->syncStatus($selected, $sync, $updating),
            'updating'   => $updating,
            'queueStuck' => $updating !== [] && $this->queueLooksStuck(),
        ]);
    }

    /**
     * Hay actualizaciones de Clara esperando en la cola desde hace más de 5 minutos: casi seguro
     * no hay un worker corriendo (php artisan queue:work). Solo aplica a la cola en base de datos.
     */
    private function queueLooksStuck(): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }

        try {
            return DB::table(config('queue.connections.database.table', 'jobs'))
                ->where('payload', 'like', '%SyncClaraAccount%')
                ->where('created_at', '<', now()->subMinutes(5)->getTimestamp())
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Pide a Clara lo de las cuentas elegidas que no se han actualizado hoy. Regresa los ids que se
     * mandaron a la cola (vacío si se actualizó aquí mismo o no hacía falta).
     */
    private function refreshIfDue(Collection $selected, ClaraSyncService $sync, int $userId): array
    {
        $done = $sync->syncedTodayIds($selected->modelKeys());
        $due = $selected->filter(fn ($a) => ! in_array($a->id, $done, true) && ! $sync->blockedReason($a));

        if ($due->isEmpty()) {
            return [];
        }

        if ($selected->count() === 1) {
            // Transacciones + folios pendientes (hasta services.clara.invoice_pages llamadas):
            // puede pasar de los 30 s que PHP da por defecto.
            @set_time_limit(180);
            $sync->sync($due->first(), $userId);

            return [];
        }

        // ShouldBeUnique: si alguien más ya la mandó a la cola, no se duplica.
        $due->each(fn ($a) => SyncClaraAccount::dispatch($a->id, $userId));

        return $due->modelKeys();
    }

    /** Estado de actualización de cada cuenta elegida, para el aviso del tablero. */
    private function syncStatus(Collection $selected, ClaraSyncService $sync, array $updating): array
    {
        $tz = config('services.clara.timezone', 'America/Mexico_City');
        $done = $sync->syncedTodayIds($selected->modelKeys());

        return $selected->map(function ($account) use ($sync, $updating, $done, $tz) {
            $blocked = $sync->blockedReason($account);

            return [
                'name'     => $account->name,
                'state'    => match (true) {
                    in_array($account->id, $updating, true) => 'updating',
                    $blocked !== null                        => 'blocked',
                    $account->last_sync_status === 'error'   => 'error',
                    in_array($account->id, $done, true)      => 'ok',
                    default                                  => 'pending',
                },
                'message'  => $blocked ?? ($account->last_sync_status === 'error' ? $account->last_sync_error : null),
                'syncedAt' => $account->last_synced_at?->timezone($tz),
            ];
        })->values()->all();
    }
}
