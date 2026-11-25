<?php

namespace App\Cascadeo;

use App\Models\User;
use App\Support\ModuleRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo "Cascadeo de objetivos" (piloto MDI). Todo lo del módulo vive en app/Cascadeo y sus
 * tablas llevan el prefijo cascadeo_. Con CASCADEO_ENABLED apagado no se registran sus rutas,
 * migraciones ni comandos, y el resto del sistema funciona igual.
 *
 * Lo que queda fuera de esta carpeta: config/cascadeo.php, las vistas (resources/views/cascadeo,
 * para que Tailwind las vea; su menú lateral son datos que pinta el layout), los seeders Cascadeo* y el trait
 * HasCascadeo en User. En el selector de arriba aparece como módulo propio (App\Support\ModuleRegistry).
 */
class CascadeoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! config('cascadeo.enabled')) {
            return;
        }

        $this->loadRoutesFrom(__DIR__ . '/routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/database/migrations');

        // Sección "Cascadeo" del módulo Objetivos de productivo (App\Support\PortalModules): sustituye
        // a su "Próximamente". Quién entra lo decide canAccessCascadeo() (los controladores la
        // aplican) más tener Objetivos asignado; el rol kpi solo ve Objetivos.
        $this->app->make(ModuleRegistry::class)->register(
            key: 'cascadeo',
            label: 'Cascadeo',
            portal: 'objetivos',
            route: 'cascadeo.index',
            routes: ['cascadeo.*'],
            sections: fn (User $user, \Closure $item) => [[
                'title' => 'Cascadeo',
                'items' => array_values(array_filter([
                    $item('Boleta', 'cascadeo.index', 'chart', request()->routeIs('cascadeo.*') && ! request()->routeIs('cascadeo.capture.*', 'cascadeo.summary')),
                    $item('Resumen', 'cascadeo.summary', 'layers', request()->routeIs('cascadeo.summary')),
                    $user->canManageCascadeo()
                        ? $item('Captura de objetivos', 'cascadeo.capture.index', 'clipboard', request()->routeIs('cascadeo.capture.*'))
                        : null,
                ])),
            ]],
            allows: fn (User $user) => $user->canAccessCascadeo(),
            exclusive: fn (User $user) => $user->isKpi(),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\Commands\CascadeoCaptura::class,
                Console\Commands\CascadeoCubo::class,
                Console\Commands\CascadeoFinanzas::class,
                Console\Commands\CascadeoImport::class,
                Console\Commands\CascadeoKpiDetalle::class,
                Console\Commands\CascadeoMetasContado::class,
                Console\Commands\CascadeoMetasCredito::class,
                Console\Commands\CascadeoMetasNuevos::class,
                Console\Commands\CascadeoOrganigrama::class,
                Console\Commands\CascadeoPlan::class,
                Console\Commands\CascadeoPlantillaCaptura::class,
                Console\Commands\CascadeoTemplate::class,
                Console\Commands\CascadeoUtilidadSupervisores::class,
                Console\Commands\CascadeoUsuarios::class,
            ]);
        }
    }
}
