<?php

namespace App\Console\Commands;

use App\Models\ChecklistSelection;
use App\Models\Group;
use App\Models\Regulation;
use App\Services\AuditChecklistService;
use App\Services\ChecklistCriteriaSelector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deja elegidos de una vez los criterios de los procedimientos con más de 50 puntos, para que ningún
 * auditor espere a la IA al abrir el checklist. Con --simular solo lista cuáles pasan de 50 y si ya
 * tienen elección guardada (no llama a la IA).
 *
 *   php artisan audits:pick-criteria --simular
 *   php artisan audits:pick-criteria
 *   php artisan audits:pick-criteria REG-SAV-090 REG-SAV-064
 *
 * Leer un Word sin vista previa la crea (<archivo>.preview.pdf), igual que "Ver procedimiento".
 */
class PickChecklistCriteria extends Command
{
    protected $signature = 'audits:pick-criteria
        {codigos?* : solo estos procedimientos (por omisión, todos los REG- del grupo)}
        {--grupo=VIGIA : nombre del grupo}
        {--simular : solo listar, sin llamar a la IA}';

    protected $description = 'La IA elige los 50 criterios más importantes de los procedimientos con más de 50 (una vez por versión)';

    public function handle(AuditChecklistService $checklist, ChecklistCriteriaSelector $selector): int
    {
        $group = Group::where('name', $this->option('grupo'))->first();
        if (! $group) {
            $this->error("No existe el grupo {$this->option('grupo')}.");

            return self::FAILURE;
        }

        $codes = array_map(fn ($code) => mb_strtoupper(trim($code)), $this->argument('codigos'));
        $regulations = Regulation::withoutGlobalScope('restricted')
            ->with('currentVersion')
            ->where('group_id', $group->id)
            ->where('is_active', true)
            ->where('is_annex', false)
            ->whereNull('obsoleted_at')
            ->when($codes,
                fn ($query) => $query->whereIn(DB::raw('UPPER(TRIM(code))'), $codes),
                fn ($query) => $query->whereRaw('UPPER(TRIM(code)) LIKE ?', ['REG-%']))
            ->orderBy('code')
            ->get();

        $long = 0;
        foreach ($regulations as $regulation) {
            $version = $regulation->currentVersion;
            if (! $version) {
                continue;
            }

            $steps = $checklist->stepsOf($version);
            if (count($steps) <= ChecklistCriteriaSelector::MAX) {
                continue;
            }
            $long++;

            $saved = fn () => ChecklistSelection::where('regulation_version_id', $version->id)
                ->where('steps_hash', ChecklistCriteriaSelector::hash($steps))->exists();
            if ($saved()) {
                $this->line("{$regulation->code}: " . count($steps) . ' criterios, ya tiene elección guardada.');

                continue;
            }
            if ($this->option('simular')) {
                $this->line("{$regulation->code}: " . count($steps) . ' criterios, falta elegir.');

                continue;
            }

            $kept = count($selector->select($version, $steps));
            $this->line("{$regulation->code}: " . count($steps) . " → {$kept} criterios, "
                . ($saved() ? 'elegidos por la IA y guardados.' : 'la IA falló (revisa el log); se vuelve a intentar en la siguiente corrida.'));
        }

        $this->info("{$regulations->count()} procedimientos revisados, {$long} con más de " . ChecklistCriteriaSelector::MAX . ' criterios.');

        return self::SUCCESS;
    }
}
