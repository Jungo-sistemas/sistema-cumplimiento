<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Conexión a la API de Clara de UNA cuenta (cada razón social tiene su propia key).
 *
 * - mTLS: certificado y llave de storage/app/private/clara/{id} en cada petición.
 * - OAuth2: el token dura 24 h; se guarda (cifrado) en caché por cuenta para no pedirlo dos veces
 *   el mismo día. Pedirlo también cuenta como llamada.
 * - $calls cuenta cada llamada hecha (token incluido) y $callsByKind las separa por tipo, para
 *   la bitácora de consumo (clara_sync_runs).
 */
class ClaraClient
{
    /** Tipos de llamada => columna de clara_sync_runs donde se guardan. */
    public const KINDS = [
        'token'          => 'token_calls',
        'transactions'   => 'transaction_calls',
        'invoice_list'   => 'invoice_list_calls',
        'invoice_single' => 'invoice_single_calls',
    ];

    public int $calls = 0;

    /** @var array<string, int> llamadas por tipo (ver KINDS) */
    public array $callsByKind = ['token' => 0, 'transactions' => 0, 'invoice_list' => 0, 'invoice_single' => 0];

    /** Llamadas por tipo con el nombre de su columna en clara_sync_runs. */
    public function callColumns(): array
    {
        $columns = [];
        foreach (self::KINDS as $kind => $column) {
            $columns[$column] = $this->callsByKind[$kind];
        }

        return $columns;
    }

    public function __construct(private readonly ClaraAccount $account)
    {
        if (! $account->hasCredentials()) {
            throw new ClaraApiException("La cuenta {$account->name} no tiene credenciales completas.");
        }
    }

    /**
     * Una página de transacciones de /api/v3/transactions. $query: page, size (≤ 100) y filtros de
     * Clara, p. ej. lastUpdateDateRangeStart / lastUpdateDateRangeEnd (YYYY-MM-DD).
     */
    public function transactions(array $query): array
    {
        return $this->get('/api/v3/transactions', $query, 'transactions');
    }

    /**
     * Lista de facturas (CFDI) de la empresa: GET /api/v3/invoices. $query: page, size (≤ 100),
     * documentDateRangeStart / documentDateRangeEnd (YYYY-MM-DD, juntos), transactionUuid…
     */
    public function invoices(array $query): array
    {
        return $this->get('/api/v3/invoices', $query, 'invoice_list');
    }

    /** Facturas (CFDI) ligadas a una transacción: GET /api/v3/transactions/{uuid}/invoices. */
    public function transactionInvoices(string $transactionUuid): array
    {
        return $this->get('/api/v3/transactions/' . rawurlencode($transactionUuid) . '/invoices', [], 'invoice_single');
    }

    private function get(string $path, array $query, string $kind, bool $retried = false): array
    {
        $token = $this->token(); // si no está en caché, cuenta como llamada de token
        $response = $this->send(fn (PendingRequest $http) => $http
            ->withToken($token)
            ->get($path, $query), $kind);

        // Token vencido o revocado antes de tiempo: uno nuevo y un solo reintento.
        if ($response->status() === 401 && ! $retried && ! $this->isRateLimited($response)) {
            Cache::forget($this->tokenCacheKey());

            return $this->get($path, $query, $kind, true);
        }

        $this->ensureOk($response, $path);

        return $response->json() ?? [];
    }

    private function token(): string
    {
        $cached = Cache::get($this->tokenCacheKey());
        if ($cached) {
            return Crypt::decryptString($cached);
        }

        $response = $this->send(fn (PendingRequest $http) => $http
            ->withBasicAuth($this->account->client_id, $this->account->client_secret)
            ->asForm()
            ->post('/oauth/token', ['grant_type' => 'client_credentials']), 'token');

        $this->ensureOk($response, '/oauth/token');

        $token = $response->json('access_token');
        if (! $token) {
            throw new ClaraApiException('Clara no regresó un token de acceso.');
        }

        // Unos minutos antes de que venza, para no usarlo en su último segundo.
        $ttl = max(60, (int) $response->json('expires_in', 86400) - 300);
        Cache::put($this->tokenCacheKey(), Crypt::encryptString($token), $ttl);

        return $token;
    }

    private function send(callable $request, string $kind): Response
    {
        $this->calls++;
        $this->callsByKind[$kind] = ($this->callsByKind[$kind] ?? 0) + 1;

        try {
            return $request(
                Http::baseUrl(rtrim(config('services.clara.base_url'), '/'))
                    ->withOptions([
                        'cert'    => $this->account->certificatePath(),
                        'ssl_key' => $this->account->privateKeyPath(),
                    ])
                    ->timeout(config('services.clara.timeout', 30))
                    ->acceptJson()
            );
        } catch (ConnectionException $e) {
            // Certificado rechazado, sin red, inspección SSL de un antivirus…
            throw new ClaraApiException('No se pudo conectar con Clara: ' . $e->getMessage());
        }
    }

    private function ensureOk(Response $response, string $path): void
    {
        if ($response->successful()) {
            return;
        }

        $detail = $response->json('message') ?? $response->json('error_description') ?? $response->json('error');
        $message = match (true) {
            $this->isRateLimited($response)  => 'Clara limitó las llamadas (ráfaga agotada); se reintenta en la siguiente actualización.',
            $response->status() === 401      => 'Clara rechazó las credenciales (¿vencidas o revocadas?).',
            $response->status() === 403      => 'La key no tiene permiso para esta consulta.',
            default                          => "Clara respondió {$response->status()} en $path.",
        };

        throw new ClaraApiException(trim($message . ($detail && is_string($detail) ? " ($detail)" : '')), $response->status());
    }

    /** Clara contesta 401 también cuando se agota la ráfaga: se distingue por su header. */
    private function isRateLimited(Response $response): bool
    {
        return $response->status() === 429
            || ($response->status() === 401 && $response->header('X-RateLimit-Remaining') === '0');
    }

    private function tokenCacheKey(): string
    {
        return 'clara:token:' . $this->account->getKey();
    }
}
