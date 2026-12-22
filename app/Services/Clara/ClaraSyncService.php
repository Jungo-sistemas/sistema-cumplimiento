<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use App\Models\ClaraSyncRun;
use App\Models\ClaraTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Actualiza las transacciones de una cuenta de Clara contra la API.
 *
 * Reglas (acordadas 27-nov-2026):
 *   - Solo se actualiza lo que alguien consulta (la empresa elegida en el tablero, o todas).
 *   - Máximo UNA actualización al día por empresa (día de Ciudad de México), aunque la consulten
 *     muchos: cualquier corrida del día, buena o con error, cuenta. --force solo para pruebas.
 *   - Esa actualización baja todas las páginas que hagan falta desde la última vez (cada página,
 *     hasta 100 transacciones, es una llamada; el token, otra, y se reutiliza 24 h).
 *   - Lo que baja se guarda de inmediato (upsert por uuid), aunque una página posterior falle.
 *   - Al terminar, se piden los folios fiscales pendientes (ClaraInvoiceFetcher, con tope por
 *     actualización); esas llamadas cuentan en la misma corrida.
 */
class ClaraSyncService
{
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly ClaraTransactionMapper $mapper,
        private readonly ClaraInvoiceFetcher $invoices,
    ) {}

    /** Hoy en el huso de Clara (America/Mexico_City). */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('services.clara.timezone', 'America/Mexico_City'))->startOfDay();
    }

    public function syncedToday(ClaraAccount $account): bool
    {
        return $account->syncRuns()->where('type', ClaraSyncRun::TYPE_SYNC)
            ->whereDate('synced_on', self::today()->toDateString())->exists();
    }

    /** De estas cuentas, las que ya tuvieron su actualización de hoy (una sola consulta). */
    public function syncedTodayIds(array $accountIds): array
    {
        return ClaraSyncRun::whereIn('clara_account_id', $accountIds)
            ->where('type', ClaraSyncRun::TYPE_SYNC)
            ->whereDate('synced_on', self::today()->toDateString())
            ->distinct()
            ->pluck('clara_account_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Por qué una cuenta no se puede actualizar (sin llamar a Clara), o null si sí se puede. */
    public function blockedReason(ClaraAccount $account): ?string
    {
        return match (true) {
            ! $account->is_active           => 'La cuenta está desactivada.',
            ! $account->hasCredentials()    => 'La cuenta no tiene credenciales cargadas.',
            $account->credentialsExpired()  => 'Las credenciales vencieron el ' . $account->credentials_expire_at->format('d/m/Y') . '.',
            default                         => null,
        };
    }

    /**
     * Actualiza la cuenta si le toca hoy. Regresa la corrida, o null si no se llamó a Clara (ya
     * se actualizó hoy, está bloqueada o otra actualización de la misma cuenta va en curso).
     */
    public function sync(ClaraAccount $account, ?int $triggeredBy = null, bool $force = false): ?ClaraSyncRun
    {
        if ($reason = $this->blockedReason($account)) {
            $account->update(['last_sync_status' => ClaraAccount::SYNC_ERROR, 'last_sync_error' => $reason]);

            return null;
        }

        // Dos personas abriendo la misma empresa a la vez no gastan dos actualizaciones.
        $lock = Cache::lock('clara:sync:' . $account->getKey(), 900);
        if (! $lock->get()) {
            return null;
        }

        try {
            if (! $force && $this->syncedToday($account)) {
                return null;
            }

            return $this->run($account->fresh(), $triggeredBy);
        } finally {
            $lock->release();
        }
    }

    private function run(ClaraAccount $account, ?int $triggeredBy): ClaraSyncRun
    {
        $today = self::today();
        $windowStart = $this->windowStart($account, $today);

        $run = $account->syncRuns()->create([
            'synced_on'    => $today->toDateString(),
            'status'       => ClaraSyncRun::STATUS_RUNNING,
            'window_start' => $windowStart->toDateString(),
            'triggered_by' => $triggeredBy,
            'started_at'   => now(),
        ]);

        $client = new ClaraClient($account);
        $maxPages = max(1, (int) config('services.clara.max_pages', 30));
        $fetched = $created = $updated = $invoices = 0;
        $page = 0;

        try {
            do {
                $data = $client->transactions([
                    'page'                     => $page,
                    'size'                     => self::PAGE_SIZE,
                    'lastUpdateDateRangeStart' => $windowStart->toDateString(),
                    'lastUpdateDateRangeEnd'   => $today->toDateString(),
                ]);

                $items = $data['content'] ?? [];
                [$new, $changed] = $this->store($items, $account->getKey());
                $fetched += count($items);
                $created += $new;
                $updated += $changed;

                $totalPages = (int) ($data['totalPages'] ?? 1);
                $page++;
            } while ($page < $totalPages && $page < $maxPages);

            if ($page < $totalPages) {
                // Lo bajado ya quedó guardado; el cursor no avanza para que mañana se complete.
                throw new ClaraApiException("Se llegó al tope de $maxPages páginas por actualización (faltan "
                    . ($totalPages - $page) . '). Se completa en la siguiente actualización.');
            }

            // Folios fiscales de las compras que ya tienen factura en Clara (con tope; ver ClaraInvoiceFetcher).
            $invoices = $this->invoices->fetchPending($client, $account);

            $run->update([
                'status' => ClaraSyncRun::STATUS_OK,
                'api_calls' => $client->calls, ...$client->callColumns(),
                'fetched' => $fetched, 'created_count' => $created, 'updated_count' => $updated,
                'invoices_found' => $invoices,
                'finished_at' => now(),
            ]);

            // La siguiente ventana empieza hoy: lo que cambie el resto del día se vuelve a pedir
            // (el upsert por uuid evita duplicados).
            $account->update([
                'last_synced_at'   => now(),
                'last_sync_status' => ClaraAccount::SYNC_OK,
                'last_sync_error'  => null,
                'sync_cursor'      => $today->toDateString(),
            ]);
        } catch (Throwable $e) {
            $message = $e instanceof ClaraApiException ? $e->getMessage() : 'Error inesperado: ' . Str::limit($e->getMessage(), 500);

            $run->update([
                'status' => ClaraSyncRun::STATUS_ERROR, 'error' => $message,
                'api_calls' => $client->calls, ...$client->callColumns(),
                'fetched' => $fetched, 'created_count' => $created, 'updated_count' => $updated,
                'finished_at' => now(),
            ]);
            $account->update(['last_sync_status' => ClaraAccount::SYNC_ERROR, 'last_sync_error' => $message]);

            if (! $e instanceof ClaraApiException) {
                Log::error('Clara: falló la actualización de la cuenta ' . $account->getKey(), ['exception' => $e]);
            }
        }

        return $run->fresh();
    }

    /** Desde qué fecha de última actualización se pide: el cursor, la fecha configurada o 7 días atrás. */
    private function windowStart(ClaraAccount $account, CarbonImmutable $today): CarbonImmutable
    {
        if ($account->sync_cursor) {
            return CarbonImmutable::parse($account->sync_cursor->toDateString());
        }

        $from = config('services.clara.sync_from');

        return $from ? CarbonImmutable::parse($from) : $today->subDays(7);
    }

    /** Guarda una página (upsert por uuid). Regresa [nuevas, actualizadas]. */
    private function store(array $items, int $accountId): array
    {
        $items = array_values(array_filter($items, fn ($t) => ! empty($t['uuid'])));
        if ($items === []) {
            return [0, 0];
        }

        $now = now();
        $rows = array_map(fn ($t) => $this->mapper->toRow($t, $accountId) + ['created_at' => $now, 'updated_at' => $now], $items);
        $uuids = array_column($rows, 'uuid');
        $existing = ClaraTransaction::whereIn('uuid', $uuids)->count();

        // Solo se actualiza lo que viene de la API: correo, grupos, ubicación, aprobador y folio
        // (que llegan del Excel) se conservan.
        $updateColumns = array_values(array_diff(array_keys($rows[0]), ['uuid', 'created_at']));
        ClaraTransaction::upsert($rows, ['uuid'], $updateColumns);

        return [count($rows) - $existing, $existing];
    }
}
