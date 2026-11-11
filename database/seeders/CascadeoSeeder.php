<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Prepara el módulo "Cascadeo de objetivos" (piloto MDI): rol kpi y catálogo de KPIs. No crea
 * puestos en job_positions: el nivel de cada persona lo da su nodo (cascadeo_user_nodes), y así
 * los puestos de productivo quedan intactos. No se llama desde DatabaseSeeder a propósito:
 * mientras sea piloto se corre a mano, y solo donde CASCADEO_COMPANY_IDS esté configurado.
 *
 *   php artisan db:seed --class=CascadeoSeeder
 *
 * Es idempotente: se puede volver a correr para actualizar el catálogo.
 */
class CascadeoSeeder extends Seeder
{
    public function run(): void
    {
        // Usuarios que solo consultan el Cascadeo (dirección, gerentes y supervisores). No ven
        // Energético, Documentos ni Procesos (ver RestrictKpiRole).
        Role::updateOrCreate(['slug' => 'kpi'], ['name' => 'Cascadeo de objetivos']);

        $this->call([
            CascadeoKpiCatalogSeeder::class,
        ]);
    }
}
