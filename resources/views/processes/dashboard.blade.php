<x-layouts.vigia title="Indicadores de procesos">
    <x-slot name="breadcrumb">
        <span class="text-gray-700 font-medium">Indicadores de procesos</span>
    </x-slot>

    @php
        $stageColors = [
            'liberado' => '#22a33a',
            'flujo'    => '#1fa08a',
            'revision' => '#3b82f6',
            'obsoleto' => '#6b7280',
        ];
        $stageLabels = \App\Services\ProcessIndicatorsService::STAGES;
        $pct = fn (int $n) => $tracked > 0 ? (int) round($n * 100 / $tracked) : 0;
        $hasFilters = $filters['company_id'] || $filters['persona'] || $filters['q'] !== '';
        // Liga del tablero conservando los filtros, cambiando solo los que se pasen.
        $dashUrl = fn (array $changes = []) => route('processes.dashboard', array_filter(array_merge([
            'persona'    => $filters['persona'],
            'company_id' => $filters['company_id'],
            'q'          => $filters['q'] !== '' ? $filters['q'] : null,
        ], $changes)));
        [$greenMax, $yellowMax] = $thresholds;
        $maxCompany = max(1, $byCompany->max('total') ?? 0);
        $fecha = fn ($date) => $date?->locale('es')->isoFormat('DD MMM YY');
    @endphp

    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold text-brand">Indicadores de procesos</h1>
                <p class="text-sm text-gray-500">Estado de los procedimientos de las empresas que administras. Los anexos no se cuentan.</p>
            </div>
        </div>

        {{-- FILTROS --}}
        {{-- Persona y Empresa: se escribe y salen sugerencias (Tom Select); al elegir o quitar, se filtra. --}}
        <form method="GET" action="{{ route('processes.dashboard') }}"
              x-data
              x-init="$nextTick(() => {
                  // Personas: son de todas las empresas, así que la lista sale hasta escribir 2 letras.
                  initPersonPicker($refs.persona, { multiple: false, minChars: 2, placeholder: 'Escribe al menos 2 letras del nombre…' })
                      ?.on('change', () => $root.submit());
                  initPersonPicker($refs.empresa, { multiple: false, placeholder: 'Escribe para buscar una empresa…' })
                      ?.on('change', () => $root.submit());
              })"
              class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm md:grid-cols-[1fr_1fr_2fr_auto] md:items-end">
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-500">Persona</label>
                <select name="persona" x-ref="persona" class="w-full text-sm">
                    <option value="">Todas las personas</option>
                    @foreach($people as $person)
                        <option value="{{ $person['id'] }}" @selected($filters['persona'] === $person['id'])>{{ $person['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-500">Empresa</label>
                <select name="company_id" x-ref="empresa" class="w-full text-sm">
                    <option value="">Todas las empresas</option>
                    @foreach($companies as $company)
                        <option value="{{ $company->id }}" @selected($filters['company_id'] === $company->id)>{{ $company->procesos_name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-500">Procedimiento</label>
                <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Código o nombre…" autocomplete="off"
                       class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Buscar</button>
                @if($hasFilters)
                    <a href="{{ route('processes.dashboard') }}" class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Limpiar</a>
                @endif
            </div>
        </form>

        {{-- TARJETAS --}}
        <div class="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-5" data-tour="dashboard-summary">
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="h-2.5 w-2.5 rounded-full" style="background:{{ $stageColors['liberado'] }}"></span>Liberados</p>
                <p class="mt-3 text-3xl font-bold" style="color:{{ $stageColors['liberado'] }}">{{ $counts['liberado'] }}</p>
                <p class="mt-1 text-xs font-medium text-green-700">{{ $pct($counts['liberado']) }}% de los {{ $tracked }} en seguimiento</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="h-2.5 w-2.5 rounded-full" style="background:{{ $stageColors['flujo'] }}"></span>Flujo de aprobación</p>
                <p class="mt-3 text-3xl font-bold text-gray-800">{{ $counts['flujo'] }}</p>
                <p @class(['mt-1 text-xs font-medium', 'text-red-600' => $overdue > 0, 'text-gray-500' => $overdue === 0])>
                    {{ $overdue > 0 ? "{$overdue} fuera de plazo" : 'Todos en plazo' }}
                </p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="h-2.5 w-2.5 rounded-full" style="background:{{ $stageColors['revision'] }}"></span>En revisión / Análisis</p>
                <p class="mt-3 text-3xl font-bold text-gray-800">{{ $counts['revision'] }}</p>
                <p class="mt-1 text-xs text-gray-500">rechazados o en preparación, sin enviar a aprobar</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-600"><span class="h-2.5 w-2.5 rounded-full" style="background:{{ $stageColors['obsoleto'] }}"></span>Obsoletos</p>
                <p class="mt-3 text-3xl font-bold text-gray-800">{{ $counts['obsoleto'] }}</p>
                <p class="mt-1 text-xs text-gray-500">dados de baja</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <p class="flex items-center gap-2 text-sm font-medium text-gray-600">
                    <svg class="h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    Fuera de plazo
                </p>
                <p @class(['mt-3 text-3xl font-bold', 'text-red-600' => $overdue > 0, 'text-gray-800' => $overdue === 0])>{{ $overdue }}</p>
                <p class="mt-1 text-xs text-gray-500">más de {{ $plazo }} días en flujo de autorización</p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-[2fr_3fr]">
            {{-- ESTADO DE PROCEDIMIENTOS --}}
            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold text-gray-800">Estado de procedimientos</h2>
                <p class="mt-0.5 text-xs text-gray-500">
                    {{ $tracked }} en seguimiento de un universo de {{ $universe }}
                    @if($untracked) · {{ $untracked }} en pausa (desactualizados) o sin documento no se cuentan @endif
                </p>

                <div class="relative mx-auto my-6 h-44 w-44">
                    <svg viewBox="0 0 42 42" class="h-full w-full -rotate-90">
                        <circle cx="21" cy="21" r="15.9155" fill="none" stroke="#e5e7eb" stroke-width="6"/>
                        @php $offset = 0; @endphp
                        @foreach(\App\Services\ProcessIndicatorsService::TRACKED as $stage)
                            @php $share = $tracked > 0 ? $counts[$stage] * 100 / $tracked : 0; @endphp
                            @if($share > 0)
                                <circle cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $stageColors[$stage] }}" stroke-width="6"
                                        stroke-dasharray="{{ $share }} {{ 100 - $share }}" stroke-dashoffset="{{ -$offset }}"/>
                                @php $offset += $share; @endphp
                            @endif
                        @endforeach
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-3xl font-bold text-gray-800">{{ $pct($counts['liberado']) }}%</span>
                        <span class="text-xs text-gray-500">liberados</span>
                    </div>
                </div>

                <ul class="space-y-2.5 text-sm">
                    @foreach(\App\Services\ProcessIndicatorsService::TRACKED as $stage)
                        <li class="flex items-center gap-2">
                            <span class="h-2.5 w-2.5 rounded-full" style="background:{{ $stageColors[$stage] }}"></span>
                            <span class="flex-1 text-gray-700">{{ $stageLabels[$stage] }}</span>
                            <span class="w-10 text-right font-semibold text-gray-800">{{ $counts[$stage] }}</span>
                            <span class="w-12 text-right text-gray-500">{{ $pct($counts[$stage]) }}%</span>
                        </li>
                    @endforeach
                </ul>
            </div>

            {{-- PENDIENTES POR AUTORIZAR --}}
            <div class="flex flex-col rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold text-gray-800">Pendientes por autorizar</h2>
                <p class="mt-0.5 text-xs text-gray-500">
                    {{ $inFlow->count() }} {{ $inFlow->count() === 1 ? 'procedimiento' : 'procedimientos' }} en flujo de autorización
                    @if($overdue) · <span class="font-semibold text-red-600">{{ $overdue }} fuera de plazo</span> @endif
                    @if($noFlowDate) · {{ $noFlowDate }} sin fecha de envío @endif
                </p>

                @if($inFlow->isEmpty())
                    <p class="mt-6 rounded-lg border border-dashed border-gray-200 px-4 py-10 text-center text-sm text-gray-500">No hay procedimientos esperando autorización.</p>
                @else
                    <div class="mt-3 max-h-[26rem] overflow-y-auto">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 bg-white text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                <tr class="border-b border-gray-200">
                                    <th class="py-2 pr-3">Procedimiento</th>
                                    <th class="py-2 pr-3">Autoriza</th>
                                    <th class="py-2 pr-3">Enviado</th>
                                    <th class="py-2 pr-3 text-right">Días sin autorizar</th>
                                    <th class="py-2 text-right">Estado</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($inFlow as $doc)
                                    <tr class="align-top">
                                        <td class="py-3 pr-3">
                                            <a href="{{ route('processes.flow', $doc['id']) }}" class="hover:text-brand">
                                                @if($doc['code'])<span class="font-semibold text-gray-800">{{ $doc['code'] }}</span> · @endif
                                                <span class="text-gray-700">{{ $doc['name'] }}</span>
                                            </a>
                                            <p class="mt-0.5 text-xs text-gray-500">
                                                {{ $doc['company'] }}
                                                @if($doc['followers']) · Seguimiento: {{ implode(', ', $doc['followers']) }} @endif
                                            </p>
                                        </td>
                                        <td class="py-3 pr-3 text-gray-700">{{ $doc['approvers'] ? implode(', ', $doc['approvers']) : '—' }}</td>
                                        <td class="whitespace-nowrap py-3 pr-3 text-gray-600">{{ $fecha($doc['flow_start']) ?? '—' }}</td>
                                        <td class="py-3 pr-3 text-right font-semibold text-gray-800">{{ $doc['flow_days'] ?? '—' }}</td>
                                        <td class="whitespace-nowrap py-3 text-right">
                                            @if($doc['flow_days'] === null)
                                                <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600">Sin fecha</span>
                                            @elseif($doc['flow_days'] > $plazo)
                                                <span class="rounded-full bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-600">+{{ $doc['flow_days'] - $plazo }} días</span>
                                            @else
                                                <span class="rounded-full bg-green-50 px-2.5 py-1 text-xs font-semibold text-green-700">En plazo</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            {{-- POR EMPRESA --}}
            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold text-gray-800">Procedimientos por empresa</h2>
                <p class="mt-0.5 text-xs text-gray-500">Total y cuántos van liberados · clic para filtrar</p>
                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600">
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-[#22a33a]"></span>Liberados</span>
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-[#3b7cb8]"></span>En curso</span>
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-gray-400"></span>En pausa</span>
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-gray-600"></span>Obsoletos</span>
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-gray-200"></span>Sin iniciar</span>
                </div>

                <div class="mt-4 space-y-1">
                    @foreach($byCompany as $row)
                        @php $selected = $filters['company_id'] === $row['id']; @endphp
                        <a href="{{ $dashUrl(['company_id' => $selected ? null : $row['id']]) }}"
                           title="{{ $row['liberado'] }} liberados · {{ $row['curso'] }} en curso · {{ $row['pausa'] }} en pausa · {{ $row['obsoleto'] }} obsoletos · {{ $row['sin_iniciar'] }} sin iniciar"
                           @class(['grid grid-cols-[minmax(0,10rem)_1fr_auto_auto] items-center gap-3 rounded-md px-2 py-1.5 text-sm hover:bg-gray-50', 'bg-brand-50 ring-1 ring-brand' => $selected])>
                            <span @class(['truncate font-medium', 'text-gray-800' => $row['total'] > 0, 'text-gray-400' => $row['total'] === 0])>{{ $row['name'] }}</span>
                            <span class="flex h-2.5 overflow-hidden rounded-full" style="width: {{ max(2, $row['total'] * 100 / $maxCompany) }}%">
                                @if($row['total'] > 0)
                                    @foreach(['liberado' => '#22a33a', 'curso' => '#3b7cb8', 'pausa' => '#9ca3af', 'obsoleto' => '#4b5563', 'sin_iniciar' => '#e5e7eb'] as $key => $color)
                                        @if($row[$key] > 0)<span style="width: {{ $row[$key] * 100 / $row['total'] }}%; background: {{ $color }}"></span>@endif
                                    @endforeach
                                @else
                                    <span class="w-full bg-gray-100"></span>
                                @endif
                            </span>
                            <span class="w-12 text-right text-xs text-gray-500">{{ $row['liberado'] }} lib.</span>
                            <span class="w-8 text-right font-semibold text-gray-800">{{ $row['total'] }}</span>
                        </a>
                    @endforeach
                </div>
            </div>

            {{-- ABIERTOS POR PERSONA --}}
            <div class="flex flex-col rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold text-gray-800">Procedimientos abiertos por persona</h2>
                <p class="mt-0.5 text-xs text-gray-500">
                    {{ $open }} sin liberar · en flujo, quien debe autorizar; si no, quien da seguimiento · días desde que se envió o se empezó a trabajar · clic para ver cada procedimiento
                </p>
                <div class="mt-3 flex flex-wrap gap-x-4 text-xs text-gray-600">
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-green-600"></span>≤ {{ $greenMax }} d</span>
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-amber-500"></span>{{ $greenMax + 1 }}–{{ $yellowMax }} d</span>
                    <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-red-600"></span>+{{ $yellowMax }} d</span>
                </div>

                @if($byPerson->isEmpty())
                    <p class="mt-6 rounded-lg border border-dashed border-gray-200 px-4 py-10 text-center text-sm text-gray-500">No hay procedimientos abiertos.</p>
                @else
                    <div class="mt-3 max-h-[30rem] overflow-y-auto">
                        <div class="sticky top-0 grid grid-cols-[1fr_3rem_6rem_4rem_4.5rem] gap-3 border-b border-gray-200 bg-white py-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
                            <span>Persona</span><span class="text-right">Docs</span><span>Antigüedad</span><span class="text-right">Prom.</span><span class="text-right">Máx.</span>
                        </div>
                        @foreach($byPerson as $person)
                            <div x-data="{ open: false }" class="border-b border-gray-100">
                                <button type="button" @click="open = ! open"
                                        class="grid w-full grid-cols-[1fr_3rem_6rem_4rem_4.5rem] items-center gap-3 py-2.5 text-left text-sm hover:bg-gray-50">
                                    <span class="flex min-w-0 items-center gap-1.5 font-medium text-gray-800">
                                        <svg class="h-3.5 w-3.5 shrink-0 text-gray-400 transition" :class="open && 'rotate-90'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                                        <span class="truncate">{{ $person['name'] }}</span>
                                    </span>
                                    <span class="text-right font-semibold text-gray-800">{{ $person['count'] }}</span>
                                    <span class="flex h-2 overflow-hidden rounded-full bg-gray-100">
                                        @foreach(['green' => 'bg-green-600', 'yellow' => 'bg-amber-500', 'red' => 'bg-red-600'] as $key => $class)
                                            @if($person[$key] > 0)<span class="{{ $class }}" style="width: {{ $person[$key] * 100 / $person['count'] }}%"></span>@endif
                                        @endforeach
                                    </span>
                                    <span class="text-right text-gray-600">{{ $person['avg'] }} d</span>
                                    <span class="text-right">
                                        <span @class([
                                            'rounded-full px-2 py-0.5 text-xs font-semibold',
                                            'bg-green-50 text-green-700' => $person['max'] <= $greenMax,
                                            'bg-amber-50 text-amber-700' => $person['max'] > $greenMax && $person['max'] <= $yellowMax,
                                            'bg-red-50 text-red-600' => $person['max'] > $yellowMax,
                                        ])>{{ $person['max'] }} d</span>
                                    </span>
                                </button>
                                <ul x-show="open" x-cloak class="mb-2 ml-5 space-y-1 border-l border-gray-200 pl-3">
                                    @foreach($person['docs'] as $doc)
                                        <li class="flex items-center justify-between gap-3 text-xs">
                                            <a href="{{ route($doc['stage'] === 'flujo' ? 'processes.flow' : 'processes.show', $doc['id']) }}" class="min-w-0 truncate text-gray-700 hover:text-brand">
                                                @if($doc['code'])<span class="font-semibold">{{ $doc['code'] }}</span> · @endif{{ $doc['name'] }}
                                                <span class="text-gray-400">· {{ $doc['company'] }} · {{ $stageLabels[$doc['stage']] }}</span>
                                            </a>
                                            <span class="shrink-0 text-gray-500">{{ $doc['open_days'] }} d</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        {{-- PENDIENTES DE MI APROBACIÓN --}}
        @if($pendingApprovals->isNotEmpty())
            <div class="rounded-xl border border-red-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold text-[#DB0000]">Requieren tu aprobación ({{ $pendingApprovals->count() }})</h2>
                <div class="mt-3 divide-y divide-gray-100">
                    @foreach($pendingApprovals as $approval)
                        <div class="flex items-center justify-between gap-4 py-3">
                            <div class="min-w-0">
                                <p class="truncate font-medium text-gray-800">{{ $approval->regulation?->name ?? '—' }}</p>
                                <p class="text-xs text-gray-500">
                                    {{ $approval->regulation?->company?->procesos_name ?? '—' }}
                                    @if($approval->regulation?->processType) · {{ $approval->regulation->processType->name }} @endif
                                    · Paso {{ $approval->step_number }}
                                </p>
                            </div>
                            <a href="{{ route('processes.show', $approval->regulation) }}" class="shrink-0 text-sm font-medium text-brand hover:underline">Revisar</a>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</x-layouts.vigia>
