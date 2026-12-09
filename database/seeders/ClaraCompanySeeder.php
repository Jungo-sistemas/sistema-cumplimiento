<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Group;
use Illuminate\Database\Seeder;

/**
 * Empresas que faltaban en el sistema para ligar sus cuentas de Tarjeta Clara (hoja "Empresas y
 * cuentas de Tarjeta Clara", 27-nov-2026).
 *
 * - Todas van en el grupo VIGIA: en la hoja se anotaron como "COMBUSTIBLES" o "INMUEBLES", que son
 *   unidades de negocio y no grupos del sistema.
 * - show_in_processes = false: son razones sociales para Clara y no deben aparecer de pronto en las
 *   pantallas de Procesos. Si después se ocupan ahí, se prende desde Superadmin.
 * - firstOrCreate por nombre: no duplica ni cambia una empresa que ya exista.
 *
 * Lo llama ClaraAccountSeeder antes de crear las cuentas.
 */
class ClaraCompanySeeder extends Seeder
{
    public const COMPANIES = [
        'DISTRIBUIDORA GVR',
        'GASOLINERA ÉBANO',
        'JOVIMI',
        'GASOLINERA SERVICIOS RAMÍREZ',
        'GASOLINERA SUPER SERVICIOS',
    ];

    public function run(): void
    {
        $vigia = Group::where('slug', 'vigia')->first();

        if (! $vigia) {
            $this->command->error('No existe el grupo VIGIA (slug "vigia"): no se crearon las empresas de Clara.');
            return;
        }

        foreach (self::COMPANIES as $name) {
            $company = Company::withoutGlobalScope('restricted')->firstOrCreate(
                ['name' => $name],
                [
                    'group_id'          => $vigia->id,
                    'show_in_processes' => false,
                    'is_restricted'     => false,
                    'otras'             => false,
                    'is_active'         => true,
                ],
            );

            $this->command->line(($company->wasRecentlyCreated ? '  + creada: ' : '  · ya existía: ') . $name);
        }
    }
}
