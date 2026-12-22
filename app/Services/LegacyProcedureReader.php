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
    /** Encabezado de la sección: "I. Actividades:", "Actividades :" o "1) Actividades:". */
    private const SECTION = '/^(?:(?:[IVX]+\s*\.\s*|\d\)\s*)(?i:Actividades)\s*:?|Actividades\s*:)$/u';

    /** Tema: "a)Compulsa", "a) Compulsa" o "A) Compulsa". */
    private const TOPIC = '/^([a-zA-Z])\)\s*(\S.*)$/u';

    /**
     * Punto: "1.El Jefe…", "1. El Jefe…", "1.- El Jefe…", "1) El Jefe…", "1 El Jefe…" o "1. 1. El Jefe…"
     * (Word repitió el número); empieza con mayúscula o comillas.
     */
    private const POINT = '/^(\d{1,2})(\.\s+\1\.|\.-|-\.|\.|\)|\s)\s*(?=[\p{Lu}“"¿¡])(.*)$/u';

    /** Subpunto: "1.1Para dar…", "1.1 Para dar…" o "1.1. Para dar…". */
    private const SUB_POINT = '/^(\d{1,2})\.(\d{1,2})\.?\s*(?=[\p{Lu}“"¿¡])(.*)$/u';

    /** Fin de la sección: el primer anexo ("Anexo 1: “Método de selección”", también "Anexo1:"). */
    private const END = '/^Anexo\s*\d+\s*:/iu';

    /** Un renglón de la lista de anexos, con o sin dos puntos: "Anexo 2: Alertas" o "Anexo 2  Evidencia…". */
    private const ANNEX = '/^Anexo\s*\d+\b/iu';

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

            // El PDF a veces pone el encabezado "I. Actividades:" después del tema a) o a media frase: se salta.
            if (preg_match(self::SECTION, $line)) {
                continue;
            }

            // Tema: una letra posterior a la del tema en curso y un renglón que parece título, no un inciso
            // de un punto. Puede saltarse una letra: un tema sin puntos (solo una lista a), b)…) no se reconoce.
            if (preg_match(self::TOPIC, $line, $m) && mb_strtolower($m[1]) > ($topic['letra'] ?? '')
                && ($start = self::topicAt($lines, $i, $topic['letra'] ?? ''))) {
                $topic = $start + ['titulo' => $m[1] . ') ' . trim($m[2]), 'ncm' => preg_match(self::NCM, $m[2]) === 1];
                $current = null;
                $titleOpen = true;

                continue;
            }
            if (! $topic) {
                continue;
            }

            // Título del tema en dos renglones ("…a clientes" / "externos."): el segundo es corto, a
            // diferencia del párrafo de introducción que algunos temas traen antes de su punto 1.
            if ($titleOpen && mb_strlen($line) <= 40 && ! self::point($line)) {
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

            // Punto del tema, con el número que sigue (1, 2, 3…) y el estilo de su primer punto ("1.", "1)"
            // o "1"). Así un renglón cortado que empieza con un número ("2.5 millones…") o un inciso "2)"
            // dentro de un punto no se toman por un punto nuevo.
            $next = $current === null ? $topic['primero'] : (int) $points[$current]['numero'] + 1;
            $point = self::point($line);
            if ($point && $point['numero'] === $next && $point['estilo'] === $topic['estilo']) {
                $points[] = ['tema' => $topic, 'numero' => (string) $point['numero'], 'texto' => $point['texto'], 'subpuntos' => []];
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
            if (preg_match('/^[aA]\)/u', $line) && self::topicAt($lines, $i)) {
                $section = [];
                $previous = ''; // el último renglón de texto (sin números de página ni pies)
                // Si el tema a) viene justo después de "I. Actividades:", el encabezado se queda: topicAt lo
                // vuelve a mirar en steps().
                $from = $i > 0 && preg_match(self::SECTION, $lines[$i - 1]) ? $i - 1 : $i;
                foreach (array_slice($lines, $from, null, true) as $k => $rest) {
                    // Dos renglones "Anexo N" seguidos son la lista de anexos (con o sin dos puntos), aunque el
                    // renglón anterior sea una firma.
                    $annexes = preg_match(self::ANNEX, $rest) && preg_match(self::ANNEX, $lines[$k + 1] ?? '');
                    if ($annexes
                        || (preg_match(self::OTHER_SECTION, $rest) && ! preg_match(self::SECTION, $rest))
                        || (preg_match(self::END, $rest) && preg_match('/([.)”"]|NCM)$/u', $previous))) {
                        break;
                    }
                    $section[] = $rest;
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
     * El renglón $i es un tema: un título corto (sin ";" ni "Etiqueta: texto") cuyo primer punto es el
     * "1.", antes de otro renglón con letra o de otra sección. Así no abren tema los incisos de un punto
     * ("a)Egresos: El Contador deberá…", una lista "g)CRE", "h)…") ni la lista de Tópicos con un solo
     * tema ("a)Compulsas" / "IV.Anexos:" / "1.Método…"). Un título con punto final ("a) Junta de
     * Apertura.") solo vale con la letra que sigue a $previous (la del tema en curso): un inciso
     * "f)Catálogo de conceptos." salta letras. Regresa la letra, el número de su primer punto y su estilo
     * (ver point()); null si no es tema.
     *
     * Dos casos más: el tema a) justo después de "I. Actividades:" puede empezar en otro número (Word
     * siguió la numeración de una lista anterior: "4."), y un tema sin puntos ("a) Diagrama de
     * actividades") vale si el renglón que sigue es el tema de la letra siguiente.
     */
    private static function topicAt(array $lines, int $i, string $previous = '', bool $emptyOk = true): ?array
    {
        if (! preg_match(self::TOPIC, $lines[$i], $m)) {
            return null;
        }
        $letra = mb_strtolower($m[1]);
        $title = trim(preg_replace('/\s*:?\s*\bNCM\b$/u', '', trim($m[2]))); // "Reclutamiento: NCM"
        $nextLetter = $previous === '' ? 'a' : chr(ord($previous) + 1);
        if (mb_strlen($title) > 120 || preg_match('/;$/u', $title) || preg_match('/:\s*\S/u', $title)
            || (preg_match('/\.$/u', $title) && $letra !== $nextLetter)) {
            return null;
        }

        // Entre el tema y su punto "1." puede haber un párrafo de introducción (hasta 8 renglones largos;
        // los cortos, como las cajas de un diagrama que LibreOffice saca como texto, no cuentan). Un
        // renglón con número sin punto ("1 Uniforme…") solo cuenta si es el "1" y si no le sigue un "1." o "1)".
        $bare = null;
        $long = 0;
        foreach (array_slice($lines, $i + 1, 60, true) as $j => $next) {
            if (mb_strlen($next) > 40 && ++$long > 8) {
                break;
            }
            if ($point = self::point($next)) {
                if ($point['estilo'] === ' ') {
                    $bare ??= $point['numero'] === 1 ? $point : null;

                    continue;
                }
                if ($bare && $point['numero'] !== 1) {
                    break;
                }
                $afterHeading = $letra === 'a' && $i > 0 && preg_match(self::SECTION, $lines[$i - 1]);

                return $point['numero'] === 1 || $afterHeading
                    ? ['letra' => $letra, 'primero' => $point['numero'], 'estilo' => $point['estilo']] : null;
            }
            if (preg_match(self::TOPIC, $next, $t) && ! $bare) {
                $empty = $emptyOk && mb_strtolower($t[1]) === chr(ord($letra) + 1) && self::topicAt($lines, $j, $letra, false);

                return $empty ? ['letra' => $letra, 'primero' => null, 'estilo' => null] : null;
            }
            if (preg_match(self::TOPIC, $next) || (preg_match(self::OTHER_SECTION, $next) && ! preg_match(self::SECTION, $next))) {
                break;
            }
        }

        return $bare ? ['letra' => $letra, 'primero' => 1, 'estilo' => ' '] : null;
    }

    /** Un renglón que abre un punto: su número, su estilo ("." también para "1.-", ")" o " ") y su texto. */
    private static function point(string $line): ?array
    {
        if (! preg_match(self::POINT, $line, $m)) {
            return null;
        }

        $estilo = trim($m[2]) === '' ? ' ' : ($m[2] === ')' ? ')' : '.');

        return ['numero' => (int) $m[1], 'estilo' => $estilo, 'texto' => trim($m[3])];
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
