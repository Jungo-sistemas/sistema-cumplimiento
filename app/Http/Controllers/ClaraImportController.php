<?php

namespace App\Http\Controllers;

use App\Models\ClaraAccount;
use App\Services\Clara\ClaraDashboardData;
use App\Services\Clara\ClaraExcelImporter;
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
 * El archivo se borra al terminar o al cancelar.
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
            'path'      => $path,
            'name'      => $request->file('archivo')->getClientOriginalName(),
            'rows'      => $analysis['rows'],
            'companies' => $analysis['companies'],
        ]);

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

        try {
            $results = $importer->import($disk->path($pending['path']), $mapping);
        } catch (\Throwable $e) {
            Log::error('Clara: falló la importación del Excel', ['error' => $e->getMessage()]);

            return back()->withErrors(['cuentas' => 'La importación no se pudo completar: ' . Str::limit($e->getMessage(), 200)], 'claraImport');
        }

        foreach ($mapping as $label => $account) {
            $account->rememberExcelLabel($label);
        }

        $this->discard($request);

        $created = array_sum(array_column($results, 'created'));
        $updated = array_sum(array_column($results, 'updated'));
        $detail = collect($results)->map(fn ($r) => $r['account'] . ': ' . number_format($r['created'] + $r['updated']))->implode(' · ');

        return back()->with('success', "Importación terminada: {$created} transacciones nuevas y {$updated} actualizadas ({$detail}).");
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
