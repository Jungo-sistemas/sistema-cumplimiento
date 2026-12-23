@use('App\Cascadeo\Services\Scorecard')

@php
    $fmt = fn ($v, $unit) => $v === null ? '—' : Scorecard::format((float) $v, $unit);
    $mes = fn (int $y, int $m) => ucfirst(\Carbon\Carbon::create($y, $m, 1)->locale('es')->translatedFormat('F Y'));
@endphp

<x-layouts.vigia title="Por validar">
    <x-slot name="breadcrumb">
        <a href="{{ route('cascadeo.index') }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Por validar</span>
    </x-slot>

    <div class="mx-auto max-w-[1200px] space-y-5 pb-16" x-data="{ all: false }">
        <div>
            <h1 class="text-2xl font-semibold text-brand">Por validar</h1>
            <p class="mt-1 text-sm text-gray-500">
                Reales capturados por gerentes y responsables. Cuentan en la boleta hasta que los validas;
                al validar, la zona, la región y la dirección se vuelven a sumar.
            </p>
        </div>

        @if(session('capture_errors'))
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <ul class="list-disc space-y-0.5 pl-5">
                    @foreach(session('capture_errors') as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('cascadeo.validations.decide') }}" class="overflow-hidden rounded-xl bg-white shadow">
            @csrf
            @if($pending->isEmpty())
                <p class="px-5 py-6 text-sm text-gray-500">No hay capturas pendientes. Todo al día.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-xs text-gray-500">
                            <tr>
                                <th class="px-3 py-2"><input type="checkbox" aria-label="Marcar todas" x-model="all" @change="$root.querySelectorAll('input[name=\'validar[]\']').forEach(i => i.checked = all)"></th>
                                <th class="px-3 py-2 text-left font-semibold">Mes</th>
                                <th class="px-3 py-2 text-left font-semibold">Quién / nivel</th>
                                <th class="px-3 py-2 text-left font-semibold">KPI</th>
                                <th class="px-3 py-2 text-right font-semibold">Capturado</th>
                                <th class="px-3 py-2 text-left font-semibold">Capturó</th>
                                <th class="px-3 py-2 text-left font-semibold">Rechazar</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($pending as $s)
                                <tr>
                                    <td class="px-3 py-2 text-center"><input type="checkbox" name="validar[]" value="{{ $s->id }}" aria-label="Validar"></td>
                                    <td class="px-3 py-2 whitespace-nowrap">{{ $mes($s->year, $s->month) }}</td>
                                    <td class="px-3 py-2">
                                        <div class="font-medium text-gray-800">{{ Scorecard::responsibleName($s->node) }}</div>
                                        <div class="text-xs text-gray-500">{{ Scorecard::levelWithPlace($s->node) }}</div>
                                    </td>
                                    <td class="px-3 py-2">{{ $s->definition->name }}</td>
                                    <td class="px-3 py-2 text-right font-semibold">{{ $fmt($s->value, $s->definition->unit) }}</td>
                                    <td class="px-3 py-2">
                                        {{ $s->submittedBy?->name ?? '—' }}
                                        <div class="text-xs text-gray-500">{{ $s->updated_at->format('d/m/Y H:i') }}</div>
                                        @if($s->note)
                                            <div class="text-xs text-gray-600">"{{ $s->note }}"</div>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2">
                                        <div class="flex items-center gap-2">
                                            <input type="text" name="motivo[{{ $s->id }}]" maxlength="500" placeholder="Motivo" aria-label="Motivo del rechazo"
                                                   class="w-40 rounded-md border-gray-300 px-2 py-1 text-sm focus:border-brand focus:ring-brand">
                                            <button type="submit" name="rechazar" value="{{ $s->id }}" class="text-sm font-semibold text-red-700 hover:underline">Rechazar</button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="flex items-center justify-between border-t px-5 py-3">
                    <span class="text-sm text-gray-500">{{ $pending->count() }} pendientes</span>
                    <button type="submit" class="inline-flex items-center rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">
                        Validar las marcadas
                    </button>
                </div>
            @endif
        </form>

        @if($recent->isNotEmpty())
            <div class="overflow-hidden rounded-xl bg-white shadow">
                <h2 class="border-b px-5 py-3 text-sm font-semibold uppercase tracking-wide text-gray-500">Lo último que revisaste</h2>
                <ul class="divide-y divide-gray-100 text-sm">
                    @foreach($recent as $s)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-2">
                            <span>{{ $mes($s->year, $s->month) }} · {{ Scorecard::responsibleName($s->node) }} · {{ $s->definition->name }}: <strong>{{ $fmt($s->value, $s->definition->unit) }}</strong></span>
                            <span class="text-xs {{ $s->status === 'validado' ? 'text-green-700' : 'text-red-700' }}">
                                {{ $s->status === 'validado' ? 'Validado' : 'Rechazado: ' . $s->review_note }} · {{ $s->reviewed_at?->format('d/m/Y H:i') }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</x-layouts.vigia>
