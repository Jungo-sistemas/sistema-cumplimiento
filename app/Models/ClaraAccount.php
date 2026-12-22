<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Cuenta de Tarjeta Clara (un juego de credenciales de la API) de una empresa del sistema.
 * Ver la migración create_clara_accounts_table para el porqué de cada campo.
 */
class ClaraAccount extends Model
{
    public const SYNC_OK    = 'ok';
    public const SYNC_ERROR = 'error';

    /** Días antes del vencimiento de las credenciales en que se empieza a avisar. */
    public const EXPIRY_WARNING_DAYS = 30;

    /** Disco y carpeta donde viven el certificado y la llave privada de cada cuenta. */
    public const DISK = 'private';

    protected $fillable = [
        'company_id',
        'name',
        'rfc',
        'excel_aliases',
        'is_active',
        'project_name',
        'client_id',
        'client_secret',
        'credentials_expire_at',
        'monthly_call_limit',
        'last_synced_at',
        'last_sync_status',
        'last_sync_error',
        'sync_cursor', 'invoice_scan',
    ];

    // Nunca deben salir en toArray()/JSON (vistas con @json, respuestas de API, logs).
    protected $hidden = [
        'client_id',
        'client_secret',
    ];

    protected function casts(): array
    {
        return [
            'is_active'             => 'boolean',
            'excel_aliases'         => 'array',
            'client_secret'         => 'encrypted',
            'credentials_expire_at' => 'datetime',
            'monthly_call_limit'    => 'integer',
            'last_synced_at'        => 'datetime',
            'sync_cursor'           => 'date',
            'invoice_scan'          => 'array',
        ];
    }

    /**
     * Llamadas a la API al mes que le tocan a este sistema para la empresa (la mitad del acuerdo
     * con Clara; la otra mitad es de otro desarrollo). Solo para avisos.
     */
    public function monthlyCallLimit(): int
    {
        return max(1, (int) ($this->monthly_call_limit ?? config('services.clara.monthly_call_limit', 400)));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(ClaraTransaction::class);
    }

    public function syncRuns(): HasMany
    {
        return $this->hasMany(ClaraSyncRun::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Cuentas de las empresas que el usuario puede ver (mismo alcance que el resto del sistema). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isGlobalScope() || $user->isSuperAdmin()) {
            return $query;
        }

        return $query->whereIn('company_id', $user->accessibleCompanyIds());
    }

    /** Carpeta relativa al disco "private": clara/{id}. */
    public function storageDirectory(): string
    {
        return 'clara/' . $this->getKey();
    }

    /** Rutas absolutas que necesita cURL para el mTLS. */
    public function certificatePath(): string
    {
        return Storage::disk(self::DISK)->path($this->storageDirectory() . '/public_key.crt');
    }

    public function privateKeyPath(): string
    {
        return Storage::disk(self::DISK)->path($this->storageDirectory() . '/private_key.key');
    }

    /** Tiene todo lo necesario para conectarse: ID, secret, certificado y llave. */
    public function hasCredentials(): bool
    {
        $disk = Storage::disk(self::DISK);

        return filled($this->client_id)
            && filled($this->client_secret)
            && $disk->exists($this->storageDirectory() . '/public_key.crt')
            && $disk->exists($this->storageDirectory() . '/private_key.key');
    }

    /** Clave para comparar nombres de empresa: mayúsculas, sin acentos ni espacios de más. */
    public static function normalizeLabel(?string $value): string
    {
        $value = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $value)));

        return strtr($value, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
    }

    /** ¿Así aparece esta cuenta en la columna "Empresa" del Excel de Clara? */
    public function matchesExcelLabel(string $label): bool
    {
        $label = self::normalizeLabel($label);

        if (in_array($label, array_map([self::class, 'normalizeLabel'], $this->excel_aliases ?? []), true)) {
            return true;
        }

        // Sin equivalencia guardada: mismo nombre, o la primera palabra de la razón social ("PROPANE").
        $name = self::normalizeLabel($this->name);

        return $label === $name || $label === strtok($name, ' ');
    }

    /** Guarda $label como equivalencia del Excel (sin duplicar). */
    public function rememberExcelLabel(string $label): void
    {
        $aliases = $this->excel_aliases ?? [];
        $normalized = array_map([self::class, 'normalizeLabel'], $aliases);

        if (! in_array(self::normalizeLabel($label), $normalized, true)) {
            $aliases[] = trim($label);
            $this->update(['excel_aliases' => $aliases]);
        }
    }

    public function credentialsExpired(): bool
    {
        return $this->credentials_expire_at !== null && $this->credentials_expire_at->isPast();
    }

    public function credentialsExpireSoon(): bool
    {
        return $this->credentials_expire_at !== null
            && ! $this->credentialsExpired()
            && $this->credentials_expire_at->lte(now()->addDays(self::EXPIRY_WARNING_DAYS));
    }
}
