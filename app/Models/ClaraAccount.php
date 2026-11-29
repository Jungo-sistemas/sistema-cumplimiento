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
        'is_active',
        'project_name',
        'client_id',
        'client_secret',
        'credentials_expire_at',
        'last_synced_at',
        'last_sync_status',
        'last_sync_error',
        'sync_cursor',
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
            'client_secret'         => 'encrypted',
            'credentials_expire_at' => 'datetime',
            'last_synced_at'        => 'datetime',
            'sync_cursor'           => 'date',
        ];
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
