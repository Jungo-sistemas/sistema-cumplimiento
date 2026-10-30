@use('App\Cascadeo\Services\Scorecard')
@use('App\Cascadeo\Services\Summary')

{{-- Panel de detalle de un nodo del resumen: de dónde salen sus puntos y su tendencia. Recibe $row, $q y $mes. --}}
@php
    $node    = $row['node'];
    $card    = $row['card'];
    $contrib = Summary::contributions($card);
    $series  = collect($row['series']);
@endphp

<div x-show="selected === {{ $node->id }}" style="display:none" class="cs-panel-body">
    <div class="cs-panel-head">
        <div class="min-w-0">
            <span class="cs-node-level">{{ Scorecard::levelWithPlace($node) }}</span>
            <h2 class="cs-panel-title">{{ Scorecard::responsibleName($node) }}</h2>
        </div>
        <button type="button" class="cs-panel-close" @click="selected = null" aria-label="Cerrar">×</button>
    </div>

    <div class="cs-panel-total cs-node-{{ Summary::heat($card['total']) }}">
        <span class="cs-node-pct">{{ $card['total'] !== null ? number_format($card['total'], 1) . '%' : 'Sin datos' }}</span>
        <span class="cs-metric-foot">cumplimiento general · {{ $row['measured'] }}/100 pts medidos</span>
    </div>

    {{-- Composición de la ficha: cada KPI ocupa su peso; el color es su cumplimiento --}}
    <span class="cs-label-upper">Su ficha (100 pts)</span>
    <div class="cs-stack" role="img" aria-label="Peso de cada indicador en la ficha y su estado">
        @foreach($contrib['measured']->concat($contrib['unmeasured']) as $item)
            <span class="cs-stack-seg cs-seg-{{ Summary::heat($item['pct']) }}"
                  style="width: {{ $contrib['weight_total'] > 0 ? $item['weight'] / $contrib['weight_total'] * 100 : 0 }}%"
                  title="{{ $item['name'] }} · peso {{ number_format($item['weight'], 0) }} · {{ $item['pct'] !== null ? number_format($item['pct'], 1) . '%' : 'sin medir' }}"></span>
        @endforeach
    </div>

    <span class="cs-label-upper mt-4">De dónde salen sus puntos</span>
    @if($contrib['measured']->isEmpty())
        <p class="text-sm" style="color:var(--cs-muted)">Aún no tiene indicadores con meta y resultado en el periodo.</p>
    @else
        <ul class="cs-contrib">
            @foreach($contrib['measured'] as $item)
                <li>
                    <div class="cs-contrib-top">
                        <span class="cs-contrib-name">{{ $item['name'] }}</span>
                        <span class="cs-contrib-pts" title="Aporte al cumplimiento general">{{ $item['points'] >= 0 ? '+' : '' }}{{ number_format($item['points'], 1) }}</span>
                    </div>
                    <div class="cs-contrib-meta">
                        <span>peso {{ number_format($item['weight'], 0) }}</span>
                        <span class="cs-chip cs-{{ Summary::heat($item['pct']) }}">{{ number_format($item['pct'], 1) }}%</span>
                        <span class="truncate">Real {{ Scorecard::format($item['result'], $item['unit']) }} · Meta {{ Scorecard::format($item['target_cut'], $item['unit']) }}</span>
                    </div>
                    <span class="block cs-node-{{ Summary::heat($item['pct']) }}">
                        <span class="cs-bar"><span style="width: {{ Summary::barWidth($item['pct']) }}%"></span></span>
                    </span>
                </li>
            @endforeach
        </ul>
        <p class="cs-foot-note">
            El general es el promedio de los indicadores medidos ponderado por su peso: cada uno aporta
            peso × cumplimiento ÷ {{ number_format($contrib['weight_measured'], 0) }} (peso medido). La suma de los aportes es el general.
        </p>
    @endif

    @if($contrib['unmeasured']->isNotEmpty())
        <span class="cs-label-upper mt-4">Sin medir ({{ number_format($contrib['unmeasured']->sum('weight'), 0) }} pts)</span>
        <p class="text-sm" style="color:var(--cs-muted)">
            {{ $contrib['unmeasured']->map(fn ($i) => $i['name'] . ' (' . number_format($i['weight'], 0) . ')')->join(' · ') }}
        </p>
    @endif

    @if($series->count() > 1)
        <span class="cs-label-upper mt-4">Tendencia del cumplimiento general</span>
        <div class="cs-trend-chart">
            <canvas id="cs-trend-{{ $node->id }}"
                    data-series='@json(['labels' => $series->keys()->map($mes)->values(), 'values' => $series->values()])'></canvas>
        </div>
    @endif

    <a href="{{ route('cascadeo.show', [$node] + $q) }}" class="cs-btn mt-5 w-full justify-center">Ver su boleta completa</a>
</div>
