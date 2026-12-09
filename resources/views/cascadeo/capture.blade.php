@use('App\Cascadeo\Services\Scorecard')

@php
    // Valor guardado → texto del input, sin ceros de más ("1250000.5", no "1250000.5000").
    $fmt = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    $hasCaptureErrors = session()->has('capture_errors');
@endphp

<x-layouts.vigia title="Captura de KPIs">
    <x-slot name="breadcrumb">
        <a href="{{ route('cascadeo.index', ['periodo' => $period]) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Captura</span>
    </x-slot>

    <div class="mx-auto max-w-[1400px] space-y-5 pb-24"
         x-data="cascadeoCapture({{ $hasCaptureErrors ? 'true' : 'false' }})">

        {{-- Encabezado --}}
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-brand">Captura de KPIs</h1>
                <p class="mt-1 text-sm text-gray-500">
                    {{ $company->name }} · {{ $periodLabel }} ·
                    {{ $view === 'metas' ? 'Metas del mes de todos los KPIs' : 'Resultados del mes de los KPIs de captura manual' }}
                </p>
            </div>
            <form method="GET" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="vista" value="{{ $view }}">
                @if($companies->count() > 1)
                    <select name="empresa" onchange="this.form.submit()" class="rounded-md border-gray-300 py-1.5 pl-3 pr-8 text-sm focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand">
                        @foreach($companies as $c)
                            <option value="{{ $c->id }}" @selected($c->id === $company->id)>{{ $c->name }}</option>
                        @endforeach
                    </select>
                @else
                    <input type="hidden" name="empresa" value="{{ $company->id }}">
                @endif
                <select name="periodo" onchange="this.form.submit()" class="rounded-md border-gray-300 py-1.5 pl-3 pr-8 text-sm focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand">
                    @foreach($periods as $value => $label)
                        <option value="{{ $value }}" @selected($value === $period)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
        </div>

        {{-- Pestañas --}}
        <div class="flex gap-1 border-b border-gray-200">
            @foreach(['resultados' => 'Resultados', 'metas' => 'Metas'] as $tab => $tabLabel)
                <a href="{{ route('cascadeo.capture.index', array_filter(['periodo' => $period, 'empresa' => $company->id, 'vista' => $tab === 'metas' ? 'metas' : null])) }}"
                   @class([
                       '-mb-px border-b-2 px-4 py-2 text-sm font-semibold',
                       'border-brand text-brand' => $view === $tab,
                       'border-transparent text-gray-500 hover:text-gray-700' => $view !== $tab,
                   ])>{{ $tabLabel }}</a>
            @endforeach
        </div>

        @if($view === 'metas')
            <div class="rounded-lg border border-brand-100 bg-brand-50 px-4 py-3 text-sm text-brand-ink">
                Aquí se define la meta del mes de cada KPI, también la de los automáticos. <strong>La meta capturada aquí manda</strong>:
                las cargas automáticas (plan del cubo, base de metas) no la cambian. Si borras una meta, la próxima carga automática pone la suya.
                Los KPIs de flujo (litros, utilidad, gasto…) se comparan contra la meta prorrateada al corte.
            </div>
        @endif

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
        @if(session('capture_warnings'))
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <p class="font-semibold">Se guardó, con estos avisos:</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    @foreach(session('capture_warnings') as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if($pending->isNotEmpty())
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <strong>{{ $pending->count() }} {{ $pending->count() === 1 ? 'real capturado por un gerente espera' : 'reales capturados por gerentes esperan' }} validación</strong>
                en {{ $periodLabel }}: van marcados en su celda.
                Si escribes un valor en esa celda (aquí o con el Excel), la captura pendiente se cierra como reemplazada y quien la capturó ve el motivo.
                <a href="{{ route('cascadeo.validations.index') }}" class="font-semibold underline">Ir a Por validar</a>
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
                          data-confirm="¿Reabrir {{ $periodLabel }} para captura?" data-confirm-button="Sí, reabrir">
                        @csrf
                        <input type="hidden" name="periodo" value="{{ $period }}">
                        <input type="hidden" name="empresa" value="{{ $company->id }}">
                        <button class="rounded-md border border-brand bg-white px-4 py-2 text-sm font-semibold text-brand hover:bg-brand-50">Reabrir mes</button>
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
                          data-confirm="¿Cerrar {{ $periodLabel }}? Ya no se podrá capturar hasta reabrirlo." data-confirm-button="Sí, cerrar">
                        @csrf
                        <input type="hidden" name="periodo" value="{{ $period }}">
                        <input type="hidden" name="empresa" value="{{ $company->id }}">
                        <button class="rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Cerrar mes</button>
                    </form>
                @endif
            </div>

            <div class="rounded-xl bg-white p-5 shadow">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Captura por Excel · {{ $year }}</h2>
                <p class="mt-2 text-sm text-gray-700">
                    Una hoja por zona (gerente y supervisores), una por región y la de dirección, de enero a diciembre.
                    Se puede bajar y subir todo, una región o una zona: solo se toca lo que trae el archivo.
                    Si una celda tiene error, no se guarda nada.
                </p>
                <form method="GET" action="{{ route('cascadeo.capture.workbook') }}" class="mt-3 flex flex-wrap items-center gap-2">
                    <input type="hidden" name="periodo" value="{{ $period }}">
                    <input type="hidden" name="empresa" value="{{ $company->id }}">
                    <select name="alcance" aria-label="Qué incluir en el Excel"
                            class="rounded-md border-gray-300 py-1.5 pl-3 pr-8 text-sm focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand">
                        <option value="todo">Todo (dirección, regiones y zonas)</option>
                        @foreach(['region' => 'Regiones', 'zona' => 'Zonas'] as $kind => $groupLabel)
                            @if(isset($scopes[$kind]))
                                <optgroup label="{{ $groupLabel }}">
                                    @foreach($scopes[$kind] as $scopeNode)
                                        <option value="{{ $kind }}:{{ $scopeNode->id }}">{{ $scopeNode->name }}</option>
                                    @endforeach
                                </optgroup>
                            @endif
                        @endforeach
                    </select>
                    <button data-no-guard class="rounded-md border border-brand bg-white px-4 py-2 text-sm font-semibold text-brand hover:bg-brand-50">Descargar Excel</button>
                </form>
                <form method="POST" action="{{ route('cascadeo.capture.workbook.import') }}" enctype="multipart/form-data"
                      class="mt-3 flex flex-wrap items-center gap-2">
                    @csrf
                    <input type="hidden" name="periodo" value="{{ $period }}">
                    <input type="hidden" name="empresa" value="{{ $company->id }}">
                    <input type="hidden" name="vista" value="{{ $view }}">
                    <input type="file" name="excel" accept=".xlsx" required
                           class="text-sm text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-brand-50 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-brand hover:file:bg-brand-100">
                    <button class="rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Subir Excel</button>
                </form>
                @error('excel')
                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                @enderror
                <p class="mt-2 text-xs text-gray-500">Los meses cerrados y los meses en que una persona no tenía la ratio se omiten con aviso.</p>
            </div>
        </div>

        {{-- Captura en pantalla --}}
        @if($sections->isEmpty())
            <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-10 text-center text-sm text-gray-500">
                No hay KPIs {{ $view === 'metas' ? '' : 'de captura manual ' }}para los niveles de {{ $company->name }}.
            </div>
        @else
            @php
                $type = $view === 'metas' ? 'meta' : 'resultado';
            @endphp
            <form method="POST" action="{{ route('cascadeo.capture.save') }}" x-ref="form"
                  @input="dirty = true" @submit="submitting = true" class="space-y-5">
                @csrf
                <input type="hidden" name="periodo" value="{{ $period }}">
                <input type="hidden" name="empresa" value="{{ $company->id }}">
                <input type="hidden" name="vista" value="{{ $view }}">
                <input type="hidden" name="redirect_to" x-ref="redirect" value="">

                @foreach($sections as $section)
                    <div class="rounded-xl bg-white shadow">
                        <div class="border-b px-5 py-3">
                            <h2 class="font-semibold text-gray-800">{{ $section['label'] }}</h2>
                            <p class="text-xs text-gray-500">
                                {{ $section['kpis']->count() }} KPIs{{ $view === 'metas' ? '' : ' manuales' }} ·
                                {{ $section['nodes']->count() }} {{ $section['nodes']->count() === 1 ? 'persona' : 'personas' }}
                            </p>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 text-xs text-gray-600">
                                    <tr>
                                        <th class="min-w-[260px] px-4 py-2 text-left font-semibold">KPI</th>
                                        @foreach($section['nodes'] as $node)
                                            <th class="border-l px-3 py-2 text-center font-semibold">
                                                {{ Scorecard::responsibleName($node) }}
                                                <div class="font-medium text-gray-400">{{ $view === 'metas' ? 'Meta' : 'Real' }}</div>
                                            </th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    @foreach($section['kpis'] as $kpi)
                                        <tr>
                                            <td class="px-4 py-2">
                                                <div class="font-medium text-gray-800">
                                                    {{ $kpi->display_name }}
                                                    @if($view === 'metas' && $kpi->source === 'auto')
                                                        <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-gray-500">resultado automático</span>
                                                    @endif
                                                </div>
                                                <div class="text-xs text-gray-500">
                                                    {{ ucfirst($kpi->definition->unit) }}
                                                    @if($kpi->target_note) · Meta de ficha: {{ $kpi->target_note }} @endif
                                                    @if($kpi->definition->isLowerBetter()) · menos es mejor @endif
                                                    @if(in_array($kpi->definition->key, config('cascadeo.kpis_acumulados', []), true))
                                                        · <strong>captura el total acumulado desde que arrancó el programa</strong>
                                                    @endif
                                                </div>
                                            </td>
                                            @foreach($section['nodes'] as $node)
                                                @php
                                                    $cell   = "{$node->id}-{$kpi->kpi_definition_id}";
                                                    $target = $targets->get($cell);
                                                    $saved  = $view === 'metas' ? ($target ? (float) $target->target : null) : $results->get($cell);
                                                    $name   = "values[{$node->id}][{$kpi->kpi_definition_id}][{$type}]";
                                                    $value  = old("values.{$node->id}.{$kpi->kpi_definition_id}.{$type}", $fmt($saved));
                                                @endphp
                                                <td class="border-l px-2 py-1.5 align-top">
                                                    <input type="text" inputmode="decimal" name="{{ $name }}" value="{{ $value }}"
                                                           aria-label="{{ Scorecard::responsibleName($node) }} · {{ $kpi->display_name }} · {{ $type }}"
                                                           @disabled($isClosed)
                                                           class="w-32 rounded-md border-gray-300 px-2 py-1 text-right text-sm focus:border-brand focus:ring-brand disabled:bg-gray-100 disabled:text-gray-500">
                                                    @if($view === 'metas' && $target)
                                                        <div class="mt-0.5 text-right text-[10px] {{ $target->origin === 'manual' ? 'text-brand' : 'text-gray-400' }}">
                                                            {{ $target->originLabel() }}
                                                        </div>
                                                    @endif
                                                    @if($sub = $pending->get($cell))
                                                        <div class="mt-0.5 w-32 rounded bg-amber-100 px-1.5 py-0.5 text-right text-[10px] font-semibold text-amber-800"
                                                             title="Capturó {{ $sub->submittedBy?->name ?? '—' }}{{ $sub->note ? ' · ' . $sub->note : '' }}. Si escribes un valor aquí, esta captura se cierra como reemplazada.">
                                                            Por validar: {{ $fmt((float) $sub->value) }}
                                                        </div>
                                                    @endif
                                                </td>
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
                            <button type="submit" class="rounded-md bg-brand px-5 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Guardar</button>
                        </div>
                    </div>
                </div>

                @unless($isClosed)
                    <div class="flex justify-end" x-show="!dirty">
                        <button type="submit" class="rounded-md bg-brand px-5 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Guardar</button>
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
                    <button type="button" @click="saveAndGo()" class="rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Guardar y salir</button>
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
