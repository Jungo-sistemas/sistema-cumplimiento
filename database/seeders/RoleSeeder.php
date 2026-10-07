<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::updateOrCreate(
            ['slug' => 'superadmin'],
            ['name' => 'Super Administrador']
        );

        Role::updateOrCreate(
            ['slug' => 'admin'],
            ['name' => 'Administrador']
        );

        Role::updateOrCreate(
            ['slug' => 'operative'],
            ['name' => 'Operativo']
        );

        Role::updateOrCreate(
            ['slug' => 'readonly'],
            ['name' => 'Solo Vista']
        );

        Role::updateOrCreate(
            ['slug' => 'auditor'],
            ['name' => 'Auditor']
        );

        // Usuarios que solo consultan el módulo "Cascadeo de objetivos" (dirección,
        // gerentes y supervisores de MDI). No ven Energético, Documentos ni Procesos.
        Role::updateOrCreate(
            ['slug' => 'kpi'],
            ['name' => 'Cascadeo de objetivos']
        );
    }
}
