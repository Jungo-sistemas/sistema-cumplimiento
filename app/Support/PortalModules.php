<?php

namespace App\Support;

use App\Models\User;

/**
 * Módulos del portal Jungo Cumple (nov 2026), en el orden del selector del encabezado:
 *
 *   Cumplimiento Fiscal      Documentos generales, Expediente Fiscal y Legal y Agente InfoSAT/MP12
 *   Cumplimiento Regulatorio Tablero, activos y actividades, marcas y terrenos
 *   Objetivos                Planeación estratégica, cascadeo y Hoshin
 *   Procesos y Auditorías    igual que antes
 *   Flujos                   Inversiones (Anexos 8) y compras
 *     └ Tarjeta Clara        sub-módulo de Flujos con su propia casilla (dic 2026): sin ella no se
 *                            ve Tarjeta Clara; con solo ella, Flujos muestra únicamente Tarjeta Clara
 *   Cursos
 *
 * En el alta de usuarios se marca cada módulo (users.portal_modules + module_access, ver
 * fromSelection()). Auditorías (Mi espacio) le queda a todos con la licencia de Procesos.
 */
class PortalModules
{
    public const LABELS = [
        'fiscal'      => 'Cumplimiento Fiscal',
        'regulatorio' => 'Cumplimiento Regulatorio',
        'objetivos'   => 'Objetivos',
        'procesos'    => 'Procesos y Auditorías',
        'flujos'      => 'Flujos',
        'tarjeta-clara' => 'Tarjeta Clara',
        'cursos'      => 'Cursos',
    ];

    /**
     * Sub-módulos: tienen su casilla en "Módulos visibles", pero no salen aparte en el selector del
     * encabezado; se muestran dentro de su módulo padre.
     */
    public const SUBMODULES = [
        'tarjeta-clara' => 'flujos',
    ];

    /** Módulo del selector al que pertenece $module (el mismo si no es sub-módulo). */
    public static function parent(?string $module): ?string
    {
        return $module === null ? null : (self::SUBMODULES[$module] ?? $module);
    }

    /** Módulos que salen en el selector del encabezado (sin los sub-módulos). */
    public static function selectorLabels(): array
    {
        return array_diff_key(self::LABELS, self::SUBMODULES);
    }

    /** Secciones que aún no existen: salen en el menú y abren una página de "Próximamente". */
    public const COMING_SOON = [
        'expediente-fiscal'      => ['module' => 'fiscal',      'label' => 'Expediente Fiscal y Legal',          'icon' => 'folder'],
        'mcp-infosat'            => ['module' => 'fiscal',      'label' => 'Agente InfoSAT y MP12',              'icon' => 'chip'],
        'marcas'                 => ['module' => 'regulatorio', 'label' => 'Marcas',                             'icon' => 'tag'],
        'terrenos'               => ['module' => 'regulatorio', 'label' => 'Terrenos',                           'icon' => 'map'],
        'planeacion-estrategica' => ['module' => 'objetivos',   'label' => 'Planeación Estratégica',             'icon' => 'trend'],
        'cascadeo'               => ['module' => 'objetivos',   'label' => 'Cascadeo',                           'icon' => 'layers'],
        'hoshin'                 => ['module' => 'objetivos',   'label' => 'Hoshin',                             'icon' => 'flag'],
        'compras'                => ['module' => 'flujos',      'label' => 'Compras',                            'icon' => 'cart'],
        'tarjeta-clara'          => ['module' => 'tarjeta-clara', 'label' => 'Administración de Gastos de Tarjeta Clara', 'icon' => 'card'],
        'cursos'                 => ['module' => 'cursos',      'label' => 'Cursos',                             'icon' => 'academic'],
    ];

    /** Página de inicio de cada módulo (nombre de ruta y parámetros). */
    public static function home(string $module): array
    {
        return match ($module) {
            'fiscal'      => ['documents.index', []],
            'regulatorio' => ['dashboard', []],
            'objetivos'   => ['coming-soon', ['section' => 'planeacion-estrategica']],
            'procesos'    => ['gestion.home', []],
            'flujos'      => ['investment-requests.index', []],
            'tarjeta-clara' => ['coming-soon', ['section' => 'tarjeta-clara']],
            'cursos'      => ['coming-soon', ['section' => 'cursos']],
        };
    }

    /**
     * Con $user, quien entra a Flujos sin tener Flujos: con Tarjeta Clara, directo a Tarjeta Clara;
     * si no, el aprobador de Anexos 8 a sus aprobaciones.
     */
    public static function homeUrl(string $module, ?User $user = null): string
    {
        if ($module === 'flujos' && $user && ! $user->canEnterPortalModule('flujos')) {
            return $user->canEnterPortalModule('tarjeta-clara')
                ? route('coming-soon', ['section' => 'tarjeta-clara'])
                : route('investment-requests.my-approvals');
        }

        [$route, $params] = self::home($module);

        return route($route, $params);
    }

    /** Módulo al que pertenece la página actual; null en las que son de todos (Usuarios, Mi perfil…). */
    public static function forCurrentRoute(): ?string
    {
        $request = request();

        return match (true) {
            $request->routeIs('gestion.*', 'auditorias.*', 'processes.*', 'my-approvals.*', 'regulation-versions.*') => 'procesos',
            // documents.download / documents.destroy son documentos de tareas (Regulatorio).
            $request->routeIs('documents.download', 'documents.destroy') => 'regulatorio',
            $request->routeIs('documents.*') => 'fiscal',
            $request->routeIs('dashboard', 'assets.*', 'requirements.*', 'tasks.*') => 'regulatorio',
            $request->routeIs('investment-requests.*') => 'flujos',
            // Importar Excel, historial y buscar folio: van con el permiso de Tarjeta Clara.
            $request->routeIs('tarjeta-clara.*') => 'tarjeta-clara',
            $request->routeIs('coming-soon') => self::COMING_SOON[$request->route('section')]['module'] ?? null,
            default => null,
        };
    }

    /**
     * Puede ver el módulo en el selector. Procesos y Auditorías lo ven todos los que tienen la
     * licencia (sin acceso a Procesos, solo su Mi espacio con sus auditorías). Flujos además lo ve
     * quien aprueba Anexos 8 aunque no lo tenga asignado (solo con sus aprobaciones) y quien tiene
     * Tarjeta Clara (solo con Tarjeta Clara).
     */
    public static function canEnter(User $user, string $module, bool $isInvestmentApprover = false): bool
    {
        return match ($module) {
            'procesos' => $user->canUseProcesos(),
            'flujos'   => $user->canEnterPortalModule('flujos') || $user->canEnterPortalModule('tarjeta-clara') || $isInvestmentApprover,
            default    => $user->canEnterPortalModule($module),
        };
    }

    /** Los módulos que van con el área Cumplimiento (todos menos Procesos y Auditorías, con Tarjeta Clara). */
    public static function cumplimientoModules(): array
    {
        return array_values(array_diff(array_keys(self::LABELS), ['procesos']));
    }

    /**
     * Lo que se guarda de los módulos marcados en el alta/edición de usuarios:
     *   module_access  'all' | 'cumplimiento' | 'procesos' (el área, de la que dependen avisos y admins)
     *   portal_modules los de Cumplimiento elegidos; null = los cinco (o ninguno, si solo tiene Procesos)
     */
    public static function fromSelection(array $selected): array
    {
        $selected = array_values(array_intersect(array_keys(self::LABELS), $selected));
        $cumplimiento = array_values(array_intersect(self::cumplimientoModules(), $selected));
        $procesos = in_array('procesos', $selected, true);

        return [
            'module_access'  => match (true) {
                $procesos && $cumplimiento !== [] => 'all',
                $procesos                         => 'procesos',
                default                           => 'cumplimiento',
            },
            'portal_modules' => $cumplimiento === [] || count($cumplimiento) === count(self::cumplimientoModules()) ? null : $cumplimiento,
        ];
    }
}
