@use('App\Services\AuditCalendarService', 'Cal')
<x-layouts.vigia title="Calendario de auditorías">
    <x-slot name="breadcrumb">
        <span>Auditorías</span>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Calendario</span>
    </x-slot>

    @php
        $estadoColores = [
            Cal::STATUS_OVERDUE    => 'bg-red-50 text-red-700',
            Cal::STATUS_THIS_MONTH => 'bg-amber-50 text-amber-700',
            Cal::STATUS_SCHEDULED  => 'bg-brand-50 text-brand',
            Cal::STATUS_ON_TIME    => 'bg-green-50 text-green-700',
            Cal::STATUS_NO_IMPACT  => 'bg-gray-100 text-gray-600',
        ];
        $impactoColores = [
            'alto'  => ['badge' => 'bg-purple-50 text-purple-700', 'dot' => 'bg-purple-500'],
            'medio' => ['badge' => 'bg-amber-50 text-amber-700', 'dot' => 'bg-amber-400'],
            'bajo'  => ['badge' => 'bg-green-50 text-green-700', 'dot' => 'bg-green-500'],
        ];
        $sinImpacto = ['badge' => 'bg-gray-100 text-gray-600', 'dot' => 'bg-gray-400'];
        $frecuencias = config('auditorias.frecuencia_meses', []);
        $hoy = \App\Models\Audit::localNow();
    @endphp

    @include('mi-espacio.partials.header', [
        'title'    => 'Calendario de auditorías',
        'subtitle' => 'Cada cuánto se audita cada procedimiento según su impacto para evaluación, y cuándo le toca.',
    ])

    {{-- Reglas de periodicidad --}}
    <div class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach(\App\Models\Regulation::EVALUATION_IMPACTS as $key => $label)
            @if(isset($frecuencias[$key]))
                <div class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3">
                    <span class="h-3 w-3 shrink-0 rounded-full {{ $impactoColores[$key]['dot'] ?? 'bg-gray-400' }}"></span>
                    <div>
                        <div class="text-sm font-semibold text-gray-900">Impacto {{ Str::lower($label) }}</div>
                        <div class="text-sm text-gray-500">{{ Cal::frequencyLabel((int) $frecuencias[$key]) }}</div>
                    </div>
                </div>
            @endif
        @endforeach
        <div class="flex items-center gap-3 rounded-xl border border-brand/30 bg-brand-50 px-4 py-3">
            <span class="rounded-full bg-brand px-2 py-0.5 text-[11px] font-bold uppercase text-white">Nuevo</span>
            <div>
                <div class="text-sm font-semibold text-gray-900">Procedimiento nuevo</div>
                <div class="text-sm text-gray-600">Primera auditoría a los {{ Cal::firstAuditMonths() }} meses de creado, sin importar el impacto</div>
            </div>
        </div>
    </div>

    {{-- Resumen --}}
    <div class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach([
            ['Vencidas', $summary['vencidas'], 'text-red-700', route('auditorias.calendar', ['estado' => Cal::STATUS_OVERDUE])],
            ['Tocan este mes', $summary['esteMes'], 'text-amber-700', route('auditorias.calendar', ['estado' => Cal::STATUS_THIS_MONTH])],
            ['Nunca auditados', $summary['nuevos'], 'text-brand', null],
            ['Sin impacto asignado', $summary['sinImpacto'], 'text-gray-700', route('auditorias.calendar', ['impacto' => 'sin'])],
        ] as [$label, $value, $color, $url])
            @if($url)
                <a href="{{ $url }}" class="block rounded-xl border border-gray-200 bg-white px-5 py-4 hover:border-brand">
            @else
                <div class="rounded-xl border border-gray-200 bg-white px-5 py-4">
            @endif
                <div class="text-xs font-semibold uppercase tracking-wider text-gray-500">{{ $label }}</div>
                <div class="mt-1 text-3xl font-bold {{ $color }}">{{ $value }}</div>
            @if($url) </a> @else </div> @endif
        @endforeach
    </div>

    {{-- Cómo va cada auditor: lo que le toca contra lo que lleva hecho --}}
    <div class="mb-6 rounded-2xl border border-gray-200 bg-white p-4 sm:p-6">
        <h2 class="text-lg font-semibold text-gray-900">Por auditor</h2>
        <p class="mt-1 text-sm text-gray-500">Cada proceso se asigna a quien tiene su auditoría programada o, si no hay, a quien hizo la última. Haz clic en un auditor para ver solo sus procesos.</p>
        {{-- Debajo de 640 px (sm) cada auditor es una tarjeta con sus 6 números en 3 columnas: como tabla no cabe,
             solo los encabezados ya miden más que la pantalla. Desde 640 px es la tabla, con menos relleno hasta lg
             para que quepa en la tablet (800 px). --}}
        <div class="mt-4 overflow-x-auto rounded-xl border border-gray-200">
            <table class="block w-full text-left text-sm sm:table">
                <thead class="hidden bg-gray-50 text-xs font-bold uppercase tracking-wider text-gray-500 sm:table-header-group">
                <tr>
                    <th class="px-3 py-3 lg:px-4">Auditor</th>
                    <th class="px-3 py-3 text-center lg:px-4">Procesos a cargo</th>
                    <th class="px-3 py-3 text-center lg:px-4" title="Repeticiones que le tocan en los próximos 12 meses según la periodicidad de sus procesos">Le tocan (12 meses)</th>
                    <th class="px-3 py-3 text-center lg:px-4">Realizadas (último año)</th>
                    <th class="px-3 py-3 text-center lg:px-4">Programadas</th>
                    <th class="px-3 py-3 text-center lg:px-4">Este mes</th>
                    <th class="px-3 py-3 text-center lg:px-4">Vencidas</th>
                </tr>
                </thead>
                <tbody class="block divide-y sm:table-row-group">
                    @forelse($byAuditor as $a)
                        <tr @class(['grid grid-cols-3 gap-3 p-4 sm:table-row sm:p-0', 'bg-brand-50/50' => ($filters['auditor'] ?? null) === (string) $a->id])>
                            <td class="col-span-3 sm:px-3 sm:py-3 lg:px-4">
                                <a href="{{ route('auditorias.calendar', ['auditor' => $a->id] + \Illuminate\Support\Arr::except($filters, 'auditor')) }}"
                                   class="font-semibold {{ $a->id === 'sin' ? 'text-gray-500' : 'text-gray-900' }} hover:text-brand hover:underline">{{ $a->name }}</a>
                            </td>
                            <td class="text-center text-gray-700 sm:px-3 sm:py-3 lg:px-4"><span class="block text-xs font-normal text-gray-500 sm:hidden">Procesos a cargo</span>{{ $a->processes }}</td>
                            <td class="text-center text-gray-700 sm:px-3 sm:py-3 lg:px-4"><span class="block text-xs font-normal text-gray-500 sm:hidden">Le tocan (12 meses)</span>{{ $a->expected }}</td>
                            <td class="text-center text-gray-700 sm:px-3 sm:py-3 lg:px-4"><span class="block text-xs font-normal text-gray-500 sm:hidden">Realizadas (último año)</span>{{ $a->id === 'sin' ? '—' : $a->done }}</td>
                            <td class="text-center text-brand sm:px-3 sm:py-3 lg:px-4"><span class="block text-xs font-normal text-gray-500 sm:hidden">Programadas</span>{{ $a->scheduled }}</td>
                            <td class="text-center {{ $a->thisMonth ? 'font-semibold text-amber-700' : 'text-gray-400' }} sm:px-3 sm:py-3 lg:px-4"><span class="block text-xs font-normal text-gray-500 sm:hidden">Este mes</span>{{ $a->thisMonth }}</td>
                            <td class="text-center {{ $a->overdue ? 'font-semibold text-red-700' : 'text-gray-400' }} sm:px-3 sm:py-3 lg:px-4"><span class="block text-xs font-normal text-gray-500 sm:hidden">Vencidas</span>{{ $a->overdue }}</td>
                        </tr>
                    @empty
                        <tr class="block sm:table-row"><td colspan="7" class="block px-4 py-5 text-center text-gray-500 sm:table-cell">No hay auditores registrados en el grupo.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('auditorias.partials.filters', [
        'action'      => route('auditorias.calendar'),
        'placeholder' => 'Buscar por código o nombre del procedimiento...',
        'selects'     => [
            ['name' => 'auditor', 'label' => 'Auditor', 'all' => 'Todos los auditores', 'options' => $byAuditor->mapWithKeys(fn ($a) => [(string) $a->id => $a->name])->all()],
            ['name' => 'impacto', 'label' => 'Impacto', 'all' => 'Todos los impactos', 'options' => \App\Models\Regulation::EVALUATION_IMPACTS + ['sin' => 'Sin impacto']],
            ['name' => 'estado', 'label' => 'Estado', 'all' => 'Todos los estados', 'options' => collect(array_keys($estadoColores))->mapWithKeys(fn ($s) => [$s => $s])->all()],
        ],
    ])

    <div class="rounded-2xl border border-gray-200 bg-white p-4 sm:p-6">
        {{-- Con los 12 meses la tabla no cabe en ninguna pantalla y se desliza a lo ancho. La columna Procedimiento
             se queda fija a la izquierda (sticky) para saber siempre de qué renglón es cada punto; su línea derecha
             es una sombra porque el borde de una celda fija no se mueve con ella. --}}
        <div class="overflow-x-auto rounded-xl border border-gray-200">
            <table class="w-full text-left">
                <thead class="bg-gray-50 text-xs font-bold uppercase tracking-wider text-gray-500">
                <tr>
                    <th class="sticky left-0 z-10 bg-gray-50 px-4 py-4 shadow-[inset_-1px_0_0_theme(colors.gray.200)]">Procedimiento</th>
                    <th class="px-4 py-4">Auditor</th>
                    <th class="px-4 py-4">Impacto</th>
                    <th class="px-4 py-4">Periodicidad</th>
                    <th class="px-4 py-4 whitespace-nowrap">Última auditoría</th>
                    <th class="px-4 py-4 whitespace-nowrap">Próxima auditoría</th>
                    <th class="px-4 py-4">Estado</th>
                    @foreach($months as $month)
                        <th class="px-1 py-4 text-center text-[11px] {{ $month->isSameMonth($hoy) ? 'text-brand' : '' }}">
                            {{ Str::ucfirst($month->locale('es')->isoFormat('MMM')) }}<br><span class="font-normal text-gray-400">{{ $month->format('y') }}</span>
                        </th>
                    @endforeach
                </tr>
                </thead>
                <tbody class="divide-y">
                    @forelse($rows as $row)
                        @php
                            $colores = $impactoColores[$row->impact] ?? $sinImpacto;
                            $mesProgramada = $row->planned?->scheduled_at?->format('Y-m');
                        @endphp
                        <tr>
                            <td class="sticky left-0 z-10 min-w-[12rem] bg-white px-4 py-4 shadow-[inset_-1px_0_0_theme(colors.gray.200)] sm:min-w-[15rem]">
                                <a href="{{ route('processes.show', $row->regulation) }}" class="font-semibold text-gray-900 hover:text-brand hover:underline">{{ $row->regulation->code }} · {{ $row->regulation->name }}</a>
                                <div class="mt-0.5 text-sm text-gray-500">{{ $row->company ?? '—' }}</div>
                            </td>
                            <td class="px-4 py-4 whitespace-nowrap text-sm {{ $row->auditor ? 'text-gray-700' : 'text-gray-400' }}">{{ $row->auditor?->name ?? 'Sin auditor' }}</td>
                            <td class="px-4 py-4">
                                <span class="whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold {{ $colores['badge'] }}">{{ $row->impactLabel }}</span>
                            </td>
                            <td class="px-4 py-4 text-sm text-gray-700">
                                @if($row->isNew)
                                    <span class="rounded-full bg-brand px-2 py-0.5 text-[11px] font-bold uppercase text-white">Nuevo</span>
                                    <div class="mt-1 text-gray-500">1.ª a los {{ Cal::firstAuditMonths() }} meses; después {{ Str::lower(Cal::frequencyLabel($row->frequency)) }}</div>
                                @else
                                    {{ $row->ruleLabel }}
                                @endif
                            </td>
                            <td class="px-4 py-4 whitespace-nowrap text-sm text-gray-700">
                                {{ $row->lastAudit?->locale('es')->isoFormat('DD MMM YYYY') ?? 'Nunca' }}
                            </td>
                            <td class="px-4 py-4 whitespace-nowrap text-sm">
                                @if($row->nextDue)
                                    <span class="{{ $row->status === Cal::STATUS_OVERDUE ? 'font-semibold text-red-700' : 'text-gray-900' }}">{{ $row->nextDue->locale('es')->isoFormat('DD MMM YYYY') }}</span>
                                @else
                                    <span class="text-gray-500">Asigna el impacto en Procesos</span>
                                @endif
                                @if($row->planned)
                                    <div class="mt-0.5 text-xs text-brand">Programada: {{ $row->planned->scheduled_at?->locale('es')->isoFormat('DD MMM YYYY') ?? 'sin fecha' }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-4">
                                <span class="whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold {{ $estadoColores[$row->status] }}">{{ $row->status }}</span>
                            </td>
                            @foreach($months as $month)
                                @php
                                    $ym = $month->format('Y-m');
                                    $toca = in_array($ym, $row->dueMonths, true);
                                    $vencidaAqui = $toca && $row->status === Cal::STATUS_OVERDUE && $month->isSameMonth($hoy);
                                @endphp
                                <td class="px-1 py-4 text-center {{ $month->isSameMonth($hoy) ? 'bg-brand-50/40' : '' }}">
                                    @if($mesProgramada === $ym)
                                        <span title="Auditoría programada" class="inline-flex h-5 w-5 items-center justify-center rounded-full border-2 border-brand text-[10px] font-bold text-brand">P</span>
                                    @elseif($toca)
                                        <span title="{{ $vencidaAqui ? 'Vencida: pendiente de programar' : 'Le toca auditoría' }}"
                                              class="inline-block h-3.5 w-3.5 rounded-full {{ $vencidaAqui ? 'bg-red-600 ring-2 ring-red-200' : $colores['dot'] }}"></span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ 7 + $months->count() }}" class="px-4 py-6 text-center text-gray-500">{{ $filters ? 'Ningún procedimiento coincide con los filtros.' : 'No hay procedimientos para auditar.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-gray-500">
            <span class="inline-flex items-center gap-2">
                <span class="h-3.5 w-3.5 rounded-full bg-purple-500"></span><span class="h-3.5 w-3.5 rounded-full bg-amber-400"></span><span class="h-3.5 w-3.5 rounded-full bg-green-500"></span>
                Le toca (alto, medio, bajo)
            </span>
            <span class="inline-flex items-center gap-2"><span class="h-3.5 w-3.5 rounded-full bg-red-600 ring-2 ring-red-200"></span>Vencida</span>
            <span class="inline-flex items-center gap-2"><span class="inline-flex h-5 w-5 items-center justify-center rounded-full border-2 border-brand text-[10px] font-bold text-brand">P</span>Ya programada</span>
            <span>Solo procedimientos con código P-… (los demás están desactualizados).</span>
        </div>
    </div>
</x-layouts.vigia>
