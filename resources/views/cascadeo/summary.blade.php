@use('App\Cascadeo\Services\Scorecard')
@use('App\Cascadeo\Services\Summary')

@php
    // Parámetros que se conservan al navegar (periodo y vista mensual / anual)
    $q = array_filter(['periodo' => $period, 'vista' => $vista]);
    $mes = fn (int $m) => ucfirst(rtrim(\Carbon\Carbon::create(2000, $m, 1)->locale('es')->translatedFormat('M'), '.'));
    $selectedMonth = (int) substr($period, 5, 2);
    $span = $selectedMonth > 1 ? "{$mes(1)}–{$mes($selectedMonth)}" : $mes(1);
    $legend = [
        'red'     => 'Fuera de meta',
        'gold'    => 'Requiere atención',
        'green'   => 'En meta',
        'green-2' => '120 % o más',
        'green-3' => '150 % o más',
        'none'    => 'Sin medir',
    ];
@endphp

<x-layouts.vigia title="Resumen del Cascadeo">
    <x-slot name="breadcrumb">
        <span class="text-gray-600">Cumplimiento</span>
        <span class="text-gray-400">›</span>
        <a href="{{ route('cascadeo.index', $q) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Resumen</span>
    </x-slot>

    @include('cascadeo.partials.styles')

    <style>
        /* Tonos del resumen: arriba de 100 % la barra ya no crece, el verde se intensifica */
        .cs{--cs-heat-red:#dc2626;--cs-heat-gold:#FDB515;--cs-heat-green:#22c55e;--cs-heat-green-2:#16a34a;--cs-heat-green-3:#166534;--cs-heat-none:#D4D4D8;}
        .cs .cs-green-2{background:#bbf7d0;color:#14532d;}
        .cs .cs-green-3{background:#15803d;color:#fff;}

        /* Árbol (organigrama con conectores en CSS) */
        .cs .cs-tree{overflow-x:auto;padding:4px 0 8px;}
        .cs .cs-tree ul{display:flex;justify-content:center;padding:20px 0 0;margin:0;position:relative;}
        .cs .cs-tree > ul{padding-top:0;min-width:max-content;margin:0 auto;}
        .cs .cs-tree li{list-style:none;position:relative;padding:20px 5px 0;display:flex;flex-direction:column;align-items:center;}
        .cs .cs-tree li::before,.cs .cs-tree li::after{content:'';position:absolute;top:0;right:50%;width:50%;height:20px;border-top:2px solid var(--cs-line);}
        .cs .cs-tree li::after{right:auto;left:50%;border-left:2px solid var(--cs-line);}
        .cs .cs-tree li:only-child::before,.cs .cs-tree li:only-child::after{display:none;}
        .cs .cs-tree li:only-child{padding-top:0;}
        .cs .cs-tree li:first-child::before,.cs .cs-tree li:last-child::after{border:0;}
        .cs .cs-tree li:last-child::before{border-right:2px solid var(--cs-line);border-radius:0 6px 0 0;}
        .cs .cs-tree li:first-child::after{border-radius:6px 0 0 0;}
        .cs .cs-tree ul ul::before{content:'';position:absolute;top:0;left:50%;height:20px;border-left:2px solid var(--cs-line);}
        .cs .cs-tree > ul > li{padding-top:0;}
        .cs .cs-tree > ul > li::before,.cs .cs-tree > ul > li::after{display:none;}

        .cs .cs-node{display:flex;flex-direction:column;gap:6px;width:182px;background:#fff;border:1px solid var(--cs-line);border-top:4px solid var(--cs-heat-none);border-radius:14px;padding:12px 14px;text-align:left;transition:box-shadow .15s,transform .15s;}
        .cs .cs-node:hover{box-shadow:0 6px 18px rgba(39,0,82,.12);transform:translateY(-1px);}
        .cs .cs-node-level{font-size:10.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--cs-muted-2);}
        .cs .cs-node-name{font-size:12.5px;font-weight:800;color:var(--cs-ink);line-height:1.25;min-height:31px;}
        .cs .cs-node-pct{font-size:24px;font-weight:800;letter-spacing:-.02em;line-height:1;}
        .cs .cs-bar{display:block;height:7px;border-radius:100px;background:var(--cs-bg);overflow:hidden;}
        .cs .cs-bar > span{display:block;height:100%;border-radius:100px;background:var(--cs-heat-none);}
        .cs .cs-node-foot{display:flex;justify-content:space-between;gap:6px;font-size:10.5px;font-weight:700;color:var(--cs-muted);white-space:nowrap;}
        .cs .cs-trend.up{color:var(--cs-success);}
        .cs .cs-trend.down{color:var(--cs-danger);}
        @foreach(['red', 'gold', 'green', 'green-2', 'green-3'] as $tone)
            .cs .cs-node-{{ $tone }}{border-top-color:var(--cs-heat-{{ $tone }});}
            .cs .cs-node-{{ $tone }} .cs-bar > span{background:var(--cs-heat-{{ $tone }});}
        @endforeach
        .cs .cs-node-red .cs-node-pct{color:var(--cs-danger);}
        .cs .cs-node-gold .cs-node-pct{color:var(--cs-gold-text);}
        .cs .cs-node-green .cs-node-pct{color:var(--cs-success);}
        .cs .cs-node-green-2 .cs-node-pct,.cs .cs-node-green-3 .cs-node-pct{color:var(--cs-heat-green-3);}
        .cs .cs-node-none .cs-node-pct{color:var(--cs-muted-2);font-size:18px;}

        /* Mapa de calor */
        .cs .cs-heatmap{min-width:0;}
        .cs .cs-heatmap thead th{background:var(--cs-purple);color:#fff;white-space:normal;vertical-align:bottom;min-width:84px;font-size:10.5px;}
        .cs .cs-heatmap thead th:first-child{min-width:190px;}
        .cs .cs-heatmap td{padding:8px 10px;text-align:center;font-weight:800;font-size:13px;font-variant-numeric:tabular-nums;}
        .cs .cs-heatmap td:first-child{text-align:left;font-weight:700;position:sticky;left:0;background:#fff;}
        .cs .cs-heatmap .cs-hm-name{display:block;font-size:12.5px;color:var(--cs-ink);}
        .cs .cs-heatmap .cs-hm-level{display:block;font-size:10.5px;font-weight:700;color:var(--cs-muted-2);}
        .cs .cs-heatmap .cs-hm-na{background:#fff;color:var(--cs-line);}
        .cs .cs-heatmap .cs-hm-none{font-size:11px;font-weight:700;}
        .cs .cs-heatmap .cs-hm-total{border-right:2px solid var(--cs-line);}
        .cs .cs-foot-note{font-size:12px;color:var(--cs-muted);margin-top:12px;}
    </style>

    <div class="cs mx-auto max-w-[1200px] py-6">

        {{-- Encabezado --}}
        <div class="cs-head">
            <div class="min-w-[220px] flex-1">
                <h1 class="cs-title">Resumen del Cascadeo</h1>
                <p class="cs-subtitle">
                    Cómo va cada nivel y cada persona ·
                    @if($annual)
                        <strong>Vista anual</strong>: acumulado {{ $span }} {{ substr($period, 0, 4) }}
                    @else
                        Periodo evaluado: {{ $periodLabel }}
                    @endif
                </p>
            </div>
            <div class="cs-head-actions">
                <a href="{{ route('cascadeo.index', $q) }}" class="cs-btn">
                    <x-cascadeo.icon name="arrow-left" />Volver a mi panel
                </a>
                @include('cascadeo.partials.period')
            </div>
        </div>

        <div class="cs-legend">
            @foreach($legend as $tone => $label)
                <span><span class="dot" style="background: var(--cs-heat-{{ $tone }})"></span>{{ $label }}</span>
            @endforeach
        </div>

        {{-- Árbol de cumplimiento --}}
        <div class="cs-card mb-6">
            <div class="cs-section">
                <span class="cs-section-title">Árbol de cumplimiento</span>
                <span class="text-xs text-gray-500">Clic en una tarjeta para ver su boleta</span>
            </div>
            <div class="cs-tree">
                <ul>
                    @foreach($summary['tree'] as $entry)
                        @include('cascadeo.partials.summary-node', ['entry' => $entry])
                    @endforeach
                </ul>
            </div>
            <p class="cs-foot-note">
                La barra llega hasta 100 %; arriba de eso el número es el real y el verde se intensifica.
                Cada nivel se mide con sus propios datos: el % de un nodo no es la suma del de sus hijos.
            </p>
        </div>

        {{-- Mapa de calor --}}
        <div class="cs-card">
            <div class="cs-section">
                <span class="cs-section-title">Mapa de calor: personas × indicadores</span>
            </div>
            @if(empty($summary['columns']))
                <div class="cs-notice">
                    <x-cascadeo.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>Aún no hay indicadores con meta y resultado para {{ $periodLabel }}.</span>
                </div>
            @else
                <div class="cs-table-wrap"><div class="cs-table-scroll">
                    <table class="cs-table cs-heatmap">
                        <thead>
                            <tr>
                                <th>Persona / nivel</th>
                                <th class="cs-hm-total">General</th>
                                @foreach($summary['columns'] as $name)
                                    <th>{{ $name }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($summary['rows'] as $row)
                                @php $card = $row['card']; @endphp
                                <tr>
                                    <td style="padding-left: {{ 12 + $row['depth'] * 18 }}px">
                                        <a href="{{ route('cascadeo.show', [$row['node']] + $q) }}" class="hover:underline">
                                            <span class="cs-hm-name">{{ Scorecard::responsibleName($row['node']) }}</span>
                                        </a>
                                        <span class="cs-hm-level">{{ Scorecard::levelLabel($row['node']) }}</span>
                                    </td>
                                    <td class="cs-hm-total cs-{{ Summary::heat($card['total']) }}">
                                        {{ $card['total'] !== null ? number_format($card['total'], 0) . '%' : 'Sin medir' }}
                                    </td>
                                    @foreach(array_keys($summary['columns']) as $key)
                                        @php $item = $card['items']->firstWhere('key', $key); @endphp
                                        @if(! $item)
                                            <td class="cs-hm-na" title="No está en la ficha de este nivel">·</td>
                                        @elseif($item['pct'] === null)
                                            <td class="cs-none cs-hm-none" title="{{ $item['name'] }}: sin meta o sin resultado">Sin medir</td>
                                        @else
                                            <td class="cs-{{ Summary::heat($item['pct']) }}"
                                                title="{{ $item['name'] }} · Real: {{ Scorecard::format($item['result'], $item['unit']) }} · Meta: {{ Scorecard::format($item['target_cut'], $item['unit']) }}">
                                                {{ number_format($item['pct'], 0) }}%
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div></div>
            @endif
            <p class="cs-foot-note">
                Pasa el mouse sobre una celda para ver real y meta. "·" = el indicador no está en la ficha de ese nivel.
                @if($summary['hidden_columns'] > 0)
                    No se muestran {{ $summary['hidden_columns'] }} indicadores que aún no tienen datos en ningún nivel (capturas manuales pendientes).
                @endif
            </p>
        </div>
    </div>
</x-layouts.vigia>
