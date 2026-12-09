<?php

namespace App\Cascadeo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los usuarios con rol "kpi" (dirección, gerentes y supervisores del piloto de
 * Cascadeo de objetivos) solo pueden usar ese módulo y su perfil. Cualquier otra
 * ruta (Energético, Documentos, Procesos, tablero de Cumplimiento…) los regresa al
 * Cascadeo. Se aplica como lista blanca para que una pantalla nueva del sistema
 * quede cerrada para ellos por defecto, sin tener que acordarse de bloquearla.
 * También es lo que los manda al Cascadeo al iniciar sesión (el login los lleva al
 * tablero y de ahí se redirigen). Con el módulo apagado, isKpi() es falso y no hace nada.
 */
class RestrictKpiRole
{
    private const ALLOWED_ROUTES = [
        'cascadeo.*',
        'profile.*',
        'coming-soon', // los "Próximamente" de Objetivos (Planeación Estratégica, Hoshin) en su menú
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isKpi() || $request->routeIs(...self::ALLOWED_ROUTES)) {
            return $next($request);
        }

        return redirect()->route('cascadeo.index');
    }
}
