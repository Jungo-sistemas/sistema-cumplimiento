<?php

namespace App\Http\Controllers;

use App\Models\ClaraAccount;
use App\Models\ClaraImport;
use App\Services\Clara\ClaraDashboardData;
use App\Services\Clara\ClaraExcelImporter;
use App\Support\PortalModules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Tarjeta Clara › Importar el Excel de transacciones del portal de Clara (histórico sin gastar llamadas).
 *
 * Dos pasos, solo administradores:
 *  1. preview: se sube el archivo, se guarda en el disco privado y se muestra cuántas filas trae cada
 *     "Empresa" del Excel con la cuenta propuesta (equivalencias guardadas o mismo nombre).
 *  2. store: con las equivalencias confirmadas se importan las filas y se recuerdan las equivalencias
 *     para la siguiente vez. Las etiquetas marcadas "No importar" se omiten.
 * El archivo se borra al terminar o al cancelar. Cada importación queda en clara_imports (quién y
 * cuándo) con el detalle de lo que cambió en clara_import_changes (history / show).
 */
class ClaraImportController extends Controller
{
    private const SESSION = 'clara_import';
    private const DIRECTORY = 'clara/imports';

    public function preview(Request $request, ClaraDashboardData $data, ClaraExcelImporter $importer): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $request->validate([
            'archivo' => ['required', 'file', 'extensions:xlsx', 'max:20480'],
        ], [
            'archivo.required' => 'Selecciona el archivo de Excel.',
            // PHP lo rechaza antes de llegar aquí si supera upload_max_filesize (php.ini).
            'archivo.uploaded' => 'El servidor no aceptó el archivo: revisa upload_max_filesize y post_max_size en php.ini (mínimo 20M).',
            'archivo.extensions' => 'El archivo debe ser .xlsx (el reporte de transacciones que se descarga de Clara).',
            'archivo.max'      => 'El archivo no debe pesar más de 20 MB.',
        ]);

        $this->discard($request);
        @set_time_limit(300);

        $disk = Storage::disk(ClaraAccount::DISK);
        $path = $request->file('archivo')->storeAs(self::DIRECTORY, Str::uuid() . '.xlsx', ClaraAccount::DISK);

        try {
            $analysis = $importer->analyze($disk->path($path), $data->accounts($request->user()));
        } catch (InvalidArgumentException $e) {
            $disk->delete($path);

            return back()->withErrors(['archivo' => $e->getMessage()], 'claraImport');
        } catch (\Throwable $e) {
            $disk->delete($path);
            Log::error('Clara: no se pudo leer el Excel a importar', ['error' => $e->getMessage()]);

            return back()->withErrors(['archivo' => 'No se pudo leer el archivo. Verifica que sea el Excel original de Clara.'], 'claraImport');
        }

        $request->session()->put(self::SESSION, [
            'path' => $path,
            'name' => $request->file('archivo')->getClientOriginalName(),
        ] + $analysis);

        return back();
    }

    public function store(Request $request, ClaraDashboardData $data, ClaraExcelImporter $importer): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $pending = $request->session()->get(self::SESSION);
        $disk = Storage::disk(ClaraAccount::DISK);
        if (! $pending || ! $disk->exists($pending['path'])) {
            $request->session()->forget(self::SESSION);

            return back()->withErrors(['archivo' => 'El archivo ya no está disponible, vuelve a subirlo.'], 'claraImport');
        }

        $accounts = $data->accounts($request->user())->keyBy('id');
        $labels = collect($pending['companies'])->pluck('label')->all();

        $request->validate([
            'cuentas'   => ['required', 'array'],
            'cuentas.*' => ['nullable', 'integer'],
        ]);

        // El formulario manda las equivalencias por posición (las etiquetas pueden traer espacios o puntos).
        $mapping = [];
        foreach ($labels as $index => $label) {
            $accountId = (int) $request->input("cuentas.$index");
            if ($accountId && $accounts->has($accountId)) {
                $mapping[$label] = $accounts[$accountId];
            }
        }

        if ($mapping === []) {
            return back()->withErrors(['cuentas' => 'Elige al menos una cuenta para importar.'], 'claraImport');
        }

        @set_time_limit(600);

        $log = ClaraImport::create([
            'user_id'   => $request->user()->id,
            'file_name' => Str::limit($pending['name'], 250, ''),
            'status'    => ClaraImport::STATUS_RUNNING,
            'mapping'   => collect($mapping)->map(fn ($account) => $account->name)->all(),
        ]);

        try {
            $result = $importer->import($disk->path($pending['path']), $mapping, $log);
        } catch (\Throwable $e) {
            Log::error('Clara: falló la importación del Excel', ['error' => $e->getMessage()]);
            $log->update(['status' => ClaraImport::STATUS_ERROR, 'error' => Str::limit($e->getMessage(), 1000), 'finished_at' => now()]);

            return back()->withErrors(['cuentas' => 'La importación no se pudo completar: ' . Str::limit($e->getMessage(), 200)], 'claraImport');
        }

        $accounts = collect($result['accounts']);
        $log->update([
            'status'             => ClaraImport::STATUS_OK,
            'rows'               => $result['rows'],
            'created_count'      => $accounts->sum('created'),
            'updated_count'      => $accounts->sum('updated'),
            'unchanged_count'    => $accounts->sum('unchanged'),
            'duplicates_in_file' => $result['duplicates'],
            'finished_at'        => now(),
        ]);

        foreach ($mapping as $label => $account) {
            $account->rememberExcelLabel($label);
        }

        $this->discard($request);

        return redirect()->route('tarjeta-clara.imports.show', $log)->with('success', sprintf(
            'Importación terminada: %s nuevas, %s actualizadas y %s sin cambios.',
            number_format($log->created_count), number_format($log->updated_count), number_format($log->unchanged_count),
        ));
    }

    /** Historial de importaciones: quién subió qué archivo y qué resultó. */
    public function history(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        return view('tarjeta-clara.imports.index', [
            'section' => PortalModules::COMING_SOON['tarjeta-clara'],
            'imports' => ClaraImport::with('user:id,name')->latest()->paginate(20),
        ]);
    }

    /** Detalle de una importación: cada campo que cambió (antes → después). */
    public function show(Request $request, ClaraImport $import)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $field = $request->string('campo')->toString();
        $search = trim($request->string('q')->toString());

        $changes = $import->changes()
            ->with('transaction:id,clara_account_id,operation_date,merchant_name,amount_mxn,holder_name', 'transaction.account:id,name')
            ->when(isset(ClaraExcelImporter::FIELD_LABELS[$field]), fn ($q) => $q->where('field', $field))
            // Por uuid exacto (la columna es uuid en PostgreSQL) o por comercio / titular sin
            // importar mayúsculas (igual en MySQL y PostgreSQL).
            ->when(preg_match('/^[0-9a-f-]{36}$/i', $search), fn ($q) => $q->where('transaction_uuid', strtolower($search)))
            ->when($search !== '' && ! preg_match('/^[0-9a-f-]{36}$/i', $search), fn ($q) => $q->whereHas('transaction', fn ($t) => $t
                ->whereRaw('LOWER(merchant_name) LIKE ?', ['%' . mb_strtolower($search) . '%'])
                ->orWhereRaw('LOWER(holder_name) LIKE ?', ['%' . mb_strtolower($search) . '%'])))
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('tarjeta-clara.imports.show', [
            'section'     => PortalModules::COMING_SOON['tarjeta-clara'],
            'import'      => $import->load('user:id,name'),
            'changes'     => $changes,
            'fieldCounts' => $import->changes()->selectRaw('field, count(*) as total')->groupBy('field')->orderByDesc('total')->pluck('total', 'field'),
            'filters'     => ['campo' => $field, 'q' => $search],
        ]);
    }

    public function cancel(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $this->discard($request);

        return back();
    }

    /** Borra el archivo pendiente (si lo hay) y lo quita de la sesión. */
    private function discard(Request $request): void
    {
        if ($path = $request->session()->pull(self::SESSION . '.path')) {
            Storage::disk(ClaraAccount::DISK)->delete($path);
        }
        $request->session()->forget(self::SESSION);
    }
}
