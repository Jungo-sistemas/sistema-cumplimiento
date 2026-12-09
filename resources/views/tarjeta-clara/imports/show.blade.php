{{-- Tarjeta Clara › Detalle de una importación del Excel: cada campo que cambió (antes → después). --}}
<x-layouts.vigia :title="'Importación · ' . $section['label']">
    <x-slot name="breadcrumb">
        <span>Flujos</span>
        <span class="text-gray-400">›</span>
        <a href="{{ route('coming-soon', 'tarjeta-clara') }}" class="hover:text-brand">Tarjeta Clara</a>
        <span class="text-gray-400">›</span>
        <a href="{{ route('tarjeta-clara.imports.index') }}" class="hover:text-brand">Importaciones</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">#{{ $import->id }}</span>
    </x-slot>

    @php
        $labels = \App\Services\Clara\ClaraExcelImporter::FIELD_LABELS;
        $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->locale('es')->isoFormat('D MMM YYYY') : '—';
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold text-brand">Importación del {{ $import->created_at->locale('es')->isoFormat('D MMM YYYY, HH:mm') }}</h1>
            <p class="mt-1 text-sm text-gray-600">
                {{ $import->user?->name ?? '—' }} · {{ $import->file_name }}
                @if($import->mapping)
                    · {{ collect($import->mapping)->map(fn ($account, $label) => "$label → $account")->implode(', ') }}
                @endif
            </p>
        </div>
        <a href="{{ route('tarjeta-clara.imports.index') }}"
           class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">
            Volver al historial
        </a>
    </div>

    @if($import->error)
        <div class="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $import->error }}</div>
    @endif

    {{-- Resumen --}}
    <div class="mt-6 grid grid-cols-2 gap-4 md:grid-cols-5">
        @foreach([
            ['Filas leídas', $import->rows, 'text-gray-900'],
            ['Nuevas', $import->created_count, 'text-green-700'],
            ['Actualizadas', $import->updated_count, 'text-amber-700'],
            ['Sin cambios', $import->unchanged_count, 'text-gray-500'],
            ['IDs repetidos en el archivo', $import->duplicates_in_file, 'text-gray-500'],
        ] as [$label, $value, $color])
            <div class="rounded-2xl border border-gray-200 bg-white px-4 py-3">
                <p class="text-xs uppercase tracking-wide text-gray-500">{{ $label }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $color }}">{{ number_format($value) }}</p>
            </div>
        @endforeach
    </div>

    {{-- Filtros --}}
    <form method="GET" class="mt-6 flex flex-wrap items-end gap-3 rounded-2xl border border-gray-200 bg-white px-4 py-3 text-sm">
        <div>
            <label for="campo" class="block text-xs font-medium text-gray-500">Campo</label>
            <select id="campo" name="campo" class="mt-1 rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
                <option value="">Todos ({{ number_format($fieldCounts->sum()) }})</option>
                @foreach($fieldCounts as $field => $total)
                    <option value="{{ $field }}" @selected($filters['campo'] === $field)>{{ $labels[$field] ?? $field }} ({{ number_format($total) }})</option>
                @endforeach
            </select>
        </div>
        <div class="min-w-[16rem] flex-1">
            <label for="q" class="block text-xs font-medium text-gray-500">Buscar</label>
            <input id="q" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Comercio, titular o ID de transacción"
                   class="mt-1 w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
        </div>
        <button type="submit" class="rounded-md bg-brand px-4 py-2 font-semibold text-white hover:bg-brand-dark">Filtrar</button>
        @if($filters['campo'] || $filters['q'])
            <a href="{{ route('tarjeta-clara.imports.show', $import) }}" class="px-2 py-2 font-semibold text-gray-600 hover:underline">Limpiar</a>
        @endif
    </form>

    {{-- Cambios --}}
    <div class="mt-4 overflow-hidden rounded-2xl border border-gray-200 bg-white">
        @if($changes->isEmpty())
            <p class="px-6 py-12 text-center text-sm text-gray-500">
                {{ $fieldCounts->isEmpty() ? 'Esta importación no cambió transacciones existentes (solo agregó nuevas o todo quedó igual).' : 'Ningún cambio coincide con el filtro.' }}
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Compra</th>
                            <th class="px-4 py-3">Titular</th>
                            <th class="px-4 py-3">Campo</th>
                            <th class="px-4 py-3">Antes</th>
                            <th class="px-4 py-3">Después</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($changes as $change)
                            @php $t = $change->transaction; @endphp
                            <tr class="align-top">
                                <td class="px-4 py-3">
                                    <div class="font-medium text-gray-900">{{ $t?->merchant_name ?? '—' }}</div>
                                    <div class="text-xs text-gray-500">
                                        {{ $t?->account?->name ?? '—' }} · {{ $date($t?->operation_date) }}
                                        @if($t) · ${{ number_format((float) $t->amount_mxn, 2) }} @endif
                                    </div>
                                    <div class="font-mono text-[11px] text-gray-400">{{ $change->transaction_uuid }}</div>
                                </td>
                                <td class="px-4 py-3 text-gray-700">{{ $t?->holder_name ?? '—' }}</td>
                                <td class="px-4 py-3 font-semibold text-gray-900">{{ $labels[$change->field] ?? $change->field }}</td>
                                <td class="px-4 py-3 text-red-700"><span class="line-through decoration-red-300">{{ $change->old_value ?? 'vacío' }}</span></td>
                                <td class="px-4 py-3 text-green-700">{{ $change->new_value ?? 'vacío' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-gray-100 px-4 py-3">{{ $changes->links() }}</div>
        @endif
    </div>
</x-layouts.vigia>
