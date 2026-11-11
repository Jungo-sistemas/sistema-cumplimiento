<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

/**
 * Módulos que se registran desde su propio service provider (p. ej. App\Cascadeo) para aparecer en
 * el selector de arriba con su menú lateral, sin que el layout ni EnsureModuleAccess los nombren.
 * El menú lo pinta el layout (layouts.partials.sidebar): el módulo solo entrega sus secciones.
 * Cumplimiento y Procesos siguen fijos en el layout.
 *
 * Un módulo registrado decide quién entra con su propia regla ($allows), no con users.module_access;
 * sus controladores la aplican. Con $exclusive, a los usuarios que la cumplan solo se les muestra
 * ese módulo (p. ej. el rol kpi, que solo usa el Cascadeo).
 */
final class ModuleRegistry
{
    /** @var array<string, array{label: string, route: string, routes: array<int, string>, sections: Closure, allows: Closure, exclusive: ?Closure}> */
    private array $modules = [];

    /**
     * @param string        $route     ruta de inicio del módulo (a donde lleva el selector)
     * @param array<int, string> $routes patrones de nombres de ruta que pertenecen al módulo
     * @param Closure(User, Closure): array $sections secciones del menú lateral en el formato del layout
     *        ([['title' => ..., 'items' => [...]]]); recibe al usuario y el armador de ligas $item del layout
     * @param Closure(User): bool $allows quién ve el módulo
     * @param Closure(User): bool|null $exclusive a quién se le muestra solo este módulo
     */
    public function register(string $key, string $label, string $route, array $routes, Closure $sections, Closure $allows, ?Closure $exclusive = null): void
    {
        $this->modules[$key] = compact('label', 'route', 'routes', 'sections', 'allows', 'exclusive');
    }

    /** @return array<string, array{label: string, route: string, routes: array<int, string>, sections: Closure, allows: Closure, exclusive: ?Closure}> */
    public function all(): array
    {
        return $this->modules;
    }

    /** Módulos registrados que el usuario puede ver. */
    public function visibleTo(?User $user): array
    {
        return $user ? array_filter($this->modules, fn ($m) => ($m['allows'])($user)) : [];
    }

    /** Módulo registrado al que pertenece la ruta de la petición, o null. */
    public function forRequest(Request $request): ?string
    {
        foreach ($this->modules as $key => $module) {
            if ($request->routeIs(...$module['routes'])) {
                return $key;
            }
        }

        return null;
    }

    /** Módulo al que el usuario está limitado (solo ve ese), o null. */
    public function exclusiveFor(?User $user): ?string
    {
        foreach ($this->modules as $key => $module) {
            if ($user && $module['exclusive'] && ($module['exclusive'])($user) && ($module['allows'])($user)) {
                return $key;
            }
        }

        return null;
    }
}
