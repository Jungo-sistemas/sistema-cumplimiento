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
 * HasCascadeo en User. Es la sección "Cascadeo" del módulo Objetivos de productivo (App\Support\ModuleRegistry).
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
            sections: function (User $user, \Closure $item) {
                $rights  = $this->app->make(Services\CaptureRights::class);
                $pending = $rights->isValidator($user) ? $rights->pendingFor($user)->count() : null;
                // Quien ve la vista de grupo entra por ahí; "Boleta" lo lleva directo a la de MDI
                $group = $user->seesCascadeoGroup();
                $root  = $group ? $user->cascadeoRootNodes()->first() : null;

                return [[
                    'title' => 'Cascadeo',
                    'items' => array_values(array_filter([
                        $group
                            ? $item(config('cascadeo.grupo.nombre'), 'cascadeo.grupo', 'building', request()->routeIs('cascadeo.grupo'))
                            : null,
                        $group && ! $root
                            ? null
                            : $item('Boleta', $root ? ['cascadeo.show', $root] : 'cascadeo.index', 'chart', request()->routeIs('cascadeo.index', 'cascadeo.show')),
                        $item('Resumen', 'cascadeo.summary', 'layers', request()->routeIs('cascadeo.summary')),
                        $user->canManageCascadeo()
                            ? $item('Captura de KPIs', 'cascadeo.capture.index', 'clipboard', request()->routeIs('cascadeo.capture.*'))
                            : null,
                        $user->canManageCascadeo()
                            ? $item('Cargas', 'cascadeo.imports.index', 'clock', request()->routeIs('cascadeo.imports.*'))
                            : null,
                        // Quien captura reales sin ser admin (gerente de zona, RH…): queda por validar
                        ! $user->canManageCascadeo() && $rights->capturable($user)->isNotEmpty()
                            ? $item('Mis capturas', 'cascadeo.submissions.index', 'clipboard', request()->routeIs('cascadeo.submissions.*'))
                            : null,
                        $pending !== null
                            ? $item('Por validar', 'cascadeo.validations.index', 'check', request()->routeIs('cascadeo.validations.*'), $pending > 0 ? ['badge' => $pending] : [])
                            : null,
                    ])),
                ]];
            },
            allows: fn (User $user) => $user->canAccessCascadeo(),
            exclusive: fn (User $user) => $user->isKpi(),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\Commands\CascadeoAcceso::class,
                Console\Commands\CascadeoCaptura::class,
                Console\Commands\CascadeoCubo::class,
                Console\Commands\CascadeoExportarDatos::class,
                Console\Commands\CascadeoFinanzas::class,
                Console\Commands\CascadeoImportarDatos::class,
                Console\Commands\CascadeoImport::class,
                Console\Commands\CascadeoKpiDetalle::class,
                Console\Commands\CascadeoMetasContado::class,
                Console\Commands\CascadeoMetasCredito::class,
                Console\Commands\CascadeoMetasMesAnterior::class,
                Console\Commands\CascadeoMetasNuevos::class,
                Console\Commands\CascadeoObjetivosGrupo::class,
                Console\Commands\CascadeoKpisGrupo::class,
                Console\Commands\CascadeoOrganigrama::class,
                Console\Commands\CascadeoPermisos::class,
                Console\Commands\CascadeoLigar::class,
                Console\Commands\CascadeoCierre::class,
                Console\Commands\CascadeoPlan::class,
                Console\Commands\CascadeoPlantillaCaptura::class,
                Console\Commands\CascadeoTemplate::class,
                Console\Commands\CascadeoUtilidadSupervisores::class,
                Console\Commands\CascadeoUsuarios::class,
            ]);
        }
    }
}
