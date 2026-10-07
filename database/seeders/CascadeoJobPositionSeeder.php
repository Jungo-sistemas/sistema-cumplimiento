<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\JobPosition;
use Illuminate\Database\Seeder;

/**
 * Crea los niveles del Cascadeo de objetivos (JobPosition::CASCADEO_POSITIONS) solo en los
 * grupos de las empresas habilitadas en config/cascadeo.php. Si no hay empresas configuradas
 * (CASCADEO_COMPANY_IDS vacío) no hace nada.
 */
class CascadeoJobPositionSeeder extends Seeder
{
    public function run(): void
    {
        $groupIds = Company::whereIn('id', config('cascadeo.company_ids', []))
            ->whereNotNull('group_id')
            ->pluck('group_id')
            ->unique();

        if ($groupIds->isEmpty()) {
            $this->command?->warn('CASCADEO_COMPANY_IDS vacío o sin empresas válidas: no se crearon puestos del Cascadeo.');
            return;
        }

        foreach ($groupIds as $groupId) {
            $order = 100;

            foreach (JobPosition::CASCADEO_POSITIONS as $slug => $name) {
                JobPosition::updateOrCreate(
                    ['group_id' => $groupId, 'slug' => $slug],
                    ['name' => $name, 'sort_order' => ++$order, 'is_active' => true]
                );
            }
        }
    }
}
