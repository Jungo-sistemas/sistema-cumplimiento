<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\NormalizesChecklistText;
use App\Enums\RequirementStatus;
use App\Models\Asset;
use App\Models\AssetRequirement;
use App\Models\AssetType;
use App\Models\RequirementTemplate;
use Database\Seeders\Concerns\GuessesRequirementSubtype;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Carga el checklist de un tipo de activo (sus plantillas de requerimientos) desde el Excel que
 * manda Cumplimiento (dic 2026: Transporte y Almacenamiento). Busca la fila de encabezados en la
 * hoja y reconoce las columnas por su nombre:
 *   Cumplimiento normativo / Documento / Obligación  nombre del requerimiento (obligatoria)
 *   Dependencia / Autoridad                          autoridad; vacía = la del renglón de arriba
 *   Frecuencia / Periodicidad                        descripción ("Frecuencia: …")
 *   Área responsable                                 área responsable
 *   Nivel de riesgo / Riesgo / Prioridad             Alto, Medio o Bajo
 * Las demás columnas (Requisito, Estatus, Fecha…) no se cargan; el resumen las nombra.
 *
 * Si ya hay una plantilla con ese nombre en el Expediente del tipo, se actualiza en lugar de
 * duplicarse; los datos de las columnas que el archivo no trae se quedan como están. A cada
 * activo del tipo se le agregan en Pendiente los requerimientos que le falten; los que ya tiene no
 * se tocan. Nunca borra nada, y si alguna fila trae un error, no guarda nada.
 */
class ImportRequirementChecklist extends Command
{
    use GuessesRequirementSubtype;
    use NormalizesChecklistText;

    protected $signature = 'requirements:import-checklist
                            {archivo : Ruta del Excel (.xlsx) con el checklist}
                            {--tipo= : Tipo de activo del checklist, por ejemplo Transporte}
                            {--hoja= : Hoja del Excel; hace falta si el archivo tiene más de una}
                            {--dry-run : Revisa el archivo y muestra qué haría, sin guardar nada}';

    protected $description = 'Carga o actualiza el checklist de un tipo de activo desde un Excel';

    /** Encabezado (en mayúsculas sin acentos, "empieza con") => campo. */
    private const COLUMNS = [
        'CUMPLIMIENTO NORMATIVO' => 'name',
        'DOCUMENTO'              => 'name',
        'OBLIGACION'             => 'name',
        'DEPENDENCIA'            => 'authority',
        'AUTORIDAD'              => 'authority',
        'FRECUENCIA'             => 'frequency',
        'PERIODICIDAD'           => 'frequency',
        'AREA RESPONSABLE'       => 'responsible_area',
        'RESPONSABLE'            => 'responsible_area',
        'NIVEL DE RIESGO'        => 'priority',
        'PRIORIDAD'              => 'priority',
        'RIESGO'                 => 'priority',
    ];

    /** Cuántas filas se revisan buscando los encabezados (en Transporte están en la 28). */
    private const HEADER_SEARCH_ROWS = 60;

    /** Lo que se compara para saber si una plantilla cambia. */
    private const FIELD_LABELS = [
        'name'             => 'nombre',
        'authority'        => 'autoridad',
        'description'      => 'frecuencia',
        'priority'         => 'nivel de riesgo',
        'responsible_area' => 'área',
        'subtype'          => 'subtipo',
    ];

    /** Columna del Excel => campo de la plantilla que llena (el nombre siempre viene). */
    private const COLUMN_FIELDS = [
        'authority'        => 'authority',
        'frequency'        => 'description',
        'responsible_area' => 'responsible_area',
        'priority'         => 'priority',
    ];

    /**
     * El checklist va en la pestaña Expediente del activo. Alta y Baja pueden tener un requerimiento
     * con el mismo nombre (pasa en ATQ), pero es otro, y este comando no lo toca.
     */
    private const CATEGORY = 'expediente';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $path   = (string) $this->argument('archivo');

        if (! is_file($path)) {
            $this->error("No encontré el archivo {$path}.");

            return self::FAILURE;
        }

        $type  = $this->assetType();
        $sheet = $type ? $this->sheet($path) : null;
        $read  = $sheet ? $this->readSheet($sheet) : null;

        if (! $read) {
            return self::FAILURE;
        }

        [$items, $errors, $renamed] = $this->plan($read['rows'], $read['columns'], $type);

        $assets = Asset::where('asset_type_id', $type->id)->orderBy('id')->get();
        $missing = $this->missingRequirements($items, $assets);

        $this->info(($dryRun ? '[Prueba] ' : '') . "Checklist de {$type->name} (tipo {$type->id}) · hoja «{$sheet->getTitle()}» · encabezados en la fila {$read['header_row']}");
        $this->report($items, $read['ignored'], $renamed, $errors, $type, $assets, $missing);

        if ($errors !== []) {
            $this->error('No se guardó nada. Corrige el Excel y vuelve a correrlo.');

            return self::FAILURE;
        }

        $summary = $this->summary($items, $missing, $assets);

        if ($dryRun) {
            $this->info("No se guardó nada. Sin --dry-run: {$summary}.");

            return self::SUCCESS;
        }

        if (! $this->confirm("Se va a guardar: {$summary}. ¿Continuar?")) {
            $this->info('No se hizo nada.');

            // Con error (código 1), para que quien lo corrió con -n no crea que ya quedó cargado.
            return self::FAILURE;
        }

        $this->save($items, $assets, $type);
        $this->info("Listo: {$summary}.");

        return self::SUCCESS;
    }

    private function assetType(): ?AssetType
    {
        $wanted = (string) $this->option('tipo');
        $types  = AssetType::orderBy('name')->get();
        $type   = $types->first(fn (AssetType $t) => $wanted !== '' && $this->key($t->name) === $this->key($wanted));

        if (! $type) {
            $this->error($wanted === '' ? 'Falta --tipo: el tipo de activo del checklist.' : "No existe el tipo de activo «{$wanted}».");
            $this->line('Tipos de activo: ' . $types->pluck('name')->implode(', '));
        }

        return $type;
    }

    /** La hoja de --hoja, o la única visible del archivo. */
    private function sheet(string $path): ?Worksheet
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $sheets = collect($reader->load($path)->getAllSheets());
        } catch (\Throwable $e) {
            $this->error("No pude leer el Excel: {$e->getMessage()}");

            return null;
        }

        $visible = $sheets->filter(fn (Worksheet $s) => $s->getSheetState() === Worksheet::SHEETSTATE_VISIBLE);
        $wanted  = (string) $this->option('hoja');
        $sheet   = $wanted === ''
            ? ($visible->count() === 1 ? $visible->first() : null)
            : $sheets->first(fn (Worksheet $s) => $this->key($s->getTitle()) === $this->key($wanted));

        if (! $sheet) {
            $this->error($wanted === '' ? 'El archivo tiene varias hojas: elige una con --hoja.' : "No encontré la hoja «{$wanted}».");
            $this->line('Hojas: ' . $visible->map(fn (Worksheet $s) => $s->getTitle())->implode(', '));
        }

        return $sheet;
    }

    /**
     * Filas con datos debajo de los encabezados, por número de fila como en Excel, y las columnas
     * que no se cargan. null si no hay encabezados con el nombre del documento.
     *
     * @return array{rows: array<int, array<string, string>>, ignored: list<string>, header_row: int, columns: list<string>}|null
     */
    private function readSheet(Worksheet $sheet): ?array
    {
        $cells = $sheet->toArray(null, true, false, true);
        $headerRow = null;
        $fields = [];
        $ignored = [];

        foreach ($cells as $number => $row) {
            if ($number > self::HEADER_SEARCH_ROWS) {
                break;
            }

            [$fields, $ignored] = $this->headerColumns($row);

            if (isset($fields['name']) && count($fields) > 1) {
                $headerRow = $number;
                break;
            }
        }

        if ($headerRow === null) {
            $this->error('No encontré la fila de encabezados: debe traer «Cumplimiento normativo» o «Documento», y la autoridad, la frecuencia, el área o el nivel de riesgo.');

            return null;
        }

        $rows = [];

        foreach ($cells as $number => $row) {
            if ($number <= $headerRow) {
                continue;
            }

            $values = array_map(fn (string $column) => Str::squish((string) ($row[$column] ?? '')), $fields);

            if (implode('', $values) !== '') {
                $rows[$number] = $values + array_fill_keys(array_unique(self::COLUMNS), '');
            }
        }

        return ['rows' => $rows, 'ignored' => $ignored, 'header_row' => $headerRow, 'columns' => array_keys($fields)];
    }

    /**
     * Columnas de una fila que parece de encabezados: campo => letra, y los títulos que no se cargan.
     *
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function headerColumns(array $row): array
    {
        $fields  = [];
        $ignored = [];

        foreach ($row as $column => $title) {
            $title = Str::squish((string) $title);

            if ($title === '') {
                continue;
            }

            $key   = $this->key($title);
            $field = collect(self::COLUMNS)->first(fn ($_, string $prefix) => str_starts_with($key, $prefix));

            if ($field && ! isset($fields[$field])) {
                $fields[$field] = $column;
            } else {
                $ignored[] = $title;
            }
        }

        return [$fields, $ignored];
    }

    /**
     * Qué plantilla sale de cada fila y si es nueva, cambia o queda igual.
     *
     * @param  array<int, array<string, string>>  $rows
     * @param  list<string>  $columns
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<string>}
     */
    private function plan(array $rows, array $columns, AssetType $type): array
    {
        $existing  = RequirementTemplate::where('asset_type_id', $type->id)
            ->where('category', self::CATEGORY)
            ->get()
            ->keyBy(fn ($t) => $this->key($t->name));
        $absent    = collect(self::COLUMN_FIELDS)->except($columns)->values()->all();
        $items     = [];
        $errors    = [];
        $renamed   = [];
        $seen      = []; // nombre => fila
        $authority = null;

        foreach ($rows as $line => $row) {
            // Como en el Excel de André: si la autoridad viene vacía, es la del renglón de arriba.
            if ($row['authority'] !== '') {
                $authority = $row['authority'];
            }

            $name = $this->normalizeRequirementName($row['name']);

            if ($name === '') {
                continue;
            }

            if ($name !== $row['name']) {
                $renamed[] = "Fila {$line}: «{$row['name']}» → «{$name}»";
            }

            if (isset($seen[$this->key($name)])) {
                $errors[] = "Fila {$line}: «{$name}» ya viene en la fila {$seen[$this->key($name)]}.";
                continue;
            }

            $seen[$this->key($name)] = $line;
            $priority = $this->normalizePriority($row['priority']);

            if ($row['priority'] !== '' && $priority === null) {
                $errors[] = "Fila {$line}: el nivel de riesgo «{$row['priority']}» debe ser Alto, Medio o Bajo.";
                continue;
            }

            $attributes = [
                'name'             => $name,
                'authority'        => $this->normalizeRegulatoryEntity($authority),
                'description'      => $row['frequency'] === '' ? null : "Frecuencia: {$row['frequency']}",
                'priority'         => $priority,
                'responsible_area' => $this->normalizeResponsibleArea($row['responsible_area']),
                'subtype'          => $this->guessSubtype($name),
            ];

            $template = $existing->get($this->key($name));

            if ($template) {
                // Lo que la hoja no trae (por ejemplo, sin columna de riesgo) se queda como está.
                $attributes = array_merge($attributes, $template->only($absent));
            }

            $changes  = $template
                ? array_keys(array_filter(self::FIELD_LABELS, fn (string $field) => $template->{$field} !== $attributes[$field], ARRAY_FILTER_USE_KEY))
                : [];

            $items[] = [
                'line'       => $line,
                'authority'  => $authority,
                'attributes' => $attributes,
                'template'   => $template,
                'status'     => ! $template ? 'Nueva' : ($changes === [] ? 'Igual' : 'Cambia: ' . implode(', ', array_map(fn ($f) => self::FIELD_LABELS[$f], $changes))),
            ];
        }

        return [$items, $errors, $renamed];
    }

    /**
     * Cuántos requerimientos le faltan a los activos del tipo, por plantilla del archivo.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function missingRequirements(array $items, Collection $assets): int
    {
        $templateIds = collect($items)->pluck('template.id')->filter()->all();

        return $assets->count() * count($items) - $this->existingPairs($assets, $templateIds)->count();
    }

    /**
     * Los pares "activo:plantilla" que ya tienen requerimiento. Un par puede venir más de una vez
     * (por ejemplo, con una renovación), por eso se cuentan los pares y no las filas.
     */
    private function existingPairs(Collection $assets, array $templateIds): Collection
    {
        return AssetRequirement::whereIn('asset_id', $assets->pluck('id'))
            ->whereIn('requirement_template_id', $templateIds)
            ->get(['asset_id', 'requirement_template_id'])
            ->map(fn ($r) => "{$r->asset_id}:{$r->requirement_template_id}")
            ->unique()
            ->flip();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $ignored
     * @param  list<string>  $renamed
     * @param  list<string>  $errors
     */
    private function report(array $items, array $ignored, array $renamed, array $errors, AssetType $type, Collection $assets, int $missing): void
    {
        $this->newLine();
        $this->table(
            ['Fila', 'Documento', 'Autoridad', 'Nivel', 'Área', 'Frecuencia', 'Qué pasa'],
            collect($items)->map(fn ($item) => [
                $item['line'],
                Str::limit($item['attributes']['name'], 60),
                $item['attributes']['authority'] ?? '—',
                $item['attributes']['priority'] ?? '—',
                $item['attributes']['responsible_area'] ?? '—',
                Str::limit(Str::after((string) $item['attributes']['description'], 'Frecuencia: '), 25) ?: '—',
                $item['status'],
            ])->all()
        );

        $authorities = collect($items)
            ->filter(fn ($item) => $item['authority'] !== null && $item['authority'] !== $item['attributes']['authority'])
            ->map(fn ($item) => "«{$item['authority']}» → " . ($item['attributes']['authority'] ?? 'sin autoridad'))
            ->unique();

        foreach (['Columnas que no se cargan' => $ignored, 'Autoridades que se guardan distinto' => $authorities->all(), 'Nombres que se limpian' => $renamed] as $title => $lines) {
            if ($lines !== []) {
                $this->line("{$title}:");
                foreach ($lines as $line) {
                    $this->line("  {$line}");
                }
            }
        }

        $notInFile = RequirementTemplate::where('asset_type_id', $type->id)
            ->whereNotIn('id', collect($items)->pluck('template.id')->filter())
            ->count();

        if ($notInFile > 0) {
            $this->warn("Plantillas de {$type->name} que no vienen en este archivo: {$notInFile} (se quedan como están).");
        }

        $this->line("Activos de {$type->name}: {$assets->count()}. Requerimientos que les faltan: {$missing}.");

        if ($errors !== []) {
            $this->error('Errores: ' . count($errors));
            foreach ($errors as $line) {
                $this->line("  {$line}");
            }
        }
    }

    /** @param  list<array<string, mixed>>  $items */
    private function summary(array $items, int $missing, Collection $assets): string
    {
        $count = collect($items)->countBy(fn ($item) => Str::before($item['status'], ':'));

        return 'plantillas nuevas: ' . ($count['Nueva'] ?? 0) . ', actualizadas: ' . ($count['Cambia'] ?? 0)
            . ', iguales: ' . ($count['Igual'] ?? 0) . "; activos: {$assets->count()}, requerimientos nuevos: {$missing}";
    }

    /**
     * Guarda las plantillas y agrega a cada activo los requerimientos que le falten, todo o nada.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function save(array $items, Collection $assets, AssetType $type): void
    {
        DB::transaction(function () use ($items, $assets, $type) {
            $templateIds = [];

            foreach ($items as $item) {
                $template = $item['template'] ?? new RequirementTemplate(['asset_type_id' => $type->id, 'category' => self::CATEGORY]);
                $template->fill($item['attributes'])->save();
                $templateIds[] = $template->id;
            }

            $existing = $this->existingPairs($assets, $templateIds);

            foreach ($assets as $asset) {
                foreach ($templateIds as $templateId) {
                    if (isset($existing["{$asset->id}:{$templateId}"])) {
                        continue;
                    }

                    // Igual que SyncAssetRequirementsService al dar de alta un activo.
                    AssetRequirement::create([
                        'company_id'              => $asset->company_id,
                        'asset_id'                => $asset->id,
                        'requirement_template_id' => $templateId,
                        'status'                  => RequirementStatus::PENDING,
                        'due_date'                => $asset->compliance_due_date?->toDateString() ?? now()->addYear()->toDateString(),
                        'type'                    => 'initial',
                    ]);
                }
            }
        });
    }

    /** Para comparar textos: mayúsculas, sin acentos y sin espacios de más. */
    private function key(string $value): string
    {
        return Str::of($value)->ascii()->upper()->squish()->value();
    }
}
