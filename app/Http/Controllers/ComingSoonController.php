<?php

namespace App\Http\Controllers;

use App\Support\PortalModules;

/** Secciones del menú que todavía no se construyen (Fase 1, Marcas, Compras, Cursos…). */
class ComingSoonController extends Controller
{
    /**
     * Secciones en construcción que ya tienen una vista previa navegable. Siguen en su URL de
     * /proximamente/{section} (y con su lugar en el menú) hasta que tengan ruta propia.
     */
    private const PREVIEWS = [
        'tarjeta-clara' => [TarjetaClaraController::class, 'index'],
    ];

    public function __invoke(string $section)
    {
        $page = PortalModules::COMING_SOON[$section] ?? abort(404);

        if (isset(self::PREVIEWS[$section])) {
            [$controller, $method] = self::PREVIEWS[$section];

            return app()->call([app($controller), $method]);
        }

        return view('coming-soon', [
            'section'     => $page,
            'moduleLabel' => PortalModules::LABELS[$page['module']],
        ]);
    }
}
