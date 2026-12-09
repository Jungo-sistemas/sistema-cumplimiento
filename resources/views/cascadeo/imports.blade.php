@use('App\Cascadeo\Services\ImportLog')

@php
    $n = fn ($v) => number_format((int) $v);
    $when = fn ($d) => $d?->format('d/m/Y H:i') ?? '—';
    $select = 'rounded-md border-gray-300 py-1.5 pl-3 pr-8 text-sm focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand';
    // Estado de una carga: falló, prueba (dry-run), con avisos u ok
    $badge = function ($run) {
        return match (true) {
            $run->status === 'failed' => ['Falló', 'bg-red-100 text-red-800'],
            $run->dry_run             => ['Prueba', 'bg-gray-100 text-gray-600'],
            ! empty($run->errors)     => ['Con avisos', 'bg-amber-100 text-amber-800'],
            default                   => ['OK', 'bg-green-100 text-green-800'],
        };
    };
@endphp

<x-layouts.vigia title="Cargas">
    <x-slot name="breadcrumb">
        <a href="{{ route('cascadeo.index', ['periodo' => $period]) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Cargas</span>
    </x-slot>

    <div class="mx-auto max-w-[1400px] space-y-5 pb-16">

        {{-- Encabezado --}}
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-brand">Cargas</h1>
                <p class="mt-1 text-sm text-gray-500">
                    {{ $company->name }} · Qué datos tiene el mes por fuente y la bitácora de cada carga.
                </p>
            </div>
            <form method="GET" class="flex flex-wrap items-center gap-2">
                @foreach(array_filter($filters) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value === true ? 1 : $value }}">
                @endforeach
                @if($companies->count() > 1)
                    <select name="empresa" onchange="this.form.submit()" class="{{ $select }}" aria-label="Empresa">
                        @foreach($companies as $c)
                            <option value="{{ $c->id }}" @selected($c->id === $company->id)>{{ $c->name }}</option>
                        @endforeach
                    </select>
                @else
                    <input type="hidden" name="empresa" value="{{ $company->id }}">
                @endif
                <select name="periodo" onchange="this.form.submit()" class="{{ $select }}" aria-label="Mes">
                    @foreach($periods as $value => $label)
                        <option value="{{ $value }}" @selected($value === $period)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
        </div>

        {{-- Cómo va el mes --}}
        <section class="overflow-hidden rounded-xl bg-white shadow">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3">
                <h2 class="text-base font-semibold text-gray-800">{{ $periodLabel }}: datos por fuente</h2>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    @if($closure?->isClosed())
                        <span class="rounded-full bg-gray-800 px-2.5 py-1 font-semibold text-white">
                            Mes cerrado{{ $closure->closedBy ? ' por ' . $closure->closedBy->name : '' }}{{ $closure->closed_at ? ' el ' . $closure->closed_at->format('d/m/Y') : '' }}
                        </span>
                    @else
                        <span class="rounded-full bg-green-100 px-2.5 py-1 font-semibold text-green-800">Mes abierto</span>
                    @endif
                    @if($pending > 0)
                        <a href="{{ route('cascadeo.validations.index') }}" class="rounded-full bg-amber-100 px-2.5 py-1 font-semibold text-amber-800 hover:underline">
                            {{ $pending }} {{ $pending === 1 ? 'captura' : 'capturas' }} por validar
                        </a>
                    @endif
                    <a href="{{ route('cascadeo.capture.index', ['periodo' => $period, 'empresa' => $company->id]) }}" class="font-semibold text-brand hover:underline">Ir a Captura de KPIs</a>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-xs text-gray-500">
                        <tr>
                            <th class="px-4 py-2 text-left font-semibold">Fuente</th>
                            <th class="px-4 py-2 text-left font-semibold">Cuándo llega</th>
                            <th class="px-4 py-2 text-right font-semibold">Metas</th>
                            <th class="px-4 py-2 text-right font-semibold">Reales</th>
                            <th class="px-4 py-2 text-right font-semibold" title="Palancas, metas por chofer y plan por zona">Detalle</th>
                            <th class="px-4 py-2 text-left font-semibold">Última carga con datos del mes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($month as $row)
                            @php $empty = ! $row['last']; @endphp
                            <tr @class(['text-gray-400' => $empty])>
                                <td class="px-4 py-2 font-medium {{ $empty ? '' : 'text-gray-800' }}">{{ $row['label'] }}</td>
                                <td class="px-4 py-2 text-xs">{{ $row['when'] }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ $row['targets'] ? $n($row['targets']) : '—' }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ $row['results'] ? $n($row['results']) : '—' }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ $row['detail'] ? $n($row['detail']) : '—' }}</td>
                                <td class="px-4 py-2">
                                    @if($empty)
                                        Sin datos de {{ mb_strtolower($periodLabel) }}
                                    @else
                                        <span class="text-gray-800">{{ $when($row['last']->created_at) }}</span>
                                        <span class="text-gray-500">· {{ $row['last']->user?->name ?? 'Consola' }}</span>
                                        <div class="max-w-md truncate text-xs text-gray-500" title="{{ $row['last']->file_name }}">#{{ $row['last']->id }} · {{ $row['last']->file_name }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="border-t border-gray-100 px-5 py-2.5 text-xs text-gray-500">
                Cuenta lo que hay guardado del mes y a nombre de qué carga: si una carga vuelve a escribir un dato, queda a su nombre
                (por eso la meta de litros del supervisor aparece en el cubo, que la arma con las metas de contado y crédito).
                Detalle: palancas, metas por chofer y plan por zona.
                Las cargas del mes se corren con <code class="rounded bg-gray-100 px-1">php artisan cascadeo:cierre {{ $period }}</code>; el mes se cierra en Captura de KPIs.
            </p>
        </section>

        {{-- Bitácora --}}
        <section class="overflow-hidden rounded-xl bg-white shadow">
            <form method="GET" class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3">
                <h2 class="text-base font-semibold text-gray-800">Bitácora <span class="font-normal text-gray-500">({{ $n($runs->total()) }})</span></h2>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <input type="hidden" name="empresa" value="{{ $company->id }}">
                    <input type="hidden" name="periodo" value="{{ $period }}">
                    <select name="fuente" onchange="this.form.submit()" class="{{ $select }}" aria-label="Fuente">
                        <option value="">Todas las fuentes</option>
                        @foreach(ImportLog::SOURCES as $key => $s)
                            <option value="{{ $key }}" @selected($filters['fuente'] === $key)>{{ $s['label'] }}</option>
                        @endforeach
                    </select>
                    <select name="estado" onchange="this.form.submit()" class="{{ $select }}" aria-label="Estado">
                        <option value="">Todos los estados</option>
                        <option value="ok" @selected($filters['estado'] === 'ok')>Terminaron</option>
                        <option value="avisos" @selected($filters['estado'] === 'avisos')>Con avisos o errores</option>
                        <option value="failed" @selected($filters['estado'] === 'failed')>Fallaron</option>
                    </select>
                    <label class="flex items-center gap-1.5 text-gray-600">
                        <input type="checkbox" name="pruebas" value="1" onchange="this.form.submit()" @checked($filters['pruebas']) class="rounded border-gray-300 text-brand focus:ring-brand">
                        Incluir pruebas (dry-run)
                    </label>
                </div>
            </form>

            @if($runs->isEmpty())
                <p class="px-5 py-6 text-sm text-gray-500">No hay cargas con estos filtros.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-xs text-gray-500">
                            <tr>
                                <th class="px-2.5 py-2 text-left font-semibold">Fecha</th>
                                <th class="px-2.5 py-2 text-left font-semibold">Fuente</th>
                                <th class="px-2.5 py-2 text-left font-semibold">Archivo</th>
                                <th class="px-2.5 py-2 text-left font-semibold">Quién</th>
                                <th class="px-2.5 py-2 text-left font-semibold">Estado</th>
                                <th class="px-2.5 py-2 text-right font-semibold">Leídos</th>
                                <th class="px-2.5 py-2 text-right font-semibold">Metas</th>
                                <th class="px-2.5 py-2 text-right font-semibold">Reales</th>
                                <th class="px-2.5 py-2 text-right font-semibold">Omitidos</th>
                                <th class="px-2.5 py-2 text-left font-semibold">Avisos</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($runs as $run)
                                @php [$text, $color] = $badge($run); $errors = (array) ($run->errors ?? []); @endphp
                                <tr class="align-top">
                                    <td class="px-2.5 py-2 whitespace-nowrap">{{ $when($run->created_at) }}</td>
                                    <td class="px-2.5 py-2">{{ ImportLog::label(ImportLog::source($run)) }}</td>
                                    <td class="px-2.5 py-2"><div class="truncate" style="max-width:13rem" title="{{ $run->file_name }}">{{ $run->file_name }}</div><div class="text-xs text-gray-400">#{{ $run->id }}</div></td>
                                    <td class="px-2.5 py-2 whitespace-nowrap">{{ $run->user?->name ?? 'Consola' }}</td>
                                    <td class="px-2.5 py-2"><span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold {{ $color }}">{{ $text }}</span></td>
                                    <td class="px-2.5 py-2 text-right tabular-nums">{{ $n($run->rows_read) }}</td>
                                    <td class="px-2.5 py-2 text-right tabular-nums">{{ $run->dry_run ? '—' : $n($run->targets_saved) }}</td>
                                    <td class="px-2.5 py-2 text-right tabular-nums">{{ $run->dry_run ? '—' : $n($run->results_saved) }}</td>
                                    <td class="px-2.5 py-2 text-right tabular-nums">{{ $run->rows_skipped ? $n($run->rows_skipped) : '—' }}</td>
                                    <td class="px-2.5 py-2">
                                        @if(empty($errors))
                                            <span class="text-gray-400">—</span>
                                        @else
                                            <details class="max-w-md">
                                                <summary class="cursor-pointer whitespace-nowrap font-semibold {{ $run->status === 'failed' ? 'text-red-700' : 'text-amber-700' }}">
                                                    {{ count($errors) }} {{ count($errors) === 1 ? 'aviso' : 'avisos' }}
                                                </summary>
                                                <ul class="mt-1 max-h-60 list-disc space-y-0.5 overflow-y-auto pl-5 text-xs text-gray-700">
                                                    @foreach($errors as $error)
                                                        <li>{{ is_string($error) ? $error : json_encode($error, JSON_UNESCAPED_UNICODE) }}</li>
                                                    @endforeach
                                                </ul>
                                            </details>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if($runs->hasPages())
                    <div class="border-t border-gray-100 px-5 py-3">{{ $runs->links() }}</div>
                @endif
            @endif
        </section>
    </div>
</x-layouts.vigia>
