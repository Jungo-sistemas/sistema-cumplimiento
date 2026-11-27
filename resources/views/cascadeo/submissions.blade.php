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

        <form method="POST" action="{{ route('cascadeo.submissions.store', ['periodo' => $period]) }}" class="space-y-5">
            @csrf
            @foreach($capturable as $entry)
                @php $node = $entry['node']; @endphp
                <div class="overflow-hidden rounded-xl bg-white shadow">
                    <div class="border-b px-5 py-3">
                        <h2 class="font-semibold text-gray-800">{{ Scorecard::responsibleName($node) }}</h2>
                        <p class="text-xs text-gray-500">{{ Scorecard::levelWithPlace($node) }}</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="bg-gray-50 text-xs text-gray-500">
                                <tr>
                                    <th class="px-4 py-2 text-left font-semibold">KPI</th>
                                    <th class="px-3 py-2 text-right font-semibold">Meta</th>
                                    <th class="px-3 py-2 text-right font-semibold">Real validado</th>
                                    <th class="px-3 py-2 text-left font-semibold">Última captura</th>
                                    <th class="px-3 py-2 text-left font-semibold">Capturar</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($entry['kpis'] as $kpi)
                                    @php
                                        $cell   = "{$node->id}-{$kpi->kpi_definition_id}";
                                        $unit   = $kpi->definition->unit;
                                        $sub    = $submissions->get($cell);
                                        $result = $results->get($cell);
                                    @endphp
                                    <tr>
                                        <td class="px-4 py-2">
                                            <div class="font-medium text-gray-800">{{ $kpi->display_name }}</div>
                                            <div class="text-xs text-gray-500">
                                                {{ ucfirst($unit) }}@if($kpi->definition->isLowerBetter()) · menos es mejor @endif
                                                · 0 es cero (no lo dejes vacío si fue cero)
                                            </div>
                                        </td>
                                        <td class="px-3 py-2 text-right">{{ $fmt($targets->get($cell)?->target, $unit) }}</td>
                                        <td class="px-3 py-2 text-right">{{ $fmt($result?->value, $unit) }}</td>
                                        <td class="px-3 py-2">
                                            @if($sub)
                                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $badge[$sub->status][1] }}">{{ $badge[$sub->status][0] }}</span>
                                                <span class="ml-1">{{ $fmt($sub->value, $unit) }}</span>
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
                                                       aria-label="{{ Scorecard::responsibleName($node) }} · {{ $kpi->display_name }}"
                                                       class="w-28 rounded-md border-gray-300 px-2 py-1 text-right text-sm focus:border-brand focus:ring-brand disabled:bg-gray-100">
                                                <input type="text" name="notes[{{ $node->id }}][{{ $kpi->kpi_definition_id }}]" maxlength="500"
                                                       value="{{ old("notes.{$node->id}.{$kpi->kpi_definition_id}") }}" @disabled($isClosed)
                                                       placeholder="Nota (opcional)" aria-label="Nota"
                                                       class="w-48 rounded-md border-gray-300 px-2 py-1 text-sm focus:border-brand focus:ring-brand disabled:bg-gray-100">
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach

            @unless($isClosed)
                <div class="flex justify-end">
                    <button type="submit" class="inline-flex items-center rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">
                        {{ $direct ? 'Guardar' : 'Mandar a validar' }}
                    </button>
                </div>
            @endunless
        </form>
    </div>
</x-layouts.vigia>
