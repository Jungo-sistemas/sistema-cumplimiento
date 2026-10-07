<x-layouts.vigia title="Cascadeo de objetivos">
    <x-slot name="breadcrumb">
        <span class="text-gray-600">Cumplimiento</span>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Cascadeo de objetivos</span>
    </x-slot>

    <div class="max-w-4xl mx-auto py-8 px-4 sm:px-6 lg:px-8">
        <div class="mb-6">
            <h1 class="text-2xl font-bold text-[#1A428A]">Cascadeo de objetivos</h1>
            <p class="text-sm text-gray-500 mt-1">
                Tus KPIs del periodo, con meta, cumplimiento y palancas.
            </p>
        </div>

        {{-- Temporal: la pantalla de supervisor se construye en un bloque posterior. Mientras,
             se lista lo que el usuario puede ver para validar el árbol y los permisos. --}}
        <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-6">
            <p class="text-base font-semibold text-gray-700">Módulo en construcción</p>
            <p class="mt-1 text-sm text-gray-500">Aquí aparecerán tus KPIs. Por ahora, esta es la parte de la organización que puedes ver:</p>

            @if($visibleNodes->isEmpty())
                <p class="mt-4 text-sm text-yellow-700">No tienes ningún nodo asignado en el Cascadeo.</p>
            @else
                <table class="mt-4 w-full text-sm">
                    <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                        <tr>
                            <th class="px-3 py-2 text-left font-medium">Nivel</th>
                            <th class="px-3 py-2 text-left font-medium">Nodo</th>
                            <th class="px-3 py-2 text-left font-medium">Depende de</th>
                            <th class="px-3 py-2 text-left font-medium">Responsable</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($visibleNodes as $node)
                            <tr>
                                <td class="px-3 py-2 text-gray-600">
                                    {{ ucfirst($node->kind) }}@if($node->segment) · {{ strtoupper($node->segment) }}@endif
                                </td>
                                <td class="px-3 py-2 font-medium text-gray-800">{{ $node->name }}</td>
                                <td class="px-3 py-2 text-gray-500">{{ $node->parent?->name ?? '—' }}</td>
                                <td class="px-3 py-2 text-gray-500">{{ $node->users->pluck('name')->join(', ') ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</x-layouts.vigia>
