<x-layouts.vigia title="Mis hallazgos">
    <x-slot name="breadcrumb">
        <span>Auditorías</span>
        <span class="text-gray-400">›</span>
        <span class="font-medium text-gray-700">Mis hallazgos</span>
    </x-slot>

    @include('mi-espacio.partials.header', [
        'title'    => 'Mis hallazgos',
        'subtitle' => 'Lo que el auditor anotó en tus auditorías: define la causa raíz y las acciones, y luego muestra la evidencia de que se aplicaron.',
    ])

    @include('mi-espacio.partials.tabs', [
        'tabs'  => ['por-atender' => 'Por atender', 'concluidas' => 'Concluidas'],
        'route' => 'mi-espacio.findings',
    ])

    <form method="GET" action="{{ route('mi-espacio.findings') }}" class="mb-7">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <input type="search" name="q" value="{{ request('q') }}" placeholder="Buscar por punto, proceso o código..."
               class="h-14 w-full rounded-xl border-gray-200 px-4 text-[15px] focus:border-brand focus:ring-brand">
    </form>

    @if($findings->isEmpty())
        <div class="rounded-2xl border border-gray-200 bg-white p-8">
            <div class="flex flex-col items-center py-8 text-center">
                <span class="inline-flex h-12 w-12 items-center justify-center rounded-xl bg-brand-50 text-brand">
                    <x-icon name="check" class="h-5 w-5" />
                </span>
                <p class="mt-4 text-[15px] text-gray-600">
                    {{ $tab === 'por-atender' ? 'No tienes hallazgos pendientes.' : 'No hay hallazgos concluidos.' }}
                </p>
            </div>
        </div>
    @else
        <div class="space-y-4">
            @foreach($findings as $finding)
                @php
                    $regulation = $finding->audit->regulation;
                    $returned = in_array($finding->status, [\App\Models\AuditFinding::STATUS_ROOT_CAUSE_REJECTED, \App\Models\AuditFinding::STATUS_EVIDENCE_REJECTED], true);
                    $dias = $finding->daysSinceIssued();
                    // Lo que le toca hacer, con los mismos textos que la página del hallazgo.
                    $accion = match ($finding->status) {
                        \App\Models\AuditFinding::STATUS_ROOT_CAUSE_PENDING  => 'Escribir causa raíz',
                        \App\Models\AuditFinding::STATUS_ROOT_CAUSE_REJECTED => 'Corregir causa raíz',
                        \App\Models\AuditFinding::STATUS_EVIDENCE_PENDING    => 'Subir evidencia',
                        \App\Models\AuditFinding::STATUS_EVIDENCE_REJECTED   => 'Subir nueva evidencia',
                        default                                               => 'Ver',
                    };
                @endphp
                {{-- Toda la tarjeta es el enlace; el "botón" es un span con forma de botón (un <button> o un <a> no
                     pueden ir dentro de otro <a>). Procedimiento + código arriba y el título del hallazgo debajo (JD-1119). --}}
                <a href="{{ route('mi-espacio.findings.show', $finding) }}"
                   class="block rounded-2xl border bg-white p-6 transition hover:border-brand hover:shadow-sm {{ $finding->needsAuditee() ? 'border-gray-200' : 'border-gray-100' }}">
                    <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                @include('mi-espacio.partials.finding-severity', ['finding' => $finding])
                            </div>
                            <h2 class="mt-2 text-lg font-semibold text-gray-900">{{ trim(($regulation?->code ? $regulation->code . ' — ' : '') . ($regulation?->name ?? '')) ?: '—' }}</h2>
                            <p class="mt-1 text-[15px] font-medium text-gray-800">{{ $finding->point }}</p>
                            <p class="mt-1 line-clamp-2 text-[15px] text-gray-600">{{ $finding->description }}</p>
                            <p class="mt-2 text-sm text-gray-500">Auditor: {{ $finding->audit->auditor?->name ?? '—' }}</p>
                            @if($returned && $finding->latestSubmission?->review_comment)
                                <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                                    <span class="font-semibold">Observaciones del auditor:</span> {{ $finding->latestSubmission->review_comment }}
                                </p>
                            @endif
                        </div>

                        <div class="shrink-0 md:text-right">
                            @include('mi-espacio.partials.finding-status', ['finding' => $finding])
                            <p class="mt-2 text-sm text-gray-600">Días desde la emisión: {{ $dias }} {{ $dias === 1 ? 'día' : 'días' }}</p>
                            @if($tab === 'concluidas')
                                <p class="mt-2 text-sm text-gray-500">Cerrado el {{ $finding->closed_at?->format('d/m/Y') }}</p>
                            @elseif($finding->due_at)
                                <p class="mt-2 text-sm {{ $finding->isOverdue() ? 'font-semibold text-red-600' : 'text-gray-600' }}">
                                    {{ $finding->needsAuditee() ? 'Fecha límite' : 'El auditor responde a más tardar' }}: {{ $finding->due_at->format('d/m/Y') }}
                                    @if($finding->isOverdue()) · Vencido @endif
                                </p>
                            @endif
                            <span class="mt-3 inline-flex whitespace-nowrap rounded-lg border-2 border-brand px-3 py-1.5 text-sm font-semibold text-brand">{{ $accion }}</span>
                        </div>
                    </div>
                </a>
            @endforeach
        </div>
    @endif
</x-layouts.vigia>
