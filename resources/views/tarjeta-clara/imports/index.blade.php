{{-- Tarjeta Clara › Historial de importaciones del Excel (solo administradores). --}}
<x-layouts.vigia :title="'Importaciones · ' . $section['label']">
    <x-slot name="breadcrumb">
        <span>Flujos</span>
        <span class="text-gray-400">›</span>
        <a href="{{ route('coming-soon', 'tarjeta-clara') }}" class="hover:text-brand">Tarjeta Clara</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Importaciones</span>
    </x-slot>

    @php
        $statusPill = [
            'ok'      => ['bg-green-50 text-green-700', 'Terminada'],
            'error'   => ['bg-red-50 text-red-700', 'Con error'],
            'running' => ['bg-amber-50 text-amber-800', 'En proceso'],
        ];
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold text-brand">Historial de importaciones</h1>
            <p class="mt-1 text-sm text-gray-600">Quién subió cada Excel de Clara, cuándo y qué cambió.</p>
        </div>
        <a href="{{ route('coming-soon', 'tarjeta-clara') }}"
           class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">
            Volver al tablero
        </a>
    </div>

    <div class="mt-6 overflow-hidden rounded-2xl border border-gray-200 bg-white">
        @if($imports->isEmpty())
            <p class="px-6 py-12 text-center text-sm text-gray-500">Todavía no se ha importado ningún archivo.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Fecha</th>
                            <th class="px-4 py-3">Subió</th>
                            <th class="px-4 py-3">Archivo</th>
                            <th class="px-4 py-3">Empresas</th>
                            <th class="px-4 py-3 text-right">Nuevas</th>
                            <th class="px-4 py-3 text-right">Actualizadas</th>
                            <th class="px-4 py-3 text-right">Sin cambios</th>
                            <th class="px-4 py-3">Estado</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($imports as $import)
                            @php [$pillClass, $pillLabel] = $statusPill[$import->status] ?? $statusPill['running']; @endphp
                            <tr class="hover:bg-gray-50">
                                <td class="whitespace-nowrap px-4 py-3 text-gray-700">{{ $import->created_at->locale('es')->isoFormat('D MMM YYYY, HH:mm') }}</td>
                                <td class="px-4 py-3 text-gray-900">{{ $import->user?->name ?? '—' }}</td>
                                <td class="max-w-xs truncate px-4 py-3 text-gray-700" title="{{ $import->file_name }}">{{ $import->file_name }}</td>
                                <td class="px-4 py-3 text-gray-600">{{ collect($import->mapping)->unique()->implode(', ') ?: '—' }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ number_format($import->created_count) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums font-semibold {{ $import->updated_count ? 'text-amber-700' : '' }}">{{ number_format($import->updated_count) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums text-gray-500">{{ number_format($import->unchanged_count) }}</td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $pillClass }}" @if($import->error) title="{{ $import->error }}" @endif>{{ $pillLabel }}</span>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <a href="{{ route('tarjeta-clara.imports.show', $import) }}" class="font-semibold text-brand hover:underline">Ver cambios</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-gray-100 px-4 py-3">{{ $imports->links() }}</div>
        @endif
    </div>
</x-layouts.vigia>
