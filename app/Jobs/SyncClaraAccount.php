<?php

namespace App\Jobs;

use App\Models\ClaraAccount;
use App\Services\Clara\ClaraSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Actualiza una cuenta de Clara en segundo plano (cuando el tablero pide "Todas" y serían
 * demasiadas para esperar en la misma página). Un solo intento: reintentar gastaría llamadas, y
 * la siguiente consulta del día siguiente la vuelve a intentar. Único por cuenta.
 */
class SyncClaraAccount implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(
        public readonly int $accountId,
        public readonly ?int $triggeredBy = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(ClaraSyncService $sync): void
    {
        $account = ClaraAccount::find($this->accountId);

        if ($account) {
            $sync->sync($account, $this->triggeredBy);
        }
    }
}
