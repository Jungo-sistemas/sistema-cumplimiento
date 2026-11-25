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
                        <span class="cs-chip cs-{{ Summary::heat($item['pct']) }}" @if($note = Scorecard::boundedNote($item)) title="{{ $note }}" @endif>{{ number_format($item['pct'], 1) }}%{{ $item['bounded'] ? ($item['pct_real'] > $item['pct'] ? ' (tope)' : ' (piso)') : '' }}</span>
                        <span class="truncate">Real {{ Scorecard::format($item['result'], $item['unit']) }} · {{ ($item['basis'] ?? 'meta') === 'plan' ? 'Plan' : 'Meta' }} {{ Scorecard::format($item['target_cut'], $item['unit']) }}</span>
                    </div>
                    @if($item['operative'] ?? null)
                        @include('cascadeo.partials.operative-ref', ['operative' => $item['operative'], 'unit' => $item['unit']])
                    @endif
                    @if(($planFirst ?? false) && ($item['plan'] ?? null) !== null)
                        @include('cascadeo.partials.plan-ref', ['plan' => $item['plan'], 'pct' => $item['plan_pct'], 'unit' => $item['unit']])
                    @endif
                    <span class="block cs-node-{{ Summary::heat($item['pct']) }}">
                        <span class="cs-bar"><span style="width: {{ Summary::barWidth($item['pct']) }}%"></span></span>
                    </span>
                </li>
            @endforeach
        </ul>
        <p class="cs-foot-note">
            El general es el promedio de los indicadores medidos ponderado por su peso: cada uno aporta
            peso × cumplimiento ÷ {{ number_format($contrib['weight_measured'], 0) }} (peso medido). La suma de los aportes es el general.
            @if($contrib['measured']->contains(fn ($i) => ($i['basis'] ?? 'meta') === 'plan'))
                Los litros se califican contra el plan de la Plataforma KPI; la meta operativa de sus supervisores se muestra como referencia.
            @endif
        </p>
    @endif

    @if($row['team'] ?? [])
        <span class="cs-label-upper mt-4">Aporte de su equipo</span>
        <p class="mb-2 text-sm" style="color:var(--cs-muted)">Qué parte de su resultado pone cada persona a su cargo.</p>
        @foreach($row['team'] as $kpi)
            <details class="cs-team" @if($loop->first) open @endif>
                <summary>
                    <span class="cs-team-name truncate">{{ $kpi['name'] }}</span>
                    <span class="cs-team-total">{{ Scorecard::format($kpi['total'], $kpi['unit']) }}</span>
                </summary>
                <ul>
                    @foreach($kpi['rows'] as $person)
                        <li>
                            <div class="cs-contrib-top">
                                <span class="truncate">{{ $person['name'] }}</span>
                                <span class="cs-team-value">
                                    {{ Scorecard::format($person['value'], $kpi['unit']) }}
                                    <span class="cs-team-share">{{ $person['share'] !== null ? number_format($person['share'], 1) . '%' : '—' }}</span>
                                </span>
                            </div>
                            <span class="cs-bar"><span style="width: {{ Summary::barWidth($person['share']) }}%"></span></span>
                            @if(($planFirst ?? false) && ($person['plan'] ?? null) !== null)
                                @include('cascadeo.partials.plan-ref', ['plan' => $person['plan'], 'pct' => $person['plan_pct'], 'unit' => $kpi['unit']])
                            @endif
                        </li>
                    @endforeach
                    @if($rest = $kpi['rest'])
                        <li class="cs-team-rest">
                            <div class="cs-contrib-top">
                                <span class="truncate">{{ $rest['label'] }}</span>
                                <span class="cs-team-value">
                                    {{ Scorecard::format($rest['value'], $kpi['unit']) }}
                                    <span class="cs-team-share">{{ number_format($rest['share'], 1) }}%</span>
                                </span>
                            </div>
                            <span class="cs-bar"><span style="width: {{ Summary::barWidth($rest['share']) }}%"></span></span>
                            @if(($planFirst ?? false) && ($rest['plan'] ?? null) !== null)
                                @include('cascadeo.partials.plan-ref', ['plan' => $rest['plan'], 'pct' => null, 'unit' => $kpi['unit']])
                            @endif
                            @if($rest['help'])
                                <p class="mt-1 text-xs" style="color:var(--cs-muted)">{{ $rest['help'] }}</p>
                            @endif
                        </li>
                    @endif
                </ul>
            </details>
        @endforeach
        @if($card['annual'] ?? false)
            <p class="cs-foot-note">Vista anual: cada quien suma los meses en que tiene meta y resultado, así que el resto también recoge los meses que no coinciden.</p>
        @endif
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
