<?php

namespace App\Services;

/**
 * Lee los puntos de un procedimiento heredado (REG-) a partir del texto de su documento: una cadena
 * por página, como la entrega smalot/pdfparser. Estos documentos no traen "Paso N." con Responsable,
 * sino una sección "I. Actividades:" con temas y puntos numerados:
 *
 *     a) Compulsa                           <- tema
 *     1.El Jefe Administrativo propondrá…   <- punto: un criterio del checklist
 *     1.1Este correo deberá enviarse…       <- subpunto: va dentro de su punto, en "como"
 *     b) Depuración de saldos menores       <- otro tema: los puntos vuelven a empezar en 1
 *
 * Cada punto es un paso con número "a.1" (tema y punto) y "parte_de" = su tema ("a) Compulsa").
 * Si el punto es solo un título ("1.Manifestación de Impacto Ambiental") y trae subpuntos, cada
 * subpunto es un paso ("a.1.1") y el título va en "parte_de". "ncm" marca los puntos que el
 * documento señala con NCM, en el punto o en su tema.
 *
 * La sección termina en el primer "Anexo N:". Regresa lo mismo que ProcedureActivityReader::steps.
 */
class LegacyProcedureReader
{
    /** Encabezado de la sección: "I. Actividades:" (a veces sin espacio o sin dos puntos). */
    private const SECTION = '/^I\s*\.\s*Actividades\s*:?$/iu';

    /** Tema: "a)Compulsa" o "a) Compulsa". */
    private const TOPIC = '/^([a-z])\)\s*(\S.*)$/u';

    /** Punto: "1.El Jefe…" o "1. El Jefe…" (empieza con mayúscula o comillas). */
    private const POINT = '/^(\d{1,2})\.\s*(?=[\p{Lu}“"¿¡])(.*)$/u';

    /** Subpunto: "1.1Para dar…", "1.1 Para dar…" o "1.1. Para dar…". */
    private const SUB_POINT = '/^(\d{1,2})\.(\d{1,2})\.?\s*(?=[\p{Lu}“"¿¡])(.*)$/u';

    /** Fin de la sección: el primer anexo ("Anexo 1: “Método de selección”"). */
    private const END = '/^Anexo\s+\d+\s*:/iu';

    /** Encabezado de otra sección del documento: "II.Tópicos:", "III.Indicadores:", "V. Glosario". */
    private const OTHER_SECTION = '/^(II|III|IV|V|VI|VII|VIII|IX|X)\s*\.\s*\p{Lu}/u';

    /** La marca "NCM" que el documento pone al final de un punto o del título de su tema. */
    private const NCM = '/\bNCM\b/u';

    /**
     * @param  string[]  $pages
     * @return array<int, array> los pasos, como ProcedureActivityReader::steps, más "ncm" (bool)
     */
    public static function steps(array $pages): array
    {
        $lines = self::sectionLines(ProcedureActivityReader::cleanLines($pages));

        $points = []; // ['tema' => [...], 'numero' => '1', 'texto' => '…', 'subpuntos' => [['numero' => '1.1', 'texto' => '…']]]
        $topic = null; // ['letra' => 'a', 'titulo' => 'a) Compulsa', 'ncm' => bool]
        $current = null; // el punto en curso (índice en $points)
        $titleOpen = false; // el renglón anterior fue el título del tema: el siguiente puede ser su segunda parte

        foreach ($lines as $i => $line) {
            if (self::isNoise($line)) {
                continue;
            }

            // Tema: una letra posterior a la del tema en curso y un renglón que parece título, no un inciso
            // de un punto. Puede saltarse una letra: un tema sin puntos (solo una lista a), b)…) no se reconoce.
            if (preg_match(self::TOPIC, $line, $m) && $m[1] > ($topic['letra'] ?? '') && self::isTopicAt($lines, $i)) {
                $topic = ['letra' => $m[1], 'titulo' => $m[1] . ') ' . trim($m[2]), 'ncm' => preg_match(self::NCM, $m[2]) === 1];
                $current = null;
                $titleOpen = true;

                continue;
            }
            if (! $topic) {
                continue;
            }

            // Título del tema en dos renglones ("…a clientes" / "externos."): el segundo es corto, a
            // diferencia del párrafo de introducción que algunos temas traen antes de su punto 1.
            if ($titleOpen && mb_strlen($line) <= 40 && ! preg_match(self::POINT, $line)) {
                $topic['titulo'] .= ' ' . $line;
                $topic['ncm'] = $topic['ncm'] || preg_match(self::NCM, $line) === 1;
                $titleOpen = false;

                continue;
            }
            $titleOpen = false;

            // Subpunto del punto en curso, con el número que sigue ("1.1", "1.2"…).
            if ($current !== null && preg_match(self::SUB_POINT, $line, $m) && $m[1] === $points[$current]['numero']
                && (int) $m[2] === count($points[$current]['subpuntos']) + 1) {
                $points[$current]['subpuntos'][] = ['numero' => "{$m[1]}.{$m[2]}", 'texto' => trim($m[3])];

                continue;
            }

            // Punto del tema, con el número que sigue (1, 2, 3…). Así un renglón cortado que empieza
            // con un número ("2.5 millones…") no se toma por un punto nuevo.
            $next = $current === null ? 1 : (int) $points[$current]['numero'] + 1;
            if (preg_match(self::POINT, $line, $m) && (int) $m[1] === $next) {
                $points[] = ['tema' => $topic, 'numero' => $m[1], 'texto' => trim($m[2]), 'subpuntos' => []];
                $current = count($points) - 1;

                continue;
            }

            // Continuación del último subpunto o del punto. El texto del tema antes de su primer punto se omite.
            if ($current === null) {
                continue;
            }
            if ($last = count($points[$current]['subpuntos'])) {
                $points[$current]['subpuntos'][$last - 1]['texto'] = self::join($points[$current]['subpuntos'][$last - 1]['texto'], $line);
            } else {
                $points[$current]['texto'] = self::join($points[$current]['texto'], $line);
            }
        }

        return self::toSteps($points);
    }

    /**
     * Los renglones de la sección de actividades: desde su tema "a)" hasta el primer anexo u otra
     * sección ("II.Indicadores:"). El tema se busca por su punto "1." y no por el encabezado
     * "I. Actividades:", porque a veces el PDF pone el encabezado después del tema a).
     * Un "Anexo 2: …" solo cierra la sección si el renglón anterior terminó su frase: si no, es un
     * punto que cita el anexo y el PDF lo cortó justo ahí ("… lo registrará en el" / "Anexo 2: …").
     *
     * @param  string[]  $lines
     * @return string[]
     */
    private static function sectionLines(array $lines): array
    {
        foreach ($lines as $i => $line) {
            if (preg_match('/^a\)/u', $line) && self::isTopicAt($lines, $i)) {
                $section = [];
                $previous = ''; // el último renglón de texto (sin números de página ni pies)
                foreach (array_slice($lines, $i) as $rest) {
                    if (preg_match(self::OTHER_SECTION, $rest)
                        || (preg_match(self::END, $rest) && preg_match('/([.)”"]|NCM)$/u', $previous))) {
                        break;
                    }
                    if (! preg_match(self::SECTION, $rest)) {
                        $section[] = $rest;
                    }
                    if (! self::isNoise($rest)) {
                        $previous = $rest;
                    }
                }

                return $section;
            }
        }

        return [];
    }

    /**
     * El renglón $i es un tema: un título corto (no termina en punto ni trae "Etiqueta: texto") cuyo
     * primer punto es el "1.", antes de otro renglón con letra o de otra sección. Así no abren tema los
     * incisos de un punto ("a)Egresos: El Contador deberá…", "f)Catálogo de conceptos.", una lista
     * "g)CRE", "h)…") ni la lista de Tópicos con un solo tema ("a)Compulsas" / "IV.Anexos:" / "1.Método…").
     */
    private static function isTopicAt(array $lines, int $i): bool
    {
        if (! preg_match(self::TOPIC, $lines[$i], $m)) {
            return false;
        }
        $title = trim($m[2]);
        if (mb_strlen($title) > 120 || preg_match('/[.;]$/u', $title) || preg_match('/:\s*\S/u', $title)) {
            return false;
        }

        // Entre el tema y su punto "1." puede haber un párrafo de introducción.
        foreach (array_slice($lines, $i + 1, 8) as $next) {
            if (preg_match(self::POINT, $next, $p)) {
                return $p[1] === '1';
            }
            if (preg_match(self::TOPIC, $next) || preg_match(self::OTHER_SECTION, $next)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Renglones que el PDF mete entre los puntos y no son del texto: números sueltos (página o
     * ponderación: "10") y el nombre del documento en mayúsculas al pie ("CIERRE CONTABLE"). Un renglón
     * en mayúsculas que termina en puntuación o trae NCM es texto de un punto ("ASEA, SEMARNAT. NCM").
     */
    private static function isNoise(string $line): bool
    {
        if (preg_match('/^\d{1,3}$/u', $line)) {
            return true;
        }

        return ! preg_match('/\p{Ll}/u', $line) && preg_match_all('/\p{Lu}{2,}/u', $line) >= 2
            && ! preg_match('/^(\d|[a-z]\))/u', $line)
            && ! preg_match('/[.,;:)]$/u', $line) && ! preg_match(self::NCM, $line);
    }

    /** Los puntos leídos, como pasos del checklist. */
    private static function toSteps(array $points): array
    {
        $steps = [];
        foreach ($points as $point) {
            $letra = $point['tema']['letra'];
            $ncm = $point['tema']['ncm'] || preg_match(self::NCM, $point['texto']) === 1;

            // Punto que solo es título ("1.Manifestación de Impacto Ambiental"): cada subpunto es un paso.
            if ($point['subpuntos'] && self::isTitleOnly($point['texto'])) {
                foreach ($point['subpuntos'] as $sub) {
                    $steps[] = self::step("{$letra}.{$sub['numero']}", $sub['texto'], [],
                        "{$point['tema']['titulo']} · {$point['numero']}. {$point['texto']}", $ncm || preg_match(self::NCM, $sub['texto']) === 1);
                }

                continue;
            }

            // El NCM al final del bloque queda en el último subpunto: también marca al punto.
            $como = array_map(fn ($sub) => "{$sub['numero']} {$sub['texto']}", $point['subpuntos']);
            $ncm = $ncm || preg_match(self::NCM, implode(' ', $como)) === 1;
            $steps[] = self::step("{$letra}.{$point['numero']}", $point['texto'], $como, $point['tema']['titulo'], $ncm);
        }

        return $steps;
    }

    private static function step(string $numero, string $titulo, array $como, string $parteDe, bool $ncm): array
    {
        return ['numero' => $numero, 'titulo' => $titulo, 'responsable' => '', 'quien' => '', 'que' => '',
            'como' => $como, 'cuando' => '', 'donde' => '', 'evidencia' => '', 'otros' => [], 'encabezado' => [],
            'parte_de' => $parteDe, 'ncm' => $ncm];
    }

    /** Un punto que solo es título: corto y sin punto final ("Manifestación de Impacto Ambiental"). */
    private static function isTitleOnly(string $text): bool
    {
        return mb_strlen($text) <= 100 && ! preg_match('/[.:;]$/u', $text);
    }

    /** Une un renglón al párrafo anterior (sin espacio si venía cortado con guion: "F-" + "ALC-005"). */
    private static function join(string $previous, string $line): string
    {
        return preg_match('/[\p{L}\d]-$/u', $previous) ? $previous . $line : $previous . ' ' . $line;
    }
}
