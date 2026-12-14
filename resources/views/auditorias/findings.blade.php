@use('App\Http\Controllers\AuditorController')
<x-layouts.vigia title="Hallazgos · Auditorías">
    <x-slot name="breadcrumb">
        <span>Auditorías</span>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Hallazgos</span>
    </x-slot>

    @php
        $severidades = AuditorController::SEVERITY_COLORS;
        $seguimientos = AuditorController::TRACKING_COLORS;
    @endphp

    @include('mi-espacio.partials.header', [
        'title'    => 'Hallazgos',
        'subtitle' => 'Causas raíz, acciones y evidencias de cada hallazgo en un solo seguimiento.',
    ])

    @if($errors->any())
        <div class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <div class="mb-7 flex flex-wrap gap-6 border-b border-gray-200">
        @foreach(AuditorController::FINDING_TABS as $key => $label)
            <a href="{{ route('auditorias.findings.index', ['tab' => $key] + $filters) }}"
                class="-mb-px border-b-2 pb-3 text-base font-semibold {{ $tab === $key ? 'border-brand text-brand' : 'border-transparent text-gray-500 hover:text-gray-700' }}">{{ $label }}</a>
        @endforeach
    </div>

    @include('auditorias.partials.filters', [
        'action'      => route('auditorias.findings.index'),
        'placeholder' => 'Buscar por código, título o responsable...',
        // En las pestañas de revisión el seguimiento ya está dado.
        'selects'     => $tab === 'todos'
            ? [['name' => 'seguimiento', 'label' => 'Seguimiento', 'all' => 'Todo el seguimiento', 'options' => AuditorController::TRACKING_FILTERS]]
            : [],
    ])

    <div class="rounded-2xl border border-gray-200 bg-white p-4 sm:p-8">
        <div class="overflow-x-auto rounded-xl border border-gray-200">
            {{-- Como la lista de Auditorías, pero cambia en 1280 px (xl) y no en 1024: con "Causa raíz por revisar"
                 y el botón "Revisar causa raíz" la tabla mide ~880 px y a 1024 el botón quedaba cortado. Debajo de
                 1280 cada hallazgo es una tarjeta con su botón siempre a la vista; desde 1280 es la tabla de siempre. --}}
            <table class="block w-full text-left xl:table">
                <thead class="hidden bg-gray-50 text-xs font-bold uppercase tracking-wider text-gray-500 xl:table-header-group">
                    <tr>
                        <th class="px-4 py-5">Hallazgo</th>
                        <th class="px-4 py-5">Responsable</th>
                        <th class="px-4 py-5">Clasificación</th>
                        <th class="px-4 py-5">Seguimiento</th>
                        <th class="px-4 py-5">Plazo de la etapa</th>
                        <th class="px-4 py-5"></th>
                    </tr>
                </thead>
                <tbody class="block divide-y xl:table-row-group">
                    @forelse($rows as $finding)
                        @php $h = $payloads[$finding->id]; @endphp
                        <tr class="flex flex-wrap items-center gap-x-4 gap-y-3 p-4 xl:table-row xl:p-0">
                            <td class="w-full xl:w-auto xl:px-4 xl:py-5">
                                <div class="font-semibold text-gray-900">{{ $h['titulo'] }}</div>
                                <div class="mt-1 text-sm text-gray-500">{{ $h['empresa'] }} · {{ $h['codigo'] }}</div>
                            </td>
                            <td class="w-full text-gray-700 xl:w-auto xl:px-4 xl:py-5"><span class="text-gray-500 xl:hidden">Responsable:</span> {{ $h['responsable'] }}</td>
                            <td class="xl:px-4 xl:py-5">
                                <span class="whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold {{ $severidades[$h['severidad']] ?? 'bg-gray-100 text-gray-700' }}">{{ $h['severidad'] }}</span>
                            </td>
                            <td class="xl:px-4 xl:py-5">
                                <span class="whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold {{ $seguimientos[$h['seguimiento']] ?? 'bg-gray-100 text-gray-700' }}">{{ $h['seguimiento'] }}</span>
                            </td>
                            {{-- En tarjeta: "Plazo de la etapa: 15 dic 2026 [Vencido]" en una línea, y sin plazo no sale nada. --}}
                            <td @class(['hidden xl:table-cell' => ! $h['plazo'], 'w-full whitespace-nowrap xl:w-auto xl:px-4 xl:py-5'])>
                                @if($h['plazo'])
                                    <div class="inline {{ $h['vencido'] ? 'font-semibold text-red-700' : 'text-gray-700' }} xl:block"><span class="font-normal text-gray-500 xl:hidden">Plazo de la etapa:</span> {{ $h['plazo'] }}</div>
                                    @if($h['vencido'])
                                        <span class="ml-2 inline-flex rounded-full bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-700 xl:ml-0 xl:mt-1">Vencido</span>
                                    @endif
                                @else
                                    <span class="text-gray-500">—</span>
                                @endif
                            </td>
                            <td class="w-full xl:w-auto xl:px-4 xl:py-5 xl:text-right">
                                <button type="button" @click="$dispatch('abrir-hallazgo', @js($h))" class="whitespace-nowrap inline-flex rounded-lg border-2 border-brand px-3 py-1.5 text-sm font-semibold text-brand hover:bg-brand-50">{{ ['causa' => 'Revisar causa raíz', 'evidencia' => 'Revisar evidencia'][$h['revision']] ?? 'Abrir' }}</button>
                            </td>
                        </tr>
                    @empty
                        <tr class="block xl:table-row">
                            <td colspan="6" class="block px-4 py-6 text-center text-gray-500 xl:table-cell">{{ $filters ? 'Ningún hallazgo coincide con los filtros.' : 'No hay hallazgos en esta pestaña.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('auditorias.partials.finding-detail-modal')
</x-layouts.vigia>
