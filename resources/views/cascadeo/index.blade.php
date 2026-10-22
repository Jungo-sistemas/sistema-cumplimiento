@use('App\Cascadeo\Services\Scorecard')

@php
    $node    = $card['node'];
    $items   = $card['items'];
    $title   = Scorecard::responsibleName($node);
    $level   = Scorecard::levelLabel($node);
    $objCount = $items->pluck('objective')->filter()->unique()->count();
    $attention = $items->whereIn('status.color', ['gold', 'red'])->count();
    $statusIcon = ['green' => 'check', 'gold' => 'warning', 'red' => 'x', 'none' => 'dash'];
    // Parámetros que se conservan al navegar (periodo y vista mensual / anual)
    $q = array_filter(['periodo' => $period, 'vista' => $vista]);
    $mes = fn (int $m) => ucfirst(rtrim(\Carbon\Carbon::create(2000, $m, 1)->locale('es')->translatedFormat('M'), '.'));
    $selectedMonth = (int) substr($period, 5, 2);
    $span = $selectedMonth > 1 ? "{$mes(1)}–{$mes($selectedMonth)}" : $mes(1);
@endphp

<x-layouts.vigia title="Cascadeo de objetivos">
    <x-slot name="breadcrumb">
        <span class="text-gray-600">Cumplimiento</span>
        <span class="text-gray-400">›</span>
        <a href="{{ route('cascadeo.index', $q) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        @foreach($trail as $crumb)
            <span class="text-gray-400">›</span>
            @if($loop->last)
                <span class="text-gray-700 font-medium">{{ $crumb->name }}</span>
            @else
                <a href="{{ route('cascadeo.show', [$crumb] + $q) }}" class="text-gray-600 hover:underline">{{ $crumb->name }}</a>
            @endif
        @endforeach
    </x-slot>

    {{-- Estilos del prototipo (cascadeo_objetivos_mdi.html), con prefijo cs- para no chocar con el resto del sistema. --}}
    <style>
        .cs{--cs-purple:#270052;--cs-purple-2:#5A008A;--cs-purple-3:#F4ECFA;--cs-purple-4:#8A22D8;--cs-gold:#FDB515;--cs-ink:#292929;--cs-text:#2F2F32;--cs-muted:#6D6D6D;--cs-muted-2:#A7A7AD;--cs-line:#E8E8EA;--cs-bg:#F8F8FA;--cs-danger:#dc2626;--cs-danger-bg:#fee2e2;--cs-success:#15803d;--cs-success-bg:#dcfce7;--cs-gold-bg:#fff4d6;--cs-gold-text:#8a5a00;color:var(--cs-text);}
        .cs .cs-title{font-size:28px;letter-spacing:-.03em;font-weight:800;margin:0 0 4px;color:var(--cs-purple);}
        .cs .cs-subtitle{font-size:14px;color:var(--cs-muted);margin:0;}
        .cs .cs-head{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:24px;flex-wrap:wrap;}
        .cs .cs-head-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center;}
        .cs .cs-select{border-radius:100px;border:1.5px solid var(--cs-line);background:#fff;font-size:13px;font-weight:700;padding:7px 34px 7px 14px;color:var(--cs-text);}
        .cs .cs-btn{display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:700;padding:8px 14px;border-radius:10px;background:#fff;color:var(--cs-purple-2);border:1.5px solid var(--cs-purple-4);}
        .cs .cs-btn:hover{background:var(--cs-purple-3);}
        .cs .cs-metrics{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:24px;}
        @media (max-width:1100px){.cs .cs-metrics{grid-template-columns:repeat(2,1fr);}}
        @media (max-width:560px){.cs .cs-metrics{grid-template-columns:1fr;}}
        .cs .cs-metric{background:#fff;border-radius:14px;border:1px solid var(--cs-line);padding:16px 18px;display:flex;flex-direction:column;gap:8px;}
        .cs .cs-metric-top{display:flex;align-items:center;justify-content:space-between;gap:10px;}
        .cs .cs-metric-label{font-size:12.5px;font-weight:700;color:var(--cs-muted);}
        .cs .cs-metric-num{font-size:26px;font-weight:800;letter-spacing:-.02em;color:var(--cs-purple);line-height:1;}
        .cs .cs-metric-foot{font-size:11.5px;color:var(--cs-muted);}
        .cs .cs-metric-icon{width:38px;height:38px;border-radius:11px;display:flex;align-items:center;justify-content:center;flex-shrink:0;background:var(--cs-purple-3);color:var(--cs-purple-2);}
        .cs .cs-card{background:#fff;border-radius:20px;border:1px solid var(--cs-line);padding:22px;}
        .cs .cs-section{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;gap:10px;flex-wrap:wrap;}
        .cs .cs-section-title{font-size:13px;font-weight:800;letter-spacing:.02em;text-transform:uppercase;color:var(--cs-muted);}
        .cs .cs-legend{display:flex;gap:16px;flex-wrap:wrap;font-size:12.5px;font-weight:700;margin-bottom:14px;}
        .cs .cs-legend .dot{width:9px;height:9px;border-radius:3px;display:inline-block;margin-right:6px;vertical-align:-1px;}
        .cs .cs-notice{display:flex;gap:10px;align-items:flex-start;background:var(--cs-purple-3);color:var(--cs-purple-2);border-radius:12px;padding:12px 14px;font-size:13px;margin-bottom:14px;}
        .cs .cs-table-wrap{border:1px solid var(--cs-line);border-radius:14px;overflow:hidden;}
        .cs .cs-table-scroll{overflow-x:auto;}
        .cs .cs-table{width:100%;border-collapse:collapse;font-size:13.5px;min-width:640px;}
        .cs .cs-table thead th{text-align:left;font-size:11.5px;text-transform:uppercase;letter-spacing:.04em;font-weight:800;padding:12px 16px;white-space:nowrap;}
        .cs .cs-kpi-table thead th{background:var(--cs-purple);color:#fff;}
        .cs .cs-sub-table thead th{background:var(--cs-bg);color:var(--cs-muted);border-bottom:1px solid var(--cs-line);}
        .cs .cs-table tbody td{padding:13px 16px;border-bottom:1px solid var(--cs-line);vertical-align:middle;}
        .cs .cs-table .num{text-align:right;font-variant-numeric:tabular-nums;}
        .cs .cs-row{cursor:pointer;transition:background .1s;}
        .cs .cs-row:hover{background:var(--cs-purple-3);}
        .cs .cs-expand{width:40px;padding-left:16px !important;padding-right:6px !important;}
        .cs .cs-expand-btn{width:24px;height:24px;border-radius:7px;border:1.5px solid var(--cs-purple-4);background:var(--cs-purple-3);color:var(--cs-purple-2);display:inline-flex;align-items:center;justify-content:center;}
        .cs .cs-kpi-name{display:flex;align-items:center;gap:8px;font-weight:700;color:var(--cs-ink);}
        .cs .cs-obj-tag{display:inline-block;font-size:10.5px;font-weight:800;color:var(--cs-purple-2);background:var(--cs-purple-3);padding:2px 8px;border-radius:100px;white-space:nowrap;}
        .cs .cs-tbd{color:var(--cs-muted-2);font-style:italic;}
        .cs .cs-src-tag{display:inline-block;font-size:10.5px;font-weight:700;color:var(--cs-muted);background:var(--cs-line);padding:2px 8px;border-radius:100px;white-space:nowrap;}
        .cs .cs-detail-grid{display:grid;grid-template-columns:2fr 1fr 1fr;gap:20px;margin-bottom:16px;}
        @media (max-width:780px){.cs .cs-detail-grid{grid-template-columns:1fr;}}
        .cs .cs-detail td{background:var(--cs-bg);padding:14px 20px 16px 54px;}
        .cs .cs-label-upper{display:block;font-size:12px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--cs-muted-2);margin-bottom:6px;}
        .cs .cs-levers{margin:0 0 16px;padding-left:18px;list-style:disc;font-size:13.5px;line-height:1.6;}
        .cs .cs-cumpl{font-weight:800;white-space:nowrap;}
        .cs .cs-cumpl-inner{display:inline-flex;align-items:center;gap:6px;}
        .cs .cs-cumpl-label{font-size:10.5px;font-weight:700;opacity:.82;margin-top:2px;}
        .cs .cs-green{background:var(--cs-success-bg);color:var(--cs-success);}
        .cs .cs-gold{background:var(--cs-gold-bg);color:var(--cs-gold-text);}
        .cs .cs-red{background:var(--cs-danger-bg);color:var(--cs-danger);}
        .cs .cs-none{background:var(--cs-bg);color:var(--cs-muted);}
        .cs .cs-pill{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:800;padding:5px 11px;border-radius:100px;white-space:nowrap;align-self:flex-start;}
        .cs .cs-level-tag{display:inline-flex;font-size:11.5px;font-weight:800;padding:4px 10px;border-radius:100px;white-space:nowrap;background:var(--cs-purple-3);color:var(--cs-purple-2);}
        .cs .cs-initial{border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:800;flex-shrink:0;width:30px;height:30px;font-size:12px;background:var(--cs-purple-3);color:var(--cs-purple-2);}
        .cs .cs-btn-detail{display:inline-flex;padding:7px 16px;border-radius:100px;background:var(--cs-purple-3);color:var(--cs-purple-2);font-weight:700;font-size:12.5px;white-space:nowrap;}
        .cs .cs-btn-detail:hover{background:var(--cs-purple-2);color:#fff;}
        .cs .cs-switch{display:inline-flex;padding:3px;border-radius:100px;background:var(--cs-purple-3);border:1.5px solid var(--cs-line);}
        .cs .cs-switch a{padding:5px 16px;border-radius:100px;font-size:12.5px;font-weight:800;color:var(--cs-purple-2);}
        .cs .cs-switch a.on{background:var(--cs-purple-2);color:#fff;}
        .cs .cs-agg-note{font-size:11px;font-weight:600;color:var(--cs-muted);margin-top:2px;}
        .cs .cs-lever{background:#fff;border:1px solid var(--cs-line);border-radius:12px;padding:12px 14px;}
        .cs .cs-lever-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;}
        .cs .cs-lever-sum{display:flex;gap:14px;flex-wrap:wrap;font-size:13px;color:var(--cs-muted);margin-top:2px;}
        .cs .cs-lever-sum strong{color:var(--cs-purple-2);}
    </style>

    <div class="cs mx-auto max-w-[1200px] py-6">

        {{-- Encabezado --}}
        <div class="cs-head">
            <div class="min-w-[220px] flex-1">
                <h1 class="cs-title">{{ $title }}</h1>
                <p class="cs-subtitle">
                    {{ $level }}@if($node->name !== $title) · {{ $node->name }}@endif ·
                    @if($annual)
                        <strong>Vista anual</strong>: acumulado {{ $span }} {{ substr($period, 0, 4) }}
                    @else
                        Periodo evaluado: {{ $periodLabel }}
                    @endif
                </p>
            </div>
            <div class="cs-head-actions">
                @unless($isRoot)
                    <a href="{{ route('cascadeo.index', $q) }}" class="cs-btn">
                        <x-cascadeo.icon name="arrow-left" />Volver a mi panel
                    </a>
                @endunless
                <div class="flex flex-col items-end gap-2">
                    <form method="GET">
                        @if($vista)
                            <input type="hidden" name="vista" value="{{ $vista }}">
                        @endif
                        <label for="periodo" class="sr-only">Periodo</label>
                        <select id="periodo" name="periodo" class="cs-select" onchange="this.form.submit()">
                            @foreach($periods as $value => $label)
                                <option value="{{ $value }}" @selected($value === $period)>Periodo: {{ $label }}</option>
                            @endforeach
                        </select>
                    </form>
                    {{-- Switch Mensual / Anual: anual = acumulado de enero al mes elegido --}}
                    <div class="cs-switch" role="group" aria-label="Vista mensual o anual">
                        <a href="{{ request()->fullUrlWithQuery(['vista' => null]) }}" @class(['on' => ! $annual]) @if(! $annual) aria-current="true" @endif>Mensual</a>
                        <a href="{{ request()->fullUrlWithQuery(['vista' => 'anual']) }}" @class(['on' => $annual]) @if($annual) aria-current="true" @endif>Anual</a>
                    </div>
                </div>
            </div>
        </div>

        {{-- Resumen --}}
        <div class="cs-metrics">
            <div class="cs-metric">
                <div class="cs-metric-top">
                    <span class="cs-metric-label">Cumplimiento general ponderado</span>
                    <div class="cs-metric-icon"><x-cascadeo.icon name="gauge" class="h-5 w-5" /></div>
                </div>
                <div class="cs-metric-num">{{ $card['total'] !== null ? number_format($card['total'], 1) . '%' : '—' }}</div>
                <span class="cs-pill cs-{{ $card['status']['color'] }}">
                    <x-cascadeo.icon :name="$statusIcon[$card['status']['color']]" />{{ $card['status']['label'] }}
                </span>
            </div>
            <div class="cs-metric">
                <div class="cs-metric-top">
                    <span class="cs-metric-label">KPI por estado (verde·naranja·rojo)</span>
                    <div class="cs-metric-icon"><x-cascadeo.icon name="check" class="h-5 w-5" /></div>
                </div>
                <div class="flex items-center gap-4 text-[22px] font-extrabold">
                    <span style="color:var(--cs-success)">{{ $card['counts']['green'] }}</span>
                    <span style="color:var(--cs-gold-text)">{{ $card['counts']['gold'] }}</span>
                    <span style="color:var(--cs-danger)">{{ $card['counts']['red'] }}</span>
                </div>
                <div class="cs-metric-foot">
                    {{ $items->count() }} KPI en total @if($card['counts']['none'] > 0) · {{ $card['counts']['none'] }} sin datos @endif
                </div>
            </div>
            <div class="cs-metric">
                <div class="cs-metric-top">
                    <span class="cs-metric-label">KPI con mayor contribución</span>
                    <div class="cs-metric-icon"><x-cascadeo.icon name="lightning" class="h-5 w-5" /></div>
                </div>
                @if($card['top'])
                    <div class="text-sm font-extrabold leading-snug" style="color:var(--cs-ink)">{{ $card['top']['name'] }}</div>
                    <div class="cs-metric-foot">
                        {{ number_format($card['top']['weight'] * $card['top']['pct'] / 100, 1) }} pp aportadas de {{ rtrim(rtrim(number_format($card['top']['weight'], 2), '0'), '.') }}% de ponderación
                    </div>
                @else
                    <div class="text-sm font-extrabold" style="color:var(--cs-muted)">—</div>
                    <div class="cs-metric-foot">Sin datos en el periodo</div>
                @endif
            </div>
            <div class="cs-metric">
                <div class="cs-metric-top">
                    <span class="cs-metric-label">Última actualización</span>
                    <div class="cs-metric-icon"><x-cascadeo.icon name="calendar" class="h-5 w-5" /></div>
                </div>
                <div class="text-base font-extrabold" style="color:var(--cs-ink)">
                    @if($annual)
                        {{ $card['last_month'] ? 'Acumulado ' . ($card['last_month'] > 1 ? $mes(1) . '–' : '') . $mes($card['last_month']) : 'Sin datos cargados' }}
                    @elseif($card['last_week'] === null)
                        Sin datos cargados
                    @elseif($card['last_week'] === 0)
                        Cierre mensual
                    @else
                        Corte {{ $card['last_week'] }}
                    @endif
                </div>
                <div class="cs-metric-foot">{{ $attention }} KPI requieren atención</div>
            </div>
        </div>

        {{-- Objetivos y KPI --}}
        <div class="cs-card">
            <div class="cs-section">
                <span class="cs-section-title">Objetivos y KPI</span>
                <span class="text-sm" style="color:var(--cs-muted)">
                    {{ $objCount }} objetivos · {{ $items->count() }} indicadores · clic en un KPI para ver su detalle
                </span>
            </div>

            @if($card['with_data'] === 0)
                <div class="cs-notice">
                    <x-cascadeo.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>Aún no hay metas ni resultados cargados para {{ $periodLabel }}. Los indicadores aparecen como "Sin datos" hasta que se carguen.</span>
                </div>
            @endif

            <div class="cs-legend">
                <span><span class="dot" style="background:var(--cs-success)"></span>Verde — en meta (≥ {{ config('cascadeo.semaforo.verde') }}%)</span>
                <span><span class="dot" style="background:var(--cs-gold)"></span>Naranja — requiere atención ({{ config('cascadeo.semaforo.naranja') }}% a {{ config('cascadeo.semaforo.verde') }}%)</span>
                <span><span class="dot" style="background:var(--cs-danger)"></span>Rojo — fuera de meta (&lt; {{ config('cascadeo.semaforo.naranja') }}%)</span>
            </div>

            @if($items->isEmpty())
                <p class="text-sm" style="color:var(--cs-muted)">Este nivel no tiene KPIs asignados en el catálogo.</p>
            @else
                <div class="cs-table-wrap"><div class="cs-table-scroll">
                    <table class="cs-table cs-kpi-table">
                        <thead>
                            <tr>
                                <th class="cs-expand"></th>
                                <th>KPI</th>
                                <th class="num">{{ $annual ? "Meta acumulada ({$span})" : "Meta ({$monthLabel})" }}</th>
                                <th class="num">{{ $annual ? "Resultado acumulado ({$span})" : "Resultado real ({$monthLabel})" }}</th>
                                <th class="num">Ponderación</th>
                                <th class="num">Cumplimiento</th>
                            </tr>
                        </thead>

                        @foreach($items as $item)
                            <tbody x-data="{ open: false }">
                                <tr class="cs-row" @click="open = !open">
                                    <td class="cs-expand">
                                        <button type="button" class="cs-expand-btn" :aria-label="open ? 'Contraer detalle' : 'Expandir detalle'">
                                            <x-cascadeo.icon name="plus" class="h-3 w-3" x-show="!open" />
                                            <x-cascadeo.icon name="minus" class="h-3 w-3" x-show="open" style="display:none" />
                                        </button>
                                    </td>
                                    <td>
                                        <div class="cs-kpi-name">
                                            @if($item['objective_index'])
                                                <span class="cs-obj-tag" title="{{ $item['objective'] }}">Objetivo {{ $item['objective_index'] }}</span>
                                            @endif
                                            <span>{{ $item['name'] }}</span>
                                            @if($item['source'] === 'manual')
                                                <span class="cs-src-tag">Captura manual</span>
                                            @endif
                                            @if($item['tag'])
                                                <span class="cs-src-tag" title="{{ $item['tag_help'] }}">{{ $item['tag'] }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="num">
                                        @if($item['target'] === null)
                                            <span class="cs-tbd">Por definir</span>
                                        @else
                                            {{ Scorecard::format($item['target'], $item['unit']) }}
                                            @if($item['prorated'])
                                                <div class="text-[11px]" style="color:var(--cs-muted)" title="Meta prorrateada por días hábiles (lunes a sábado) al último corte cargado">
                                                    al corte: {{ Scorecard::format($item['target_cut'], $item['unit']) }}
                                                </div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="num">
                                        {{ Scorecard::format($item['result'], $item['unit']) }}
                                        @if($annual && $item['result'] !== null)
                                            <div class="cs-agg-note">
                                                @if($item['aggregation'] === 'promedio')
                                                    Promedio de {{ count($item['months']) }} {{ count($item['months']) === 1 ? 'mes' : 'meses' }}
                                                @elseif($item['aggregation'] === 'ultimo')
                                                    Saldo a {{ $mes(end($item['months'])) }}
                                                @else
                                                    Suma de {{ count($item['months']) }} {{ count($item['months']) === 1 ? 'mes' : 'meses' }}
                                                @endif
                                                @if($item['months_out'])
                                                    <span title="Esos meses no tienen meta o resultado: no entran al acumulado">· sin {{ collect($item['months_out'])->map($mes)->join(', ') }}</span>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                    <td class="num">{{ rtrim(rtrim(number_format($item['weight'], 2), '0'), '.') }}%</td>
                                    <td class="num cs-cumpl cs-{{ $item['status']['color'] }}">
                                        <div class="cs-cumpl-inner">
                                            <x-cascadeo.icon :name="$statusIcon[$item['status']['color']]" />
                                            {{ $item['pct'] !== null ? number_format($item['pct'], 1) . '%' : '—' }}
                                        </div>
                                        <div class="cs-cumpl-label">{{ $item['status']['label'] }}</div>
                                    </td>
                                </tr>

                                <tr class="cs-detail" x-show="open" style="display:none">
                                    <td colspan="6">
                                        <div class="cs-detail-grid">
                                            <div>
                                                <span class="cs-label-upper">Objetivo {{ $item['objective_index'] }}</span>
                                                <p class="text-sm">{{ $item['objective'] ?? '—' }}</p>
                                            </div>
                                            <div>
                                                <span class="cs-label-upper">Meta de referencia (ficha)</span>
                                                <p class="text-sm">{{ $item['target_note'] ?? '—' }}</p>
                                            </div>
                                            <div>
                                                <span class="cs-label-upper">Origen del dato</span>
                                                <p class="text-sm">{{ $item['source'] === 'manual' ? 'Captura manual' : 'Cubos de datos' }}</p>
                                            </div>
                                        </div>

                                        <span class="cs-label-upper">Palancas</span>
                                        @if(empty($item['levers']))
                                            <p class="mb-4 text-sm cs-tbd">Sin palancas definidas</p>
                                        @else
                                            <ul class="cs-levers">
                                                @foreach($item['levers'] as $lever)
                                                    <li>{{ $lever }}</li>
                                                @endforeach
                                            </ul>
                                        @endif

                                        @if($levers->has($item['key']))
                                            <span class="cs-label-upper">Palancas medidas</span>
                                            <p class="mb-3 text-sm" style="color:var(--cs-muted)">Indicadores de apoyo: no califican, ayudan a explicar el resultado.</p>
                                            <div class="mb-4 flex flex-col gap-2.5">
                                                @foreach($levers[$item['key']] as $lever)
                                                    @php
                                                        $def      = $lever['def'];
                                                        $value    = $lever['value'];
                                                        $rows     = $value->detail ?? [];
                                                        $inactive = $value->summary['sin_actividad'] ?? [];
                                                    @endphp
                                                    <div class="cs-lever" x-data="{ list: false }">
                                                        <div class="cs-lever-head">
                                                            <div>
                                                                <div class="font-bold" style="color:var(--cs-ink)">{{ $def['label'] }}</div>
                                                                <div class="cs-lever-sum">
                                                                    @foreach($def['summary'] as [$field, $label, $unit])
                                                                        <span><strong>{{ \App\Cascadeo\Services\Levers::format($value->summary[$field] ?? 0, $unit) }}</strong> {{ $label }}</span>
                                                                    @endforeach
                                                                    @if($value->as_of_day)
                                                                        <span>· al día {{ $value->as_of_day }}</span>
                                                                    @elseif(! empty($value->summary['meses']))
                                                                        <span>· acumulado {{ collect($value->summary['meses'])->map($mes)->join(', ') }}</span>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                            @if($rows || $inactive)
                                                                <button type="button" class="cs-btn-detail" @click.stop="list = !list" x-text="list ? 'Ocultar listado' : 'Ver listado'">Ver listado</button>
                                                            @endif
                                                        </div>
                                                        <div x-show="list" style="display:none" class="mt-3">
                                                            <p class="mb-2 text-xs" style="color:var(--cs-muted)">{{ $def['note'] }}</p>
                                                            @if($rows)
                                                                <div class="cs-table-wrap"><div class="cs-table-scroll">
                                                                    <table class="cs-table cs-sub-table">
                                                                        <thead>
                                                                            <tr>
                                                                                @foreach($def['columns'] as [$field, $label, $unit])
                                                                                    <th @class(['num' => $unit !== 'texto'])>{{ $label }}</th>
                                                                                @endforeach
                                                                            </tr>
                                                                        </thead>
                                                                        <tbody>
                                                                            @foreach($rows as $row)
                                                                                <tr>
                                                                                    @foreach($def['columns'] as [$field, $label, $unit])
                                                                                        <td @class(['text-sm', 'num' => $unit !== 'texto'])>{{ \App\Cascadeo\Services\Levers::format($row[$field] ?? null, $unit) }}</td>
                                                                                    @endforeach
                                                                                </tr>
                                                                            @endforeach
                                                                        </tbody>
                                                                    </table>
                                                                </div></div>
                                                            @endif
                                                            @if($inactive)
                                                                <p class="mt-2 text-xs" style="color:var(--cs-muted)">
                                                                    Sin actividad en el mes (no cuentan, revisar baja, vacaciones o cambio de zona):
                                                                    {{ collect($inactive)->pluck('nombre')->join(', ') }}
                                                                </p>
                                                            @endif
                                                        </div>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @endif

                                        <span class="cs-label-upper">Desglose del resultado</span>
                                        @if($children->isEmpty())
                                            <p class="text-sm" style="color:var(--cs-muted)">Este nivel no tiene personas a cargo en el Cascadeo.</p>
                                        @else
                                            <p class="mb-3 text-sm" style="color:var(--cs-muted)">Quién del siguiente nivel contribuye al resultado de este indicador.</p>
                                            <div class="cs-table-wrap"><div class="cs-table-scroll">
                                                <table class="cs-table cs-sub-table">
                                                    <thead>
                                                        <tr>
                                                            <th>Nombre</th>
                                                            <th>Puesto</th>
                                                            <th>KPI relacionado</th>
                                                            <th class="num">{{ $annual ? 'Resultado acumulado' : 'Resultado real del mes' }}</th>
                                                            <th class="num">Cumplimiento</th>
                                                            <th></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach($children as $child)
                                                            @php
                                                                $childName = Scorecard::responsibleName($child['node']);
                                                                $match     = $child['items']->firstWhere('key', $item['key']);
                                                                $info      = $match
                                                                    ? ['label' => $match['name'], 'result' => Scorecard::format($match['result'], $match['unit']), 'pct' => $match['pct'], 'status' => $match['status']]
                                                                    : ['label' => 'Cumplimiento general', 'result' => $child['total'] !== null ? number_format($child['total'], 1) . '%' : '—', 'pct' => $child['total'], 'status' => $child['status']];
                                                            @endphp
                                                            <tr>
                                                                <td>
                                                                    <div class="flex items-center gap-2.5">
                                                                        <div class="cs-initial">{{ mb_strtoupper(mb_substr($childName, 0, 1)) }}</div>
                                                                        <span class="font-bold" style="color:var(--cs-ink)">{{ $childName }}</span>
                                                                    </div>
                                                                </td>
                                                                <td><span class="cs-level-tag">{{ Scorecard::levelLabel($child['node']) }}</span></td>
                                                                <td class="text-sm">{{ $info['label'] }}</td>
                                                                <td class="num text-sm">{{ $info['result'] }}</td>
                                                                <td class="num cs-cumpl cs-{{ $info['status']['color'] }}">
                                                                    <div class="cs-cumpl-inner">
                                                                        <x-cascadeo.icon :name="$statusIcon[$info['status']['color']]" />
                                                                        {{ $info['pct'] !== null ? number_format($info['pct'], 1) . '%' : '—' }}
                                                                    </div>
                                                                    <div class="cs-cumpl-label">{{ $info['status']['label'] }}</div>
                                                                </td>
                                                                <td class="num">
                                                                    <a href="{{ route('cascadeo.show', [$child['node']] + $q) }}" class="cs-btn-detail">Ver detalle</a>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                        @if($rest = Scorecard::remainder($item, $children))
                                                            <tr class="cs-rest-row">
                                                                <td>
                                                                    <div class="flex items-center gap-2.5">
                                                                        <div class="cs-initial">—</div>
                                                                        <span class="font-bold" style="color:var(--cs-muted)">{{ $rest['label'] }}</span>
                                                                    </div>
                                                                </td>
                                                                <td></td>
                                                                <td class="text-sm" style="color:var(--cs-muted)">{{ number_format($rest['share'], 1) }}% del total de este nivel</td>
                                                                <td class="num text-sm">{{ Scorecard::format($rest['value'], $item['unit']) }}</td>
                                                                <td class="num" style="color:var(--cs-muted)">—</td>
                                                                <td></td>
                                                            </tr>
                                                        @endif
                                                    </tbody>
                                                </table>
                                            </div></div>
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        @endforeach
                    </table>
                </div></div>
            @endif
        </div>
    </div>
</x-layouts.vigia>
