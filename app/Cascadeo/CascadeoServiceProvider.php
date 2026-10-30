<?php

namespace App\Cascadeo;

use App\Http\Middleware\EnsureModuleAccess;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo "Cascadeo de objetivos" (piloto MDI). Todo lo del módulo vive en app/Cascadeo y sus
 * tablas llevan el prefijo cascadeo_. Con CASCADEO_ENABLED apagado no se registran sus rutas,
 * migraciones ni comandos, y el resto del sistema funciona igual.
 *
 * Lo que queda fuera de esta carpeta: config/cascadeo.php, las vistas (resources/views/cascadeo,
 * para que Tailwind las vea), los seeders Cascadeo* y el trait HasCascadeo en User.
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

        // Para usuarios sin rol admin, el Cascadeo cuenta como parte del módulo Cumplimiento.
        EnsureModuleAccess::registerRoutes('cumplimiento', ['cascadeo.*']);

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\Commands\CascadeoCaptura::class,
                Console\Commands\CascadeoCubo::class,
                Console\Commands\CascadeoFinanzas::class,
                Console\Commands\CascadeoImport::class,
                Console\Commands\CascadeoKpiDetalle::class,
                Console\Commands\CascadeoMetasContado::class,
                Console\Commands\CascadeoMetasCredito::class,
                Console\Commands\CascadeoOrganigrama::class,
                Console\Commands\CascadeoTemplate::class,
            ]);
        }
    }
}
