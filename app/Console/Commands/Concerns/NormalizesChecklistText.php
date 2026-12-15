<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Str;

/**
 * Limpia los textos de un checklist con las reglas de TransporteRequirementTemplateSeeder, más dos
 * arreglos (dic 2026): no se recortan años ni siglas que forman parte de un código
 * (NOM-016-CRE-2016, LP/26139/ALM/2024), y una sigla de autoridad cuenta solo como palabra
 * completa ("acreditado" no es CRE).
 */
trait NormalizesChecklistText
{
    /** Nombre del documento: sin "+ acuse…", sin años ni CRE/CNE sueltos y sin espacios de más. */
    private function normalizeRequirementName(string $name): string
    {
        $name = str_replace([
            "\xC2\xA0",
            ' + hoja de ayuda + acuse de cumplimiento autoridad',
            '+ hoja de ayuda + acuse de cumplimiento autoridad',
            ' + acuse de cumplimiento autoridad',
            '+ acuse de cumplimiento autoridad',
        ], [' ', '', '', '', ''], $name);

        // Un año o una sigla pegados a "-" o "/" son parte de un código y se quedan. Una sigla
        // en una lista con " / " también se queda ("Permisos CNE / SENER / SICT").
        if (! preg_match('/^NOM[\s-]/iu', trim($name))) {
            $name = preg_replace([
                '~(?<![\w/-])(19|20)\d{2}(?![\w/-])~u',
                '~(?<![\w/-])OPE/C[RN]E(?![\w/-])~u',
                '~(?<![\w/-])(?<!/\s)C[RN]E(?![\w/-])(?!\s/)~u',
            ], '', $name);
        }

        return Str::squish($name);
    }

    /** Autoridad: las conocidas como siglas (SICT, CNE…); las demás, en mayúsculas. */
    private function normalizeRegulatoryEntity(?string $value): ?string
    {
        $value = Str::squish((string) $value);

        if ($value === '') {
            return null;
        }

        $normalized = Str::of($value)->lower()->ascii()->value();

        // Etiquetas del encabezado del formato de Transporte, no autoridades.
        if (in_array($normalized, ['numero de permiso', 'domicilio cre cne', 'marca del petrolifero', 'tipo de petrolifero glp', 'tipo de petrolifero/glp'], true)) {
            return null;
        }

        $word = fn (string $acronym) => (bool) preg_match('/\b' . $acronym . '\b/', $normalized);

        return match (true) {
            str_contains($normalized, 'secretaria de energia') => 'SENER',
            str_contains($normalized, 'comision nacional de energia'), $word('cne') => 'CNE',
            $word('cre') => 'CRE',
            $word('sat'), str_contains($normalized, 'servicio de administracion tributaria') => 'SAT',
            $word('stps') => 'STPS',
            $word('salud') => 'SALUD',
            $word('sict'), str_contains($normalized, 'infraestructura comunicaciones y transportes') => 'SICT',
            $word('cofepris') => 'COFEPRIS',
            $word('asea') => 'ASEA',
            $word('semarnat') => 'SEMARNAT',
            str_contains($normalized, 'proteccion civil') => 'PROTECCION CIVIL',
            default => mb_strtoupper($value),
        };
    }

    /** "Nivel de riesgo" del checklist a alta|media|baja; null si viene vacío o no se entiende. */
    private function normalizePriority(?string $value): ?string
    {
        $normalized = Str::of((string) $value)->lower()->ascii()->trim()->value();

        return match (true) {
            str_starts_with($normalized, 'alt') => 'alta',
            str_starts_with($normalized, 'med') => 'media',
            str_starts_with($normalized, 'baj') => 'baja',
            default => null,
        };
    }

    /** Área responsable en mayúsculas, sin acentos ni espacios de más; Jurídico = LEGAL. */
    private function normalizeResponsibleArea(?string $value): ?string
    {
        $normalized = Str::of((string) $value)->upper()->ascii()->squish()->value();

        return match ($normalized) {
            '' => null,
            'JURIDICO', 'JURIDICA' => 'LEGAL',
            default => $normalized,
        };
    }
}
