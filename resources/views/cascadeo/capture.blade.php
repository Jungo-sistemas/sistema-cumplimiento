@use('App\Application\Cascadeo\Scorecard')

@php
    // Valor guardado → texto del input, sin ceros de más ("1250000.5", no "1250000.5000").
    $fmt = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    $hasCaptureErrors = session()->has('capture_errors');
@endphp

<x-layouts.vigia title="Captura de objetivos">
    <x-slot name="breadcrumb">
        <span class="text-gray-600">Cumplimiento</span>
        <span class="text-gray-400">›</span>
        <a href="{{ route('cascadeo.index', ['periodo' => $period]) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Captura</span>
    </x-slot>

    <div class="mx-auto max-w-[1400px] space-y-5 pb-24"
         x-data="cascadeoCapture({{ $hasCaptureErrors ? 'true' : 'false' }})">

        {{-- Encabezado --}}
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold text-[#1A428A]">Captura de objetivos</h1>
                <p class="mt-1 text-sm text-gray-500">
                    {{ $company->name }} · {{ $periodLabel }} · Metas y resultados de los KPIs de captura manual
                </p>
            </div>
            <form method="GET" class="flex flex-wrap items-center gap-2">
                @if($companies->count() > 1)
                    <select name="empresa" onchange="this.form.submit()" class="rounded-md border-gray-300 text-sm">
                        @foreach($companies as $c)
                            <option value="{{ $c->id }}" @selected($c->id === $company->id)>{{ $c->name }}</option>
                        @endforeach
                    </select>
                @else
                    <input type="hidden" name="empresa" value="{{ $company->id }}">
                @endif
                <select name="periodo" onchange="this.form.submit()" class="rounded-md border-gray-300 text-sm">
                    @foreach($periods as $value => $label)
                        <option value="{{ $value }}" @selected($value === $period)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
        </div>

        {{-- Mensajes --}}
        @if(session('error'))
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>
        @endif
        @if($hasCaptureErrors)
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <p class="font-semibold">No se guardó nada:</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    @foreach(session('capture_errors') as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Estado del mes + plantilla --}}
        <div class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-xl bg-white p-5 shadow">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Estado del mes</h2>
                @if($isClosed)
                    <p class="mt-2 text-sm text-gray-700">
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">Cerrado</span>
                        por {{ $closure->closedBy?->name ?? '—' }} el {{ $closure->closed_at->format('d/m/Y H:i') }}.
                        No se puede capturar ni subir plantilla para este mes.
                    </p>
                    <form method="POST" action="{{ route('cascadeo.capture.reopen') }}" class="mt-3"
                          onsubmit="return confirm('¿Reabrir {{ $periodLabel }} para captura?')">
                        @csrf
                        <input type="hidden" name="periodo" value="{{ $period }}">
                        <input type="hidden" name="empresa" value="{{ $company->id }}">
                        <button class="rounded-md border border-[#1A428A] px-4 py-2 text-sm font-semibold text-[#1A428A] hover:bg-blue-50">Reabrir mes</button>
                    </form>
                @else
                    <p class="mt-2 text-sm text-gray-700">
                        <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-bold text-green-800">Abierto</span>
                        @if($closure?->reopened_at)
                            Reabierto por {{ $closure->reopenedBy?->name ?? '—' }} el {{ $closure->reopened_at->format('d/m/Y H:i') }}.
                        @endif
                        Al cerrarlo, nadie podrá capturar este mes hasta reabrirlo. Las cargas desde los cubos sí se siguen recibiendo.
                    </p>
                    <form method="POST" action="{{ route('cascadeo.capture.close') }}" class="mt-3"
                          onsubmit="return confirm('¿Cerrar {{ $periodLabel }}? Ya no se podrá capturar hasta reabrirlo.')">
                        @csrf
                        <input type="hidden" name="periodo" value="{{ $period }}">
                        <input type="hidden" name="empresa" value="{{ $company->id }}">
                        <button class="rounded-md bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">Cerrar mes</button>
                    </form>
                @endif
            </div>

            <div class="rounded-xl bg-white p-5 shadow">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Captura por plantilla (Excel)</h2>
                <p class="mt-2 text-sm text-gray-700">
                    Descarga la plantilla, llena la columna <strong>valor</strong> y súbela. Las filas vacías se omiten.
                    Si una sola fila tiene error, no se guarda nada.
                </p>
                <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                    <a data-no-guard href="{{ route('cascadeo.capture.template', ['periodo' => $period, 'empresa' => $company->id]) }}"
                       class="font-semibold text-[#1A428A] hover:underline">Descargar plantilla (KPIs manuales)</a>
                    <a data-no-guard href="{{ route('cascadeo.capture.template', ['periodo' => $period, 'empresa' => $company->id, 'todos' => 1]) }}"
                       class="text-gray-500 hover:underline">Incluir también los automáticos</a>
                </div>
                @unless($isClosed)
                    <form method="POST" action="{{ route('cascadeo.capture.import') }}" enctype="multipart/form-data"
                          class="mt-3 flex flex-wrap items-center gap-2">
                        @csrf
                        <input type="hidden" name="periodo" value="{{ $period }}">
                        <input type="hidden" name="empresa" value="{{ $company->id }}">
                        <input type="file" name="archivo" accept=".csv,text/csv" required class="text-sm">
                        <button class="rounded-md bg-[#1A428A] px-4 py-2 text-sm font-semibold text-white hover:bg-[#15366f]">Subir plantilla</button>
                    </form>
                    @error('archivo')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                @endunless
            </div>
        </div>

        {{-- Captura en pantalla --}}
        @if($sections->isEmpty())
            <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-10 text-center text-sm text-gray-500">
                No hay KPIs de captura manual para los niveles de {{ $company->name }}.
            </div>
        @else
            <form method="POST" action="{{ route('cascadeo.capture.save') }}" x-ref="form"
                  @input="dirty = true" @submit="submitting = true" class="space-y-5">
                @csrf
                <input type="hidden" name="periodo" value="{{ $period }}">
                <input type="hidden" name="empresa" value="{{ $company->id }}">
                <input type="hidden" name="redirect_to" x-ref="redirect" value="">

                @foreach($sections as $section)
                    <div class="rounded-xl bg-white shadow">
                        <div class="border-b px-5 py-3">
                            <h2 class="font-semibold text-gray-800">{{ $section['label'] }}</h2>
                            <p class="text-xs text-gray-500">{{ $section['kpis']->count() }} KPIs manuales · {{ $section['nodes']->count() }} {{ $section['nodes']->count() === 1 ? 'persona' : 'personas' }}</p>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 text-xs text-gray-600">
                                    <tr>
                                        <th rowspan="2" class="min-w-[260px] px-4 py-2 text-left font-semibold">KPI</th>
                                        @foreach($section['nodes'] as $node)
                                            <th colspan="2" class="border-l px-3 py-2 text-center font-semibold">{{ Scorecard::responsibleName($node) }}</th>
                                        @endforeach
                                    </tr>
                                    <tr>
                                        @foreach($section['nodes'] as $node)
                                            <th class="border-l px-3 py-1 text-center font-medium">Meta</th>
                                            <th class="px-3 py-1 text-center font-medium">Real</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    @foreach($section['kpis'] as $kpi)
                                        <tr>
                                            <td class="px-4 py-2">
                                                <div class="font-medium text-gray-800">{{ $kpi->display_name }}</div>
                                                <div class="text-xs text-gray-500">
                                                    {{ ucfirst($kpi->definition->unit) }}
                                                    @if($kpi->target_note) · Meta de ficha: {{ $kpi->target_note }} @endif
                                                    @if($kpi->definition->isLowerBetter()) · menos es mejor @endif
                                                </div>
                                            </td>
                                            @foreach($section['nodes'] as $node)
                                                @foreach(['meta' => $targets, 'resultado' => $results] as $type => $saved)
                                                    @php
                                                        $name  = "values[{$node->id}][{$kpi->kpi_definition_id}][{$type}]";
                                                        $dot   = "values.{$node->id}.{$kpi->kpi_definition_id}.{$type}";
                                                        $value = old($dot, $fmt($saved->get("{$node->id}-{$kpi->kpi_definition_id}")));
                                                    @endphp
                                                    <td class="{{ $type === 'meta' ? 'border-l' : '' }} px-2 py-1.5">
                                                        <input type="text" inputmode="decimal" name="{{ $name }}" value="{{ $value }}"
                                                               aria-label="{{ Scorecard::responsibleName($node) }} · {{ $kpi->display_name }} · {{ $type }}"
                                                               @disabled($isClosed)
                                                               class="w-28 rounded-md border-gray-300 px-2 py-1 text-right text-sm disabled:bg-gray-100 disabled:text-gray-500">
                                                    </td>
                                                @endforeach
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endforeach

                {{-- Barra de cambios sin guardar --}}
                <div x-show="dirty" x-transition style="display:none"
                     class="fixed inset-x-0 bottom-0 z-40 border-t bg-white/95 px-4 py-3 shadow-lg backdrop-blur">
                    <div class="mx-auto flex max-w-[1400px] items-center justify-between gap-3">
                        <span class="text-sm font-medium text-amber-700">Tienes cambios sin guardar.</span>
                        <div class="flex gap-2">
                            <button type="button" @click="discard()" class="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Descartar</button>
                            <button type="submit" class="rounded-md bg-[#1A428A] px-5 py-2 text-sm font-semibold text-white hover:bg-[#15366f]">Guardar</button>
                        </div>
                    </div>
                </div>

                @unless($isClosed)
                    <div class="flex justify-end" x-show="!dirty">
                        <button type="submit" class="rounded-md bg-[#1A428A] px-5 py-2 text-sm font-semibold text-white hover:bg-[#15366f]">Guardar</button>
                    </div>
                @endunless
            </form>
        @endif

        {{-- Aviso al salir con cambios sin guardar --}}
        <div x-show="pendingHref" x-transition.opacity style="display:none"
             class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4">
            <div class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl" @click.outside="pendingHref = null">
                <h3 class="text-lg font-semibold text-gray-800">Tienes cambios sin guardar</h3>
                <p class="mt-2 text-sm text-gray-600">¿Quieres guardarlos antes de salir de la captura?</p>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button type="button" @click="pendingHref = null" class="rounded-md px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Seguir editando</button>
                    <button type="button" @click="discardAndGo()" class="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Descartar y salir</button>
                    <button type="button" @click="saveAndGo()" class="rounded-md bg-[#1A428A] px-4 py-2 text-sm font-semibold text-white hover:bg-[#15366f]">Guardar y salir</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        function cascadeoCapture(startDirty) {
            return {
                // Si el guardado anterior falló, el formulario trae lo que se había escrito: sigue "sucio".
                dirty: startDirty,
                submitting: false,
                pendingHref: null,

                init() {
                    window.addEventListener('beforeunload', (e) => {
                        if (this.dirty && !this.submitting) {
                            e.preventDefault();
                            e.returnValue = '';
                        }
                    });

                    // Enlaces internos: en vez del aviso genérico del navegador, ofrecer guardar o descartar.
                    document.addEventListener('click', (e) => {
                        const link = e.target.closest('a[href]');
                        if (!link || !this.dirty || link.target === '_blank' || link.hasAttribute('data-no-guard')) {
                            return;
                        }
                        e.preventDefault();
                        this.pendingHref = link.href;
                    }, true);
                },

                saveAndGo() {
                    this.$refs.redirect.value = this.pendingHref;
                    this.submitting = true;
                    this.$refs.form.submit();
                },

                discardAndGo() {
                    this.dirty = false;
                    window.location.href = this.pendingHref;
                },

                discard() {
                    this.dirty = false;
                    window.location.reload();
                },
            };
        }
    </script>
</x-layouts.vigia>
