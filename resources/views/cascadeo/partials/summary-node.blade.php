@use('App\Cascadeo\Services\Scorecard')
@use('App\Cascadeo\Services\Summary')

{{-- Nodo del árbol del resumen y, debajo, sus hijos (recursivo). Recibe $entry y $q. --}}
@php
    $card  = $entry['card'];
    $pct   = $card['total'];
    $heat  = Summary::heat($pct);
    $trend = $entry['trend'];
@endphp

<li>
    <a href="{{ route('cascadeo.show', [$entry['node']] + $q) }}" class="cs-node cs-node-{{ $heat }}"
       title="Ver la boleta de {{ Scorecard::responsibleName($entry['node']) }}">
        <span class="cs-node-level">{{ Scorecard::levelLabel($entry['node']) }}</span>
        <span class="cs-node-name">{{ Scorecard::responsibleName($entry['node']) }}</span>
        <span class="cs-node-pct">{{ $pct !== null ? number_format($pct, 1) . '%' : 'Sin datos' }}</span>
        <span class="cs-bar"><span style="width: {{ Summary::barWidth($pct) }}%"></span></span>
        <span class="cs-node-foot">
            <span title="Puntos de su ficha que hoy tienen meta y resultado">{{ $entry['measured'] }}/100 pts medidos</span>
            @if($trend !== null)
                <span @class(['cs-trend', 'up' => $trend > 0, 'down' => $trend < 0]) title="Contra el mes anterior">
                    {{ $trend > 0 ? '▲' : ($trend < 0 ? '▼' : '=') }} {{ number_format(abs($trend), 1) }}
                </span>
            @endif
        </span>
    </a>

    @if($entry['children'])
        <ul>
            @foreach($entry['children'] as $child)
                @include('cascadeo.partials.summary-node', ['entry' => $child])
            @endforeach
        </ul>
    @endif
</li>
