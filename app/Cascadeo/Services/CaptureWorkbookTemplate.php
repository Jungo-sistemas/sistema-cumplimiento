<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Models\OrgNode;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Excel de captura manual del Cascadeo (NPS, accidentes, incidentes, SLA, proyectos, fiscal…),
 * generado desde el sistema (13 nov 2026; antes, KPIs/captura/generar_captura.py). Lo lee
 * CaptureWorkbookImporter: cada hoja trae las columnas ocultas nodo_id, kpi y fila y una columna por
 * mes (Ene … Dic del año del archivo).
 *
 * Hojas, según el alcance:
 *   todo     Instrucciones, Dirección, una por región y una por zona
 *   región   Instrucciones, la región y sus zonas
 *   zona     Instrucciones y la zona
 *
 * La hoja de una zona trae arriba al gerente y abajo a sus supervisores: la suma de accidentes e
 * incidentes y el NPS ponderado son fórmulas dentro de la misma hoja. En región y dirección lo que
 * sale de las zonas no lleva fórmula (una descarga parcial no trae las otras zonas): lo calcula el
 * sistema al cargar. Viene prellenado con las metas y reales que ya están guardados.
 */
class CaptureWorkbookTemplate
{
    public const SCOPE_ALL    = 'todo';
    public const SCOPE_REGION = 'region';
    public const SCOPE_ZONE   = 'zona';

    private const MONTHS      = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
    private const FIRST_MONTH = 6;                       // F
    private const NOTE_COL    = self::FIRST_MONTH + 12;  // R
    private const KEY_COLS    = ['nodo_id' => self::NOTE_COL + 1, 'kpi' => self::NOTE_COL + 2, 'fila' => self::NOTE_COL + 3];
    private const HEADER_ROW  = 4;

    private const PURPLE = '270052', PURPLE_LIGHT = 'F4ECFA', INPUT = 'FFF7D6', GRAY = 'D9D9D9', CALC = '5A008A', MUTED = '6D6D6D';
    private const UNIT_LABEL    = ['unidades' => 'número', 'porcentaje' => '%', 'puntos' => 'puntos'];
    private const NUMBER_FORMAT = ['unidades' => '#,##0', 'porcentaje' => '0.0', 'puntos' => '0.0', 'encuestas' => '#,##0'];

    /** KPIs del catálogo que no van en el Excel (TIR de dirección se quitó el 8 nov 2026). */
    private const SIN_CAPTURA = [OrgNode::KIND_DIRECCION => ['tir']];
    private const ACUMULADO   = ['atq_nuevos', 'ec_nuevas'];

    private int $year;
    private Worksheet $ws;
    private int $row;
    /** @var array<string, int> "nodo|kpi|fila" => renglón de Excel en la hoja actual */
    private array $cells;
    /** @var array<int, array{0: int, 1: callable}> renglones calculados cuya fórmula se escribe al final de la hoja */
    private array $pending;
    /** @var array<int, array<int, bool>> nodo => mes => tenía la ratio */
    private array $heldMemo = [];

    public function __construct(private SupervisorLitrosTargets $holders) {}

    /**
     * @param  OrgNode|null  $node  la región o zona del alcance (null = todo)
     * @return array{spreadsheet: Spreadsheet, filename: string}
     */
    public function build(array $companyIds, int $year, string $scope = self::SCOPE_ALL, ?OrgNode $node = null): array
    {
        $this->year     = $year;
        $this->heldMemo = [];

        $all   = OrgNode::measured()->whereIn('company_id', $companyIds)->orderBy('id')->get();
        $zones = (match ($scope) {
            self::SCOPE_ZONE   => collect([$node]),
            self::SCOPE_REGION => $all->where('kind', OrgNode::KIND_ZONA)->where('parent_id', $node->id),
            default            => $all->where('kind', OrgNode::KIND_ZONA),
        })->sortBy(fn (OrgNode $zone) => [OrgNode::atEnd($zone), $zone->external_key])->values();   // Administración al final
        $regions = match ($scope) {
            self::SCOPE_ZONE   => collect(),
            self::SCOPE_REGION => collect([$node]),
            default            => $all->where('kind', OrgNode::KIND_REGION)->sortBy(fn (OrgNode $r) => [OrgNode::atEnd($r), $r->name])->values(),
        };

        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $this->instructions($book->getActiveSheet(), $scope, $node);

        if ($scope === self::SCOPE_ALL) {
            foreach ($all->where('kind', OrgNode::KIND_DIRECCION) as $direction) {
                $this->upperSheet($book, $direction, 'Dirección', 'Accidentes e incidentes salen de las zonas. ATQs y EC nuevas: el real es el total acumulado desde oct 2026.');
            }
        }
        foreach ($regions as $region) {
            $this->upperSheet($book, $region, $region->name,
                'Proyectos y SLA se capturan. NPS y accidentes e incidentes salen de sus zonas: los calcula el sistema al cargar.');
        }
        foreach ($zones as $zone) {
            $this->zoneSheet($book, $zone, $all->where('parent_id', $zone->id)->where('kind', OrgNode::KIND_SUPERVISOR)->sortBy('id')->values());
        }

        $book->setActiveSheetIndex(0);

        $suffix = match ($scope) {
            self::SCOPE_ZONE   => ' · ' . preg_replace('/\s*·\s*/', ' ', $node->name),
            self::SCOPE_REGION => ' · ' . $node->name,
            default            => '',
        };

        return ['spreadsheet' => $book, 'filename' => "Captura Cascadeo {$year}{$suffix}.xlsx"];
    }

    /** Guarda el libro en un archivo. */
    public static function save(Spreadsheet $book, string $path): void
    {
        (new Xlsx($book))->save($path);
    }

    // ── Hojas ──────────────────────────────────────────────────────────────────────

    private function zoneSheet(Spreadsheet $book, OrgNode $zone, Collection $supervisors): void
    {
        $this->sheet($book, $zone->name, 'Arriba el gerente de la zona, abajo sus supervisores. Accidentes e incidentes: la zona suma a sus supervisores; el real directo solo se usa si falta alguno. NPS: manda el real directo; si no hay, se pondera por encuestas.');

        foreach ($this->kpis($zone) as $i => $k) {
            $key   = $k['key'];

            if (in_array($key, ['accidentes', 'incidentes'], true)) {
                $this->add($zone, $k, 'meta', 'Meta', $this->metaValues($zone, $k), note: $this->note($k, 'Real que toma el sistema = suma de supervisores; si falta alguno, el real directo.'), first_kpi: true, first_person: $i === 0);
                $calc  = $this->add($zone, $k, 'calculado', 'Suma de supervisores', calc: true);
                // Sin prellenar: lo guardado de la zona es el resultado ya calculado, no un real directo
                $real  = $this->add($zone, $k, 'real', 'Real directo (solo si falta detalle)');
                $final = $this->add($zone, $k, 'calculado_final', 'Real que toma el sistema', calc: true);
                $this->formula($calc, function (int $m) use ($supervisors, $key) {
                    $refs = $this->supervisorRefs($supervisors, $key, 'real', $m);

                    return $refs ? '=IF(COUNT(' . implode(',', $refs) . ')=' . count($refs) . ',SUM(' . implode(',', $refs) . '),"")' : null;
                });
                $this->formula($final, fn (int $m) => sprintf('=IF(%1$s%2$d<>"",%1$s%2$d,IF(%1$s%3$d<>"",%1$s%3$d,""))', self::col($m), $calc, $real));
            } elseif ($key === 'nps') {
                $this->add($zone, $k, 'meta', 'Meta', $this->metaValues($zone, $k), note: $this->note($k, 'Real que toma el sistema = real directo; si no hay, promedio de supervisores ponderado por encuestas.'), first_kpi: true, first_person: $i === 0);
                $real  = $this->add($zone, $k, 'real', 'Real directo');
                $calc  = $this->add($zone, $k, 'calculado', 'Promedio ponderado de supervisores', calc: true);
                $final = $this->add($zone, $k, 'calculado_final', 'Real que toma el sistema', calc: true);
                $this->formula($calc, function (int $m) use ($supervisors) {
                    $nps = $this->supervisorRefs($supervisors, 'nps', 'real', $m);
                    $enc = $this->supervisorRefs($supervisors, 'nps', 'encuestas', $m);
                    if (! $nps || count($nps) !== count($enc)) {
                        return null;
                    }
                    $num = implode('+', array_map(fn ($a, $b) => "{$a}*{$b}", $nps, $enc));

                    return sprintf('=IF(AND(COUNT(%1$s)=%3$d,COUNT(%2$s)=%3$d),IF(SUM(%2$s)>0,ROUND((%4$s)/SUM(%2$s),2),""),"")', implode(',', $nps), implode(',', $enc), count($nps), $num);
                });
                $this->formula($final, fn (int $m) => sprintf('=IF(%1$s%2$d<>"",%1$s%2$d,%1$s%3$d)', self::col($m), $real, $calc));
            } else {
                $this->add($zone, $k, 'meta', 'Meta', $this->metaValues($zone, $k), note: $this->note($k), first_kpi: true, first_person: $i === 0);
                $this->add($zone, $k, 'real', 'Real', $k['results']);
            }
        }

        foreach ($supervisors as $supervisor) {
            $held = $this->held($supervisor);
            foreach ($this->kpis($supervisor) as $i => $k) {
                $extra = $k['key'] === 'nps' ? 'Encuestas = número de respuestas del mes; sirve para ponderar el NPS de la zona.' : '';
                $this->add($supervisor, $k, 'meta', 'Meta', $this->metaValues($supervisor, $k), held: $held, note: $this->note($k, $extra), first_kpi: true, first_person: $i === 0);
                $this->add($supervisor, $k, 'real', 'Real', $k['results'], held: $held);
                if ($k['key'] === 'nps') {
                    $this->add($supervisor, $k, 'encuestas', 'Encuestas NPS', [], held: $held);
                }
            }
        }

        $this->finish();
    }

    /** Región o dirección: lo que sale de las zonas se calcula al cargar (sin fórmulas entre hojas). */
    private function upperSheet(Spreadsheet $book, OrgNode $node, string $title, string $help): void
    {
        $this->sheet($book, $title, $help);

        foreach ($this->kpis($node) as $i => $k) {
            $key   = $k['key'];

            if (in_array($key, ['accidentes', 'incidentes', 'accidentes_incidentes'], true)) {
                $this->add($node, $k, 'meta', 'Meta', $this->metaValues($node, $k), note: $this->note($k, 'Real = suma de sus zonas: lo calcula el sistema al cargar.'), first_kpi: true, first_person: $i === 0);
                $this->add($node, $k, 'calculado', 'Real (lo calcula el sistema con sus zonas)', calc: true);
            } elseif ($key === 'nps') {
                $this->add($node, $k, 'meta', 'Meta', $this->metaValues($node, $k), note: $this->note($k, 'Real que toma el sistema = real directo; si no hay, el de sus zonas.'), first_kpi: true, first_person: $i === 0);
                $this->add($node, $k, 'real', 'Real directo (opcional)');
            } else {
                $this->add($node, $k, 'meta', 'Meta', $this->metaValues($node, $k), note: $this->note($k), first_kpi: true, first_person: $i === 0);
                $this->add($node, $k, 'real', 'Real', $k['results']);
            }
        }

        $this->finish();
    }

    private function sheet(Spreadsheet $book, string $title, string $help): void
    {
        $this->ws      = $book->createSheet();
        $this->row     = self::HEADER_ROW + 1;
        $this->cells   = [];
        $this->pending = [];
        $ws            = $this->ws;

        $ws->setTitle(mb_substr(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $title), 0, 31));
        $ws->setCellValue('A1', "Captura manual del Cascadeo · {$this->year} · {$title}");
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB(self::PURPLE);
        $ws->setCellValue('A2', $help);
        $ws->getStyle('A2')->getFont()->getColor()->setRGB(self::MUTED);

        $headers = array_merge(['Persona', 'Puesto', 'Indicador', 'Unidad', 'Dato'], self::MONTHS, ['Meta de la ficha / nota', 'nodo_id', 'kpi', 'fila']);
        foreach ($headers as $i => $label) {
            $ws->setCellValue([$i + 1, self::HEADER_ROW], $label);
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $ws->getStyle('A' . self::HEADER_ROW . ":{$last}" . self::HEADER_ROW)->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::PURPLE]],
            'alignment' => ['vertical' => 'center', 'wrapText' => true],
        ]);
        foreach (['A' => 38, 'B' => 30, 'C' => 38, 'D' => 9, 'E' => 36] as $col => $width) {
            $ws->getColumnDimension($col)->setWidth($width);
        }
        for ($m = 1; $m <= 12; $m++) {
            $ws->getColumnDimension(self::col($m))->setWidth(9);
        }
        $ws->getColumnDimension(Coordinate::stringFromColumnIndex(self::NOTE_COL))->setWidth(70);
        foreach (self::KEY_COLS as $col) {
            $ws->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setVisible(false);
        }
        $ws->getRowDimension(self::HEADER_ROW)->setRowHeight(22);
        $ws->freezePane(self::col(1) . (self::HEADER_ROW + 1));
    }

    /**
     * Una fila: de captura (valores por mes) o calculada ($calc: la fórmula se pone al final con formula()).
     *
     * @param array<int, float> $values
     * @param array<int, bool>|null $held meses en que aplica (null = todos)
     */
    private function add(OrgNode $node, array $kpi, string $row, string $label, array $values = [], bool $calc = false, ?array $held = null, string $note = '', bool $first_kpi = false, bool $first_person = false): int
    {
        $ws   = $this->ws;
        $r    = $this->row++;
        $unit = $row === 'encuestas' ? 'encuestas' : $kpi['unit'];

        if ($first_person) {
            $ws->setCellValue([1, $r], Scorecard::responsibleName($node));
            $ws->getStyle("A{$r}")->getFont()->setBold(true);
            $ws->setCellValue([2, $r], Scorecard::levelWithPlace($node));
            $ws->getStyle("B{$r}")->getFont()->getColor()->setRGB(self::MUTED);
        }
        if ($first_kpi) {
            $ws->setCellValue([3, $r], $kpi['name']);
            $ws->getStyle("C{$r}")->getFont()->setBold(true);
            $ws->setCellValue([4, $r], self::UNIT_LABEL[$kpi['unit']] ?? $kpi['unit']);
            $ws->setCellValue([self::NOTE_COL, $r], $note);
            $noteCol = Coordinate::stringFromColumnIndex(self::NOTE_COL);
            $ws->getStyle("{$noteCol}{$r}")->applyFromArray(['font' => ['size' => 9, 'color' => ['rgb' => self::MUTED]], 'alignment' => ['wrapText' => true, 'vertical' => 'top']]);
        }
        $ws->setCellValue([5, $r], $label);
        $ws->getStyle("E{$r}")->getFont()->setItalic($calc)->getColor()->setRGB($calc ? self::CALC : '000000');
        $ws->setCellValue([self::KEY_COLS['nodo_id'], $r], $node->id);
        $ws->setCellValue([self::KEY_COLS['kpi'], $r], $kpi['key']);
        $ws->setCellValue([self::KEY_COLS['fila'], $r], $row);

        $range = self::col(1) . $r . ':' . self::col(12) . $r;
        $ws->getStyle($range)->applyFromArray([
            'font'         => ['italic' => $calc, 'color' => ['rgb' => $calc ? self::CALC : '0000FF']],
            'numberFormat' => ['formatCode' => self::NUMBER_FORMAT[$unit] ?? '0.0'],
            'alignment'    => ['horizontal' => 'right'],
            'borders'      => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFBFBF']]],
            'fill'         => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $calc ? self::PURPLE_LIGHT : self::INPUT]],
        ]);

        if (! $calc) {
            $ws->getStyle($range)->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
            $validation = $this->validation($row === 'encuestas' ? 'encuestas' : ($kpi['key'] === 'nps' ? 'nps' : $kpi['unit']));
            for ($m = 1; $m <= 12; $m++) {
                $cell = self::col($m) . $r;
                $ws->getCell($cell)->setDataValidation(clone $validation);
                if (isset($values[$m])) {
                    $ws->setCellValue($cell, $values[$m]);
                }
            }
        }

        // Meses en que no aplica (supervisor sin la ratio): gris y sin captura
        foreach ($held ?? [] as $m => $applies) {
            if (! $applies) {
                $cell = self::col($m) . $r;
                $ws->setCellValue($cell, null);
                $ws->getStyle($cell)->getFill()->getStartColor()->setRGB(self::GRAY);
                $ws->getStyle($cell)->getProtection()->setLocked(Protection::PROTECTION_PROTECTED);
            }
        }

        if ($first_person || $first_kpi) {
            $ws->getStyle("A{$r}:" . Coordinate::stringFromColumnIndex(self::NOTE_COL) . $r)->getBorders()->getTop()
                ->setBorderStyle($first_person ? Border::BORDER_MEDIUM : Border::BORDER_THIN)
                ->getColor()->setRGB($first_person ? self::PURPLE : 'BFBFBF');
        }

        $this->cells["{$node->id}|{$kpi['key']}|{$row}"] = $r;

        return $r;
    }

    private function formula(int $row, callable $formula): void
    {
        $this->pending[] = [$row, $formula];
    }

    /** Escribe las fórmulas (ya se conocen todos los renglones) y protege la hoja. */
    private function finish(): void
    {
        foreach ($this->pending as [$row, $formula]) {
            for ($m = 1; $m <= 12; $m++) {
                if ($value = $formula($m)) {
                    $this->ws->setCellValue(self::col($m) . $row, $value);
                }
            }
        }

        $protection = $this->ws->getProtection();
        $protection->setSheet(true);
        $protection->setFormatColumns(false);
        $protection->setFormatRows(false);
    }

    /** @return array<int, string> celdas del mes de los supervisores que tenían la ratio */
    private function supervisorRefs(Collection $supervisors, string $key, string $row, int $m): array
    {
        $refs = [];
        foreach ($supervisors as $s) {
            if (isset($this->cells["{$s->id}|{$key}|{$row}"]) && ($this->held($s)[$m] ?? true)) {
                $refs[] = self::col($m) . $this->cells["{$s->id}|{$key}|{$row}"];
            }
        }

        return $refs;
    }

    // ── Datos ──────────────────────────────────────────────────────────────────────

    /**
     * KPIs de captura manual del nodo con sus metas y reales guardados del año.
     *
     * @return array<int, array{key: string, name: string, unit: string, note: ?string, targets: array<int, float>, results: array<int, float>}>
     */
    private function kpis(OrgNode $node): array
    {
        $skip = self::SIN_CAPTURA[$node->kind] ?? [];

        return $node->kpiCatalog()
            ->where('source', 'manual')
            ->reject(fn ($k) => in_array($k->definition->key, $skip, true))
            ->values()
            ->map(function ($k) use ($node) {
                $where = ['org_node_id' => $node->id, 'kpi_definition_id' => $k->kpi_definition_id, 'year' => $this->year];

                return [
                    'key'     => $k->definition->key,
                    'name'    => $k->display_name,
                    'unit'    => $k->definition->unit,
                    'note'    => $k->target_note,
                    'targets' => KpiTarget::where($where)->pluck('target', 'month')->map(fn ($v) => (float) $v)->all(),
                    'results' => KpiResult::where($where + ['week' => KpiResult::WEEK_MONTHLY])->pluck('value', 'month')->map(fn ($v) => (float) $v)->all(),
                ];
            })
            ->all();
    }

    /** @return array<int, bool> mes => tenía la ratio (solo supervisores; los demás, siempre) */
    private function held(OrgNode $node): array
    {
        return $this->heldMemo[$node->id] ??= array_combine(range(1, 12), array_map(
            fn ($m) => $node->kind !== OrgNode::KIND_SUPERVISOR || $this->holders->heldBy($node, $this->year, $m) !== false,
            range(1, 12)
        ));
    }

    /** Metas guardadas; donde no hay, la de la ficha si es un número ("0", "100%", "+60 ATQ"). */
    private function metaValues(OrgNode $node, array $kpi): array
    {
        $default = self::noteTarget($kpi['note']);
        $values  = [];
        foreach ($this->held($node) as $m => $applies) {
            if ($applies && ($kpi['targets'][$m] ?? $default) !== null) {
                $values[$m] = $kpi['targets'][$m] ?? $default;
            }
        }

        return $values;
    }

    private function note(array $kpi, string $extra = ''): string
    {
        $parts = array_filter([
            $kpi['note'] ? "Meta de la ficha: {$kpi['note']}" : '',
            in_array($kpi['key'], self::ACUMULADO, true) ? 'Real = total acumulado desde que arrancó el programa (oct 2026), no solo los del mes; no se reinicia en enero.' : '',
            $extra,
        ]);

        return implode(' · ', $parts);
    }

    private static function noteTarget(?string $note): ?float
    {
        return preg_match('/^\s*[≥≤+]?\s*(\d+(?:\.\d+)?)\s*(%|ATQ|EC)?\s*$/u', (string) $note, $m) ? (float) $m[1] : null;
    }

    private function validation(string $kind): DataValidation
    {
        [$type, $low, $high, $message] = match ($kind) {
            'encuestas'  => [DataValidation::TYPE_WHOLE, 0, 1000000, 'Número de encuestas: entero, 0 o más.'],
            'porcentaje' => [DataValidation::TYPE_DECIMAL, 0, 100, 'Porcentaje de 0 a 100 (escribe 95 para 95 %).'],
            'nps'        => [DataValidation::TYPE_DECIMAL, -100, 100, 'NPS de -100 a 100.'],
            'puntos'     => [DataValidation::TYPE_DECIMAL, 0, 100, 'Calificación de 0 a 100.'],
            default      => [DataValidation::TYPE_WHOLE, 0, 100000, 'Número entero, 0 o más.'],
        };

        $v = new DataValidation();
        $v->setType($type)->setOperator(DataValidation::OPERATOR_BETWEEN)->setFormula1((string) $low)->setFormula2((string) $high)
            ->setAllowBlank(true)->setShowErrorMessage(true)->setErrorTitle('Valor no válido')->setError($message);

        return $v;
    }

    private static function col(int $month): string
    {
        return Coordinate::stringFromColumnIndex(self::FIRST_MONTH + $month - 1);
    }

    private function instructions(Worksheet $ws, string $scope, ?OrgNode $node): void
    {
        $ws->setTitle('Instrucciones');
        $ws->getColumnDimension('A')->setWidth(4);
        $ws->getColumnDimension('B')->setWidth(110);
        $what = match ($scope) {
            self::SCOPE_ZONE   => "solo {$node->name} (gerente y supervisores)",
            self::SCOPE_REGION => "{$node->name} y sus zonas",
            default            => 'todas las regiones y zonas',
        };
        $ws->setCellValue('B1', "Captura manual del Cascadeo · {$this->year}");
        $ws->getStyle('B1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB(self::PURPLE);
        $ws->setCellValue('B2', "Este archivo trae {$what}. Se puede subir completo o solo una parte: el sistema solo toca lo que viene en el archivo.");

        $lines = [
            ['h', 'Cómo se llena'],
            ['t', 'Cada zona tiene su hoja: arriba el gerente y abajo sus supervisores. Las regiones y la dirección tienen la suya. Cada indicador tiene una fila de Meta y una de Real, con un mes por columna.'],
            ['t', 'Se llenan solo las celdas amarillas. Las moradas son cálculos y las grises son meses en que esa persona no tenía la ratio.'],
            ['t', 'Una celda vacía significa "sin dato" y no borra nada. 0 significa cero (por ejemplo, cero accidentes): no se deja vacío si fue cero.'],
            ['t', 'Los porcentajes se escriben como número: 95 para 95 %, no 0.95.'],
            ['t', 'Las metas vienen con lo que ya está guardado o, si no hay, con la meta de la ficha cuando es un número (0 accidentes, 100 %, +60 ATQ); se pueden cambiar.'],
            ['h', 'Cómo se calcula hacia arriba'],
            ['t', 'Accidentes e incidentes se suman: zona = suma de sus supervisores (si falta alguno, su "Real directo"); región y dirección = suma de sus zonas.'],
            ['t', 'NPS: el de la zona es el "Real directo"; si no se captura, se calcula con el NPS de cada supervisor ponderado por su número de encuestas.'],
            ['t', 'Región y dirección se recalculan al cargar con lo que traiga el archivo y lo que ya está guardado de las demás zonas.'],
            ['t', 'ATQs nuevos y EC nuevas: el real es el total acumulado desde que arrancó el programa (oct 2026), contra la meta acumulada del mes; no se reinicia en enero.'],
            ['h', 'Colores'],
            ['c', self::INPUT, 'Celda para capturar'],
            ['c', self::PURPLE_LIGHT, 'Cálculo (no se edita)'],
            ['c', self::GRAY, 'No aplica ese mes'],
            ['h', 'Carga al sistema'],
            ['t', 'En el Cascadeo: Captura de KPIs → "Subir Excel" (con el año de este archivo). Si hay un error no se guarda nada y se dice qué corregir.'],
        ];

        $r = 4;
        foreach ($lines as $line) {
            match ($line[0]) {
                'h' => (function () use ($ws, &$r, $line) {
                    $r++;
                    $ws->setCellValue("B{$r}", $line[1]);
                    $ws->getStyle("B{$r}")->getFont()->setBold(true)->setSize(12)->getColor()->setRGB(self::PURPLE);
                })(),
                't' => (function () use ($ws, $r, $line) {
                    $ws->setCellValue("B{$r}", $line[1]);
                    $ws->getStyle("B{$r}")->getAlignment()->setWrapText(true)->setVertical('top');
                })(),
                default => (function () use ($ws, $r, $line) {
                    $ws->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($line[1]);
                    $ws->setCellValue("B{$r}", $line[2]);
                })(),
            };
            $r++;
        }
    }
}
