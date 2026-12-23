@use('App\Cascadeo\Services\Scorecard')

@php
    $fmt = fn ($v, $unit) => $v === null ? '—' : Scorecard::format((float) $v, $unit);
    $badge = [
        'pendiente' => ['Por validar', 'bg-amber-100 text-amber-800'],
        'validado'  => ['Validado', 'bg-green-100 text-green-800'],
        'rechazado' => ['Rechazado', 'bg-red-100 text-red-800'],
    ];
@endphp

<x-layouts.vigia title="Mis capturas">
    <x-slot name="breadcrumb">
        <a href="{{ route('cascadeo.index', ['periodo' => $period]) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Mis capturas</span>
    </x-slot>

    <div class="mx-auto max-w-[1200px] space-y-5 pb-16">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-brand">Mis capturas</h1>
                <p class="mt-1 text-sm text-gray-500">
                    {{ $periodLabel }} · Reales del mes de los KPIs que te toca capturar.
                    @if($direct)
                        Lo que guardes <strong>cuenta en la boleta de inmediato</strong> (tú validas esta rama).
                    @else
                        Lo que mandes queda <strong>por validar</strong> y cuenta en la boleta cuando se valide.
                    @endif
                </p>
            </div>
            <form method="GET">
                <select name="periodo" onchange="this.form.submit()" class="rounded-md border-gray-300 py-1.5 pl-3 pr-8 text-sm focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand">
                    @foreach($periods as $value => $label)
                        <option value="{{ $value }}" @selected($value === $period)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
        </div>

        @if(session('capture_errors'))
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <p class="font-semibold">No se mandó nada:</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    @foreach(session('capture_errors') as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if($isClosed)
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                {{ $periodLabel }} está cerrado: ya no se captura.
            </div>
        @endif

        {{-- Una sola tabla: cada persona o nivel es un grupo de renglones (su <tbody>), uno por KPI.
             El buscador filtra por persona, lugar o KPI sin recargar; lo escrito no se pierde. --}}
        <form method="POST" action="{{ route('cascadeo.submissions.store', ['periodo' => $period]) }}" class="space-y-4"
              x-data="{ q: '', norm: (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim() }">
            @csrf
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-gray-500">
                    {{ $capturable->count() }} {{ $capturable->count() === 1 ? 'persona o nivel' : 'personas o niveles' }}.
                    0 es cero: no lo dejes vacío si fue cero. Vacío = no se cambia.
                </p>
                @if($capturable->count() > 5)
                    <input type="search" x-model="q" placeholder="Buscar persona, zona o KPI" aria-label="Buscar persona, zona o KPI"
                           class="w-72 rounded-md border-gray-300 px-3 py-1.5 text-sm focus:border-brand focus:ring-brand">
                @endif
            </div>

            <div class="overflow-x-auto rounded-xl bg-white shadow">
                <table class="min-w-full text-sm">
                    <thead class="sticky top-0 z-10 bg-gray-50 text-xs text-gray-500">
                        <tr>
                            <th class="px-4 py-2 text-left font-semibold">Persona / nivel</th>
                            <th class="px-3 py-2 text-left font-semibold">KPI</th>
                            <th class="px-3 py-2 text-right font-semibold">Meta</th>
                            <th class="px-3 py-2 text-right font-semibold">Real validado</th>
                            <th class="px-3 py-2 text-left font-semibold">Última captura</th>
                            <th class="px-3 py-2 text-left font-semibold">Capturar</th>
                        </tr>
                    </thead>
                    @foreach($capturable as $entry)
                        @php
                            $node   = $entry['node'];
                            $who    = Scorecard::responsibleName($node);
                            $level  = Scorecard::levelWithPlace($node);
                            $search = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii($who . ' ' . $level . ' ' . $entry['kpis']->pluck('display_name')->join(' ')));
                        @endphp
                        <tbody class="border-t border-gray-200" data-search="{{ $search }}" x-show="! q || $el.dataset.search.includes(norm(q))">
                            @foreach($entry['kpis'] as $kpi)
                                @php
                                    $cell   = "{$node->id}-{$kpi->kpi_definition_id}";
                                    $unit   = $kpi->definition->unit;
                                    $sub    = $submissions->get($cell);
                                    $result = $results->get($cell);
                                @endphp
                                <tr @class(['border-t border-gray-100' => ! $loop->first])>
                                    @if($loop->first)
                                        <td class="px-4 py-2 align-top" rowspan="{{ $entry['kpis']->count() }}">
                                            <div class="font-medium text-gray-800">{{ $who }}</div>
                                            <div class="text-xs text-gray-500">{{ $level }}</div>
                                        </td>
                                    @endif
                                    <td class="px-3 py-2">
                                        <div class="text-gray-800">{{ $kpi->display_name }}</div>
                                        <div class="text-xs text-gray-500">{{ ucfirst($unit) }}@if($kpi->definition->isLowerBetter()) · menos es mejor @endif</div>
                                    </td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap">{{ $fmt($targets->get($cell)?->target, $unit) }}</td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap">{{ $fmt($result?->value, $unit) }}</td>
                                    <td class="px-3 py-2">
                                        @if($sub)
                                            <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $badge[$sub->status][1] }}">{{ $badge[$sub->status][0] }}</span>
                                            <span class="ml-1 whitespace-nowrap">{{ $fmt($sub->value, $unit) }}</span>
                                            @if($sub->status === 'rechazado' && $sub->review_note)
                                                <div class="mt-0.5 text-xs text-red-700">Motivo: {{ $sub->review_note }} ({{ $sub->reviewedBy?->name }})</div>
                                            @endif
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <input type="text" inputmode="decimal" name="values[{{ $node->id }}][{{ $kpi->kpi_definition_id }}]"
                                                   value="{{ old("values.{$node->id}.{$kpi->kpi_definition_id}") }}" @disabled($isClosed)
                                                   aria-label="{{ $who }} · {{ $kpi->display_name }}"
                                                   class="w-28 rounded-md border-gray-300 px-2 py-1 text-right text-sm focus:border-brand focus:ring-brand disabled:bg-gray-100">
                                            <input type="text" name="notes[{{ $node->id }}][{{ $kpi->kpi_definition_id }}]" maxlength="500"
                                                   value="{{ old("notes.{$node->id}.{$kpi->kpi_definition_id}") }}" @disabled($isClosed)
                                                   placeholder="Nota (opcional)" aria-label="Nota · {{ $who }} · {{ $kpi->display_name }}"
                                                   class="w-48 rounded-md border-gray-300 px-2 py-1 text-sm focus:border-brand focus:ring-brand disabled:bg-gray-100">
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>

            @unless($isClosed)
                {{-- Pegado abajo: con muchas filas el botón queda a la vista --}}
                <div class="pointer-events-none sticky bottom-4 flex justify-end">
                    <button type="submit" class="pointer-events-auto inline-flex items-center rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white shadow-lg hover:bg-brand-dark">
                        {{ $direct ? 'Guardar' : 'Mandar a validar' }}
                    </button>
                </div>
            @endunless
        </form>
    </div>
</x-layouts.vigia>
