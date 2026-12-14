@use('App\Models\Audit')
<x-layouts.vigia title="Auditorías">
    <x-slot name="breadcrumb">
        <span>Auditorías</span>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Auditorías</span>
    </x-slot>

    @php
        $colores = [
            Audit::STAGE_UNSCHEDULED => 'bg-gray-100 text-gray-700',
            Audit::STAGE_SCHEDULED   => 'bg-brand-50 text-brand',
            Audit::STAGE_READY       => 'bg-blue-50 text-blue-700',
            Audit::STAGE_CAPTURE     => 'bg-amber-50 text-amber-700',
            Audit::STAGE_DONE        => 'bg-green-50 text-green-700',
        ];
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        @include('mi-espacio.partials.header', [
            'title'    => 'Auditorías',
            'subtitle' => 'Programa la fecha, captura y califica el checklist durante la llamada de Microsoft Teams.',
        ])
        @if($canCreate)
            {{-- mb-8: cuando baja abajo del título (pantallas angostas) no queda pegado a las pestañas. --}}
            <button type="button" @click="$dispatch('nueva-auditoria')"
                    class="mb-8 rounded-lg bg-brand px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-dark">Programar auditoría</button>
        @endif
    </div>

    @if($errors->any())
        <div class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <div class="mb-7 flex gap-6 border-b border-gray-200">
        @foreach(['ejecucion' => 'En ejecución', 'finalizadas' => 'Finalizadas'] as $key => $label)
            <a href="{{ route('auditorias.audits.index', ['tab' => $key] + $filters) }}"
                class="-mb-px border-b-2 pb-3 text-base font-semibold {{ $tab === $key ? 'border-brand text-brand' : 'border-transparent text-gray-500 hover:text-gray-700' }}">{{ $label }}</a>
        @endforeach
    </div>

    @include('auditorias.partials.filters', [
        'action'      => route('auditorias.audits.index'),
        'placeholder' => 'Buscar por procedimiento o persona auditada...',
        'selects'     => array_merge(
            auth()->user()->isAdmin() && $auditors->isNotEmpty()
                ? [['name' => 'auditor', 'label' => 'Auditor', 'all' => 'Todos los auditores', 'options' => $auditors->pluck('name', 'id')->all()]]
                : [],
            $tab === 'ejecucion'
                ? [['name' => 'estado', 'label' => 'Estado', 'all' => 'Todos los estados', 'options' => collect([Audit::STAGE_UNSCHEDULED, Audit::STAGE_SCHEDULED, Audit::STAGE_READY, Audit::STAGE_CAPTURE])->mapWithKeys(fn ($s) => [$s => $s])->all()]]
                : [],
        ),
    ])

    @if($tab === 'ejecucion' && ! empty($filters['poca_anticipacion']))
        <div class="mb-5 flex flex-wrap items-center gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <span>Mostrando las programadas con menos de {{ Audit::minNoticeHours() }} horas de anticipación que todavía no se hacen.</span>
            <a href="{{ route('auditorias.audits.index', \Illuminate\Support\Arr::except($filters, 'poca_anticipacion')) }}" class="font-semibold text-amber-900 underline">Ver todas</a>
        </div>
    @endif

    <div class="rounded-2xl border border-gray-200 bg-white p-4 sm:p-8">
        <div class="overflow-x-auto rounded-xl border border-gray-200">
            {{-- Debajo de 1024 px (tablet en vertical) cada renglón se vuelve una tarjeta: sus datos uno debajo
                 del otro y los botones abajo, siempre a la vista. Desde 1024 px (lg) es la tabla de siempre. --}}
            <table class="block w-full text-left lg:table">
                <thead class="hidden bg-gray-50 text-xs font-bold uppercase tracking-wider text-gray-500 lg:table-header-group">
                <tr>
                    <th class="px-4 py-5">Procedimiento</th>
                    <th class="px-4 py-5">Persona auditada</th>
                    <th class="px-4 py-5">Estado</th>
                    <th class="px-4 py-5">Calificación</th>
                    <th class="px-4 py-5"></th>
                </tr>
                </thead>
                <tbody class="block divide-y lg:table-row-group">
                    @forelse($rows as $audit)
                        @php $stage = $audit->auditorStage(); @endphp
                        <tr class="flex flex-wrap items-center gap-x-4 gap-y-3 p-4 lg:table-row lg:p-0">
                            <td class="w-full lg:w-auto lg:px-4 lg:py-5">
                                <div class="font-semibold text-gray-900">{{ $audit->regulation?->code ? $audit->regulation->code . ' · ' : '' }}{{ $audit->regulation?->name }}</div>
                                <div class="mt-1 text-sm text-gray-500">
                                    {{ $audit->company?->procesos_name ?? $audit->company?->name }} · {{ $tab === 'finalizadas' ? $audit->shortDateLabel() : ($audit->scheduledLabel() ?? 'Sin fecha') }}
                                    @if(auth()->user()->isAdmin() && $audit->auditor) · Auditor: {{ $audit->auditor->name }}@endif
                                </div>
                            </td>
                            <td class="w-full text-gray-700 lg:w-auto lg:px-4 lg:py-5"><span class="text-gray-500 lg:hidden">Persona auditada:</span> {{ $audit->auditees->pluck('name')->join(', ') }}</td>
                            <td class="lg:px-4 lg:py-5">
                                <span class="whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold {{ $colores[$stage] }}">{{ $stage }}</span>
                                @if($stage === Audit::STAGE_SCHEDULED && $audit->notice_sent_at)
                                    <div class="mt-1 text-xs text-gray-500">Auditados avisados</div>
                                @endif
                                @if($tab === 'ejecucion' && $audit->short_notice_at && ! $audit->started_at)
                                    <div class="mt-1.5"><span class="whitespace-nowrap rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Menos de {{ Audit::minNoticeHours() }} h de aviso</span></div>
                                @endif
                            </td>
                            {{-- En tarjeta, la calificación solo sale cuando ya hay una. --}}
                            <td @class(['hidden lg:table-cell' => blank($audit->result), 'text-gray-700 lg:px-4 lg:py-5'])><span class="text-gray-500 lg:hidden">Calificación:</span> {{ filled($audit->result) ? $audit->result : '—' }}</td>
                            <td class="w-full lg:w-auto lg:px-4 lg:py-5 lg:text-right">
                                {{-- flex-wrap: si no caben en una línea (de 1024 a ~1150 px), bajan en vez de quedar cortados. --}}
                                <div class="flex flex-wrap gap-2 lg:justify-end">
                                    @if($tab === 'ejecucion' && $audit->isRunBy(auth()->user()) && $audit->canStart())
                                        @include('auditorias.partials.start-button', ['audit' => $audit, 'size' => 'sm'])
                                    @endif
                                    @if($tab === 'ejecucion' && $audit->isRunBy(auth()->user()) && ! $audit->started_at)
                                        <button type="button"
                                                @click="$dispatch('programar-fecha', @js(['url' => route('auditorias.audits.schedule', $audit), 'proceso' => $audit->regulation?->name, 'auditados' => $audit->auditees->pluck('name')->join(', '), 'actual' => $audit->scheduledLabel(), 'fecha' => $audit->scheduled_at?->toDateString(), 'hora' => $audit->scheduled_at?->format('H:i')]))"
                                                class="whitespace-nowrap rounded-lg border-2 border-gray-300 px-3 py-1.5 text-sm font-semibold text-brand-ink hover:bg-gray-50">{{ $audit->scheduled_at ? 'Reprogramar' : 'Poner fecha' }}</button>
                                    @endif
                                    <a href="{{ $tab === 'finalizadas' ? route('auditorias.audits.result', $audit) : route('auditorias.audits.checklist', $audit) }}"
                                       class="whitespace-nowrap inline-flex rounded-lg border-2 border-brand px-3 py-1.5 text-sm font-semibold text-brand hover:bg-brand-50">{{ $tab === 'finalizadas' ? 'Ver resultado' : ($stage === Audit::STAGE_CAPTURE && $audit->isRunBy(auth()->user()) ? 'Capturar checklist' : 'Consultar') }}</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr class="block lg:table-row">
                            <td colspan="5" class="block px-4 py-6 text-center text-gray-500 lg:table-cell">{{ $filters ? 'Ninguna auditoría coincide con los filtros.' : 'No hay auditorías en esta pestaña.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('auditorias.partials.reschedule-modal')
    @if($canCreate)
        @include('auditorias.partials.new-audit-modal')
    @endif
</x-layouts.vigia>
