@use('App\Cascadeo\Services\Summary')
@use('App\Cascadeo\Services\Scorecard')

{{-- Vista de grupo (solo consulta): el grupo y sus unidades de negocio, cada una con la leyenda de qué incluye,
     sus KPIs con la meta de cada mes y sus objetivos del Hoshin. La unidad con el Cascadeo (MDI) trae su cumplimiento
     del periodo; el grupo, el promedio de las que lo tienen. --}}
@php
    $totalObjectives = $units->sum(fn ($unit) => $unit->objectives->count());
    $totalKpis = $units->sum(fn ($unit) => $unit->kpis->count());
    $monthNames = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
    // Celda de meta: número con su formato, el texto que trae o "Por definir"
    $kpiCell = fn ($kpi, ?float $value, ?string $text, bool $pending) => $value !== null
        ? e($kpi->display($value))
        : ($text !== null
            ? '<span class="cs-g-txt">' . e($text) . '</span>'
            : ($pending ? '<span class="cs-g-txt">Por definir</span>' : '<span class="cs-g-dash">—</span>'));
    $pendingTitle = 'Meta por definir o por confirmar con la unidad de negocio';
    $unitFoot = fn ($unit) => $unit->kpis->isNotEmpty() ? $unit->kpis->count() . ' KPIs' : $unit->objectives->count() . ' objetivos';
    $first = $selected ?? $units->first()?->id;
    $q = array_filter(['periodo' => $period, 'vista' => $vista]);
    $pctText = fn (?float $pct) => $pct !== null ? number_format($pct, 1) . '%' : 'Sin datos';
    $statusIcon = ['green' => 'check', 'gold' => 'warning', 'red' => 'x', 'none' => 'dash'];
@endphp

<x-layouts.vigia :title="$groupName">
    <x-slot name="breadcrumb">
        <span class="text-gray-700 font-medium">{{ $groupName }}</span>
    </x-slot>

    @include('cascadeo.partials.styles')

    <style>
        .cs{--cs-heat-red:#833435;--cs-heat-gold:#F6BB00;--cs-heat-green:#396B4B;--cs-heat-green-2:#244632;--cs-heat-green-3:#11261A;--cs-heat-none:#D4D4D8;}
        .cs .cs-g-root{display:flex;flex-direction:column;align-items:center;gap:4px;margin:0 auto;width:260px;max-width:100%;background:#fff;border:1px solid var(--cs-line);border-top:5px solid var(--cs-purple);border-radius:16px;padding:14px 20px;text-align:center;}
        .cs .cs-g-root-name{font-size:18px;font-weight:800;color:var(--cs-purple);letter-spacing:.02em;}
        .cs .cs-g-root-foot{font-size:12px;color:var(--cs-muted);}
        .cs .cs-g-stem{width:2px;height:22px;background:var(--cs-line);margin:0 auto;}
        .cs .cs-g-units{display:grid;grid-template-columns:repeat(auto-fill,minmax(172px,1fr));gap:12px;border-top:2px solid var(--cs-line);padding-top:18px;margin-bottom:24px;}
        .cs .cs-g-unit{display:flex;flex-direction:column;gap:6px;background:#fff;border:1px solid var(--cs-line);border-top:4px solid var(--cs-heat-none);border-radius:14px;padding:12px 14px;text-align:left;transition:box-shadow .15s,border-color .15s;}
        .cs .cs-g-unit:hover{box-shadow:0 4px 14px rgba(0,0,0,.07);}
        .cs .cs-g-unit.is-selected{border-color:var(--cs-purple-2);box-shadow:0 0 0 2px var(--cs-purple-3);}
        .cs .cs-g-unit-name{font-size:15px;font-weight:700;color:var(--cs-ink);line-height:1.25;}
        .cs .cs-g-unit-company{font-size:12px;color:var(--cs-muted);line-height:1.3;min-height:16px;}
        .cs .cs-g-unit-foot{display:flex;justify-content:space-between;align-items:center;gap:6px;font-size:12px;color:var(--cs-muted);}
        .cs .cs-g-pct{font-size:24px;font-weight:800;letter-spacing:-.02em;line-height:1;color:var(--cs-muted-2);}
        .cs .cs-g-pct.is-none{font-size:14px;font-weight:600;}
        .cs .cs-bar{display:block;height:7px;border-radius:100px;background:var(--cs-bg);overflow:hidden;width:100%;}
        .cs .cs-bar > span{display:block;height:100%;border-radius:100px;background:var(--cs-heat-none);}
        @foreach(['red', 'gold', 'green', 'green-2', 'green-3'] as $tone)
            .cs .cs-heat-{{ $tone }}{border-top-color:var(--cs-heat-{{ $tone }});}
            .cs .cs-heat-{{ $tone }} .cs-bar > span{background:var(--cs-heat-{{ $tone }});}
        @endforeach
        .cs .cs-heat-red .cs-g-pct{color:var(--cs-danger);}
        .cs .cs-heat-gold .cs-g-pct{color:var(--cs-gold-text);}
        .cs .cs-heat-green .cs-g-pct{color:var(--cs-success);}
        .cs .cs-heat-green-2 .cs-g-pct,.cs .cs-heat-green-3 .cs-g-pct{color:var(--cs-heat-green-3);}
        .cs .cs-g-inline-pct.cs-heat-red{color:var(--cs-danger);}
        .cs .cs-g-inline-pct.cs-heat-gold{color:var(--cs-gold-text);}
        .cs .cs-g-inline-pct.cs-heat-green,.cs .cs-g-inline-pct.cs-heat-green-2,.cs .cs-g-inline-pct.cs-heat-green-3{color:var(--cs-success);}
        .cs .cs-g-target{white-space:pre-line;font-size:14px;color:var(--cs-ink);}
        .cs .cs-g-num{width:56px;color:var(--cs-muted);font-size:12.5px;}
        .cs .cs-g-years{display:flex;gap:6px;}
        .cs .cs-g-years a{font-size:13px;font-weight:600;padding:6px 12px;border-radius:8px;border:1px solid var(--cs-line);color:var(--cs-muted);}
        .cs .cs-g-years a.is-active{background:var(--cs-purple-2);border-color:var(--cs-purple-2);color:#fff;}
        /* Árbol de INTERA (mismas líneas que el árbol del resumen) y su pantalla completa */
        .cs .cs-it-full{position:fixed;inset:0;z-index:50;border-radius:0;overflow:auto;display:flex;flex-direction:column;margin:0;}
        .cs .cs-it-full .cs-it-tree{flex:1;}
        .cs .cs-it-bg .cs-it-tree{overflow-x:auto;border-radius:12px;padding:20px 12px 16px;background:linear-gradient(180deg,#F1F2F6 0%,#F3EDFA 100%);}
        .cs .cs-it-tree ul{display:flex;justify-content:center;padding:20px 0 0;margin:0;position:relative;}
        .cs .cs-it-tree > ul{padding-top:0;min-width:max-content;margin:0 auto;}
        .cs .cs-it-tree li{list-style:none;position:relative;padding:20px 4px 0;display:flex;flex-direction:column;align-items:center;}
        .cs .cs-it-tree li::before,.cs .cs-it-tree li::after{content:'';position:absolute;top:0;right:50%;width:50%;height:20px;border-top:2px solid #D3D0DE;}
        .cs .cs-it-tree li::after{right:auto;left:50%;border-left:2px solid #D3D0DE;}
        .cs .cs-it-tree li:only-child::before,.cs .cs-it-tree li:only-child::after{display:none;}
        .cs .cs-it-tree li:only-child{padding-top:0;}
        .cs .cs-it-tree li:first-child::before,.cs .cs-it-tree li:last-child::after{border:0;}
        .cs .cs-it-tree li:last-child::before{border-right:2px solid #D3D0DE;border-radius:0 6px 0 0;}
        .cs .cs-it-tree li:first-child::after{border-radius:6px 0 0 0;}
        .cs .cs-it-tree ul ul::before{content:'';position:absolute;top:0;left:50%;height:20px;border-left:2px solid #D3D0DE;}
        .cs .cs-it-tree > ul > li{padding-top:0;}
        .cs .cs-it-tree > ul > li::before,.cs .cs-it-tree > ul > li::after{display:none;}
        .cs .cs-it-node{display:flex;flex-direction:column;gap:5px;width:132px;background:#fff;border:1px solid var(--cs-line);border-top:4px solid var(--cs-heat-none);border-radius:12px;padding:10px 11px;text-align:left;box-shadow:0 1px 3px rgba(39,0,82,.08);}
        .cs .cs-it-node:hover{box-shadow:0 6px 18px rgba(39,0,82,.16);}
        .cs .cs-it-node.is-selected{box-shadow:0 0 0 3px var(--cs-purple-4);}
        .cs .cs-it-out{background:rgba(255,255,255,.6);border-style:dashed;border-top-style:solid;box-shadow:none;}
        .cs .cs-it-level{font-size:11px;font-weight:600;color:var(--cs-muted);line-height:1.25;}
        .cs .cs-it-name{font-size:13.5px;font-weight:700;color:var(--cs-ink);line-height:1.25;}
        .cs .cs-it-foot{font-size:11px;color:var(--cs-muted);}
        .cs .cs-it-node .cs-g-pct{font-size:20px;}
        .cs .cs-it-node .cs-g-pct.is-none{font-size:12px;}
        .cs .cs-it-node .cs-src-tag{align-self:flex-start;}
        .cs .cs-it-toggle{margin-top:6px;font-size:12px;font-weight:600;color:var(--cs-purple-2);background:#fff;border:1px solid var(--cs-line);border-radius:100px;padding:1px 10px;position:relative;z-index:1;}
        .cs .cs-g-result{display:flex;align-items:center;gap:14px;flex-wrap:wrap;border:1px solid var(--cs-line);border-top-width:4px;border-radius:14px;padding:12px 16px;margin-bottom:16px;}
        /* Pestañas del panel y tabla de KPIs con su meta de cada mes */
        .cs .cs-g-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;}
        .cs .cs-g-tabs button{font-size:13px;font-weight:600;padding:6px 12px;border-radius:8px;border:1px solid var(--cs-line);color:var(--cs-muted);background:#fff;}
        .cs .cs-g-tabs button.is-active{background:var(--cs-purple-2);border-color:var(--cs-purple-2);color:#fff;}
        .cs .cs-g-kt th,.cs .cs-g-kt td{white-space:nowrap;font-size:12.5px;}
        .cs .cs-g-kt .cs-g-kname{white-space:normal;min-width:220px;max-width:340px;}
        .cs .cs-g-kt .cs-g-kmeta{font-size:11px;color:var(--cs-muted);}
        .cs .cs-g-kt .cs-g-hl{background:#F3EDFA;}
        .cs .cs-g-kt td.cs-g-pend{background:#FFF2CC;}
        .cs .cs-g-txt{display:inline-block;max-width:120px;white-space:normal;font-size:11px;line-height:1.25;color:var(--cs-muted);}
        .cs .cs-g-dash{color:var(--cs-muted-2);}
        .cs .cs-g-swatch{display:inline-block;width:12px;height:12px;border-radius:3px;background:#FFF2CC;border:1px solid #F0D98A;vertical-align:-1px;margin-right:4px;}
    </style>

    <div class="cs mx-auto max-w-[1200px] py-6"
         x-data="{ selected: {{ (int) $first }}, full: false, toggleFull() { this.full = ! this.full; document.body.style.overflow = this.full ? 'hidden' : ''; } }"
         @keydown.escape.window="full && toggleFull()">

        {{-- Encabezado --}}
        <div class="cs-head">
            <div class="min-w-[220px] flex-1">
                <h1 class="cs-title">{{ $groupName }}</h1>
                <p class="cs-subtitle">
                    Objetivos estratégicos {{ $year }} · {{ $units->count() }} unidades de negocio ·
                    @if($totalKpis) {{ $totalKpis }} KPIs con meta mensual · @endif
                    @if($totalObjectives) {{ $totalObjectives }} objetivos del Hoshin · @endif
                    Resultados: {{ $annual ? 'acumulado a ' . $periodLabel : $periodLabel }}
                </p>
            </div>
            <div class="cs-head-actions">
                @if($years->count() > 1)
                    <div class="cs-g-years">
                        @foreach($years as $y)
                            <a href="{{ route('cascadeo.grupo', ['anio' => $y] + $q) }}" @class(['is-active' => $y === $year])>{{ $y }}</a>
                        @endforeach
                    </div>
                @endif
                @include('cascadeo.partials.period')
            </div>
        </div>

        @if($units->isEmpty())
            <div class="cs-notice">
                <x-cascadeo.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" />
                <span>Aún no hay objetivos cargados para {{ $year }}.</span>
            </div>
        @else
            {{-- Árbol de INTERA: sus 14 unidades; solo MDI (con Cascadeo) se abre a sus regiones --}}
            <div class="cs-card mb-6 cs-it-bg" :class="full ? 'cs-it-full' : ''">
                <div class="cs-section">
                    <span class="cs-section-title">Árbol de {{ $groupName }}</span>
                    <div class="cs-head-actions">
                        <span class="text-sm" style="color:var(--cs-muted)">Clic en una unidad para ver sus KPI · MDI se abre hasta gerentes de zona</span>
                        <button type="button" class="cs-btn" @click="toggleFull()" x-text="full ? 'Salir de pantalla completa' : 'Pantalla completa'">Pantalla completa</button>
                    </div>
                </div>
                <div class="cs-it-tree">
                    <ul>
                        <li>
                            <div class="cs-it-node cs-heat-{{ Summary::heat($groupTotal) }}">
                                <span class="cs-it-level">Grupo</span>
                                <span class="cs-it-name">{{ $groupName }}</span>
                                <span class="cs-g-pct @if($groupTotal === null) is-none @endif">{{ $pctText($groupTotal) }}</span>
                                <span class="cs-bar"><span style="width: {{ Summary::barWidth($groupTotal) }}%"></span></span>
                                <span class="cs-it-foot">{{ $groupCount }} de {{ $units->count() }} con resultado</span>
                            </div>
                            <ul>
                                @foreach($units as $unit)
                                    @php $result = $results[$unit->id]; $kids = $result['children'] ?? collect(); @endphp
                                    <li x-data="{ open: false }">
                                        <button type="button" @click="selected = {{ $unit->id }}; if (full) toggleFull(); $nextTick(() => document.getElementById('cs-g-panel-{{ $unit->id }}')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))"
                                                class="cs-it-node {{ $result ? 'cs-heat-' . Summary::heat($result['total']) : 'cs-it-out' }}"
                                                :class="{ 'is-selected': selected === {{ $unit->id }} }">
                                            <span class="cs-it-level">Unidad de negocio</span>
                                            <span class="cs-it-name">{{ $unit->name }}</span>
                                            @if($result)
                                                <span class="cs-g-pct @if($result['total'] === null) is-none @endif">{{ $pctText($result['total']) }}</span>
                                                <span class="cs-bar"><span style="width: {{ Summary::barWidth($result['total']) }}%"></span></span>
                                            @else
                                                <span class="cs-src-tag">Sin medir</span>
                                            @endif
                                            <span class="cs-it-foot">{{ $unitFoot($unit) }}</span>
                                        </button>
                                        @if($result)
                                            {{-- MDI: primero su director (el % de MDI es el suyo), luego regiones y gerentes de zona --}}
                                            <button type="button" class="cs-it-toggle" @click="open = ! open" :aria-expanded="open">
                                                <span x-text="open ? '−' : '+'">+</span> 1
                                            </button>
                                            <ul x-show="open" style="display:none">
                                                <li x-data="{ open: false }">
                                                    <a href="{{ route('cascadeo.show', [$result['root']] + $q) }}" class="cs-it-node cs-heat-{{ Summary::heat($result['total']) }}" title="Ver su boleta">
                                                        <span class="cs-it-level">{{ Scorecard::levelLabel($result['root']) }}</span>
                                                        <span class="cs-it-name">{{ Scorecard::responsibleName($result['root']) }}</span>
                                                        <span class="cs-g-pct @if($result['total'] === null) is-none @endif">{{ $pctText($result['total']) }}</span>
                                                        <span class="cs-bar"><span style="width: {{ Summary::barWidth($result['total']) }}%"></span></span>
                                                    </a>
                                                    @if($kids->isNotEmpty())
                                                        <button type="button" class="cs-it-toggle" @click="open = ! open" :aria-expanded="open">
                                                            <span x-text="open ? '−' : '+'">+</span> {{ $kids->count() }}
                                                        </button>
                                                        <ul x-show="open" style="display:none">
                                                            @foreach($kids as $kid)
                                                                <li x-data="{ open: false }">
                                                                    @include('cascadeo.partials.group-tree-node', ['card' => $kid])
                                                                    @if($kid['zones']->isNotEmpty())
                                                                        <button type="button" class="cs-it-toggle" @click="open = ! open" :aria-expanded="open">
                                                                            <span x-text="open ? '−' : '+'">+</span> {{ $kid['zones']->count() }}
                                                                        </button>
                                                                        <ul x-show="open" style="display:none">
                                                                            @foreach($kid['zones'] as $zone)
                                                                                <li>@include('cascadeo.partials.group-tree-node', ['card' => $zone])</li>
                                                                            @endforeach
                                                                        </ul>
                                                                    @endif
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    @endif
                                                </li>
                                            </ul>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </li>
                    </ul>
                </div>
            </div>

            {{-- Tarjetas: el grupo y sus unidades de negocio --}}
            <div class="cs-g-root cs-heat-{{ Summary::heat($groupTotal) }}"
                 title="Promedio del cumplimiento general de las unidades que tienen resultado">
                <span class="cs-g-root-name">{{ $groupName }}</span>
                <span @class(['cs-g-pct', 'is-none' => $groupTotal === null])>{{ $pctText($groupTotal) }}</span>
                <span class="cs-bar"><span style="width: {{ Summary::barWidth($groupTotal) }}%"></span></span>
                <span class="cs-g-root-foot">
                    {{ $groupCount }} de {{ $units->count() }} unidades con resultado · {{ $units->count() - $groupCount }} sin medir
                </span>
            </div>
            <div class="cs-g-stem"></div>
            <div class="cs-g-units">
                @foreach($units as $unit)
                    @php $result = $results[$unit->id]; $coverage = $unit->coverage(); @endphp
                    <button type="button" class="cs-g-unit cs-heat-{{ Summary::heat($result['total'] ?? null) }}"
                            :class="{ 'is-selected': selected === {{ $unit->id }} }"
                            @click="selected = {{ $unit->id }}; history.replaceState(null, '', '?' + new URLSearchParams({{ json_encode(['anio' => $year] + $q) }}).toString() + '&unidad={{ $unit->id }}')">
                        <span class="cs-g-unit-name">{{ $unit->name }}</span>
                        <span class="cs-g-unit-company">{{ $unit->company?->name ?? '' }}</span>
                        @if($coverage)
                            <span class="cs-g-cov cs-g-cov-{{ $coverage['key'] }}" title="{{ $coverage['label'] }}">{{ $coverage['short'] }}</span>
                        @endif
                        @if($result)
                            <span @class(['cs-g-pct', 'is-none' => $result['total'] === null])>{{ $pctText($result['total']) }}</span>
                            <span class="cs-bar"><span style="width: {{ Summary::barWidth($result['total']) }}%"></span></span>
                        @else
                            <span class="cs-g-pct is-none" title="Esta unidad todavía no tiene Cascadeo: solo sus objetivos y metas">Sin medir</span>
                        @endif
                        <span class="cs-g-unit-foot">
                            <span>{{ $unitFoot($unit) }}</span>
                            @if($result)
                                <span class="cs-src-tag" title="Tiene su Cascadeo completo: se puede bajar por su organigrama">Cascadeo</span>
                            @endif
                        </span>
                    </button>
                @endforeach
            </div>

            {{-- Objetivos de la unidad elegida --}}
            @foreach($units as $unit)
                @php
                    $result   = $results[$unit->id];
                    $coverage = $unit->coverage();
                    $hasKpis  = $unit->kpis->isNotEmpty();
                    $hasObjs  = $unit->objectives->isNotEmpty();
                @endphp
                <div class="cs-card" id="cs-g-panel-{{ $unit->id }}" x-show="selected === {{ $unit->id }}" @if($unit->id !== $first) style="display:none" @endif
                     x-data="{ tab: '{{ $hasKpis ? 'kpis' : 'hoshin' }}' }">
                    <div class="cs-section">
                        <div>
                            <span class="cs-section-title">{{ $unit->name }}</span>
                            @if($unit->company)
                                <span class="text-sm" style="color:var(--cs-muted)"> · {{ $unit->company->name }}</span>
                            @endif
                        </div>
                        @if($result)
                            <div class="cs-head-actions">
                                <a href="{{ route('cascadeo.show', [$result['root']] + $q) }}" class="cs-btn">
                                    <x-cascadeo.icon name="gauge" />Ver boleta de {{ $unit->name }}
                                </a>
                                <a href="{{ route('cascadeo.summary', $q) }}" class="cs-btn">
                                    <x-cascadeo.icon name="tree" />Ver resumen de {{ $unit->name }}
                                </a>
                            </div>
                        @endif
                    </div>

                    {{-- Leyenda: qué incluye la unidad (dónde falta el Tablero de Indicadores) --}}
                    @include('cascadeo.partials.unit-legend', ['unitLegend' => $coverage])

                    @if($result)
                        <div class="cs-g-result cs-heat-{{ Summary::heat($result['total']) }}">
                            <span @class(['cs-g-pct', 'is-none' => $result['total'] === null])>{{ $pctText($result['total']) }}</span>
                            <div class="flex-1 min-w-[200px]">
                                <div class="text-sm font-semibold" style="color:var(--cs-ink)">
                                    Cumplimiento general ponderado · {{ $annual ? 'acumulado a ' . $periodLabel : $periodLabel }}
                                </div>
                                <div class="text-xs" style="color:var(--cs-muted)">
                                    {{ $result['status']['label'] }} · calificación de la boleta completa de {{ $result['root']->name }}
                                    ({{ $result['measured'] }}% de su ponderación con dato).
                                    {{ $hasKpis ? 'En "Objetivos del Hoshin", los KPI del Hoshin con su indicador de la boleta.' : 'Abajo, solo los KPI del Hoshin.' }}
                                </div>
                            </div>
                        </div>
                    @endif

                    @if($hasKpis && $hasObjs)
                        <div class="cs-g-tabs" role="tablist">
                            <button type="button" role="tab" :class="{ 'is-active': tab === 'kpis' }" @click="tab = 'kpis'">KPIs y metas mensuales {{ $year }} ({{ $unit->kpis->count() }})</button>
                            <button type="button" role="tab" :class="{ 'is-active': tab === 'hoshin' }" @click="tab = 'hoshin'">Objetivos del Hoshin ({{ $unit->objectives->count() }})</button>
                        </div>
                    @endif

                    {{-- KPIs del Gerente / Director de la unidad con la meta de cada mes --}}
                    @if($hasKpis)
                        <div x-show="tab === 'kpis'">
                            <div class="cs-table-wrap"><div class="cs-table-scroll">
                                <table class="cs-table cs-g-kt">
                                    <thead>
                                        <tr>
                                            <th class="cs-g-num">#</th>
                                            <th>KPI</th>
                                            <th>Unidad</th>
                                            <th>Sentido</th>
                                            <th class="num">Base {{ $year - 1 }}</th>
                                            @foreach($monthNames as $i => $m)
                                                <th @class(['num', 'cs-g-hl' => $kpiMonth === $i + 1])>{{ $m }}</th>
                                            @endforeach
                                            <th class="num">Meta {{ $year }}</th>
                                        </tr>
                                    </thead>
                                    @foreach($unit->kpis->groupBy(fn ($k) => $k->objective ?? '') as $objective => $rows)
                                        <tbody>
                                            @if($objective !== '')
                                                <tr class="cs-obj-row">
                                                    <td colspan="18">
                                                        <div class="cs-obj-head">
                                                            <span class="cs-obj-tag">Objetivo {{ $loop->iteration }}</span>
                                                            <span class="cs-obj-text">{{ $objective }}</span>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endif
                                            @foreach($rows as $kpi)
                                                @php $byMonth = $kpi->targets->keyBy('month'); @endphp
                                                <tr>
                                                    <td class="cs-g-num">{{ $kpi->number }}</td>
                                                    <td class="cs-g-kname">
                                                        {{ $kpi->name }}
                                                        @if($kpi->origin || $kpi->strategic)
                                                            <div class="cs-g-kmeta">{{ collect([$kpi->origin, $kpi->strategic])->filter()->implode(' · ') }}</div>
                                                        @endif
                                                    </td>
                                                    <td>{{ $kpi->unit }}</td>
                                                    <td title="{{ $kpi->isDown() ? 'Menos es mejor' : 'Más es mejor' }}">{{ $kpi->isDown() ? '↓ Menos' : '↑ Más' }}</td>
                                                    <td class="num">{!! $kpiCell($kpi, $kpi->base_value, $kpi->base_text, false) !!}</td>
                                                    @foreach(range(1, 12) as $m)
                                                        @php $t = $byMonth->get($m); $pending = (bool) $t?->is_pending; @endphp
                                                        <td @class(['num', 'cs-g-pend' => $pending, 'cs-g-hl' => ! $pending && $kpiMonth === $m]) @if($pending) title="{{ $pendingTitle }}" @endif>
                                                            {!! $kpiCell($kpi, $t?->value, $t?->text, $pending) !!}
                                                        </td>
                                                    @endforeach
                                                    <td @class(['num', 'font-semibold', 'cs-g-pend' => $kpi->annual_pending])
                                                        title="{{ collect([$kpi->annual_pending ? $pendingTitle : null, $kpi->source ? 'Fuente: ' . $kpi->source : null])->filter()->implode(' · ') }}">
                                                        {!! $kpiCell($kpi, $kpi->annual_value, $kpi->annual_text, $kpi->annual_pending) !!}
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div></div>
                            <p class="mt-2 text-xs" style="color:var(--cs-muted)">
                                <span class="cs-g-swatch"></span>Amarillo: meta por definir o por confirmar con la unidad de negocio.
                                La fuente de cada meta aparece al pasar el cursor sobre la meta anual. Real y cumplimiento: pendientes de captura.
                            </p>
                        </div>
                    @endif

                    @if($hasObjs)
                    <div x-show="tab === 'hoshin'" @if($hasKpis) style="display:none" @endif>
                    @php
                        $cols   = $result ? 6 : 2;
                        $links  = $result['links'] ?? [];
                        $mLabel = $annual ? "acumulado a {$monthLabel}" : $monthLabel;
                    @endphp
                    @if($result)
                        <div class="mb-3 text-sm" style="color:var(--cs-muted)">
                            KPI del Hoshin {{ $year }} con su indicador de la boleta de {{ $result['root']->name }}: meta y real de {{ $mLabel }}.
                            Cumplimiento de los que tienen dato:
                            <strong class="cs-g-inline-pct cs-heat-{{ Summary::heat($result['hoshin']) }}">{{ $pctText($result['hoshin']) }}</strong>
                        </div>
                    @endif
                    <div class="cs-table-wrap"><div class="cs-table-scroll">
                        <table class="cs-table">
                            <thead>
                                <tr>
                                    <th class="cs-g-num">No.</th>
                                    <th>KPI</th>
                                    @if($result)
                                        <th>Indicador en el Cascadeo</th>
                                        <th class="num">Meta ({{ $mLabel }})</th>
                                        <th class="num">Real ({{ $mLabel }})</th>
                                        <th class="num">Cumplimiento</th>
                                    @endif
                                </tr>
                            </thead>
                            {{-- Los objetivos que se repiten (varios KPI) van juntos bajo su encabezado --}}
                            @foreach($unit->objectives->groupBy('objective') as $objective => $rows)
                                <tbody>
                                    <tr class="cs-obj-row">
                                        <td colspan="{{ $cols }}">
                                            <div class="cs-obj-head">
                                                <span class="cs-obj-tag">Objetivo {{ $loop->iteration }}</span>
                                                <span class="cs-obj-text">{{ $objective }}</span>
                                            </div>
                                        </td>
                                    </tr>
                                    @foreach($rows as $row)
                                        @php $kpis = $links[$row->number] ?? []; $span = max(1, count($kpis)); @endphp
                                        @foreach($result ? ($kpis ?: [null]) : [null] as $kpi)
                                            <tr>
                                                @if($loop->first)
                                                    <td class="cs-g-num" rowspan="{{ $span }}">{{ $row->number }}</td>
                                                    <td rowspan="{{ $span }}">
                                                        @if($row->target === null)
                                                            <span class="cs-tbd">Por definir</span>
                                                        @else
                                                            <div class="cs-g-target">{{ $row->target }}</div>
                                                        @endif
                                                    </td>
                                                @endif
                                                @if($result && $kpi === null)
                                                    <td colspan="4" class="text-sm cs-tbd">Sin indicador en el Cascadeo</td>
                                                @elseif($result)
                                                    <td class="text-sm">{{ $kpi['name'] }}</td>
                                                    <td class="num">
                                                        @if($kpi['target'] === null)
                                                            <span class="cs-tbd">Por definir</span>
                                                        @else
                                                            {{ Scorecard::format($kpi['target'], $kpi['unit']) }}
                                                            @if($kpi['prorated'])
                                                                <div class="text-[11px]" style="color:var(--cs-muted)" title="Meta prorrateada por días hábiles al último corte cargado">
                                                                    al corte: {{ Scorecard::format($kpi['target_cut'], $kpi['unit']) }}
                                                                </div>
                                                            @endif
                                                        @endif
                                                    </td>
                                                    <td class="num">{{ Scorecard::format($kpi['result'], $kpi['unit']) }}</td>
                                                    <td class="num cs-cumpl cs-{{ $kpi['status']['color'] }}">
                                                        <div class="cs-cumpl-inner">
                                                            <x-cascadeo.icon :name="$statusIcon[$kpi['status']['color']]" />
                                                            {{ $kpi['pct'] !== null ? number_format($kpi['pct'], 1) . '%' : '—' }}
                                                        </div>
                                                        <div class="cs-cumpl-label">{{ $kpi['status']['label'] }}</div>
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    @endforeach
                                </tbody>
                            @endforeach
                        </table>
                    </div></div>
                    </div>
                    @endif
                </div>
            @endforeach
        @endif
    </div>
</x-layouts.vigia>
