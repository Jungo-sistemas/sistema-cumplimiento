@use('App\Cascadeo\Services\Scorecard')
@use('App\Cascadeo\Services\Summary')

{{-- Nodo del árbol del resumen y, debajo, sus hijos (recursivo y colapsable). Recibe $entry. --}}
@php
    $node     = $entry['node'];
    $card     = $entry['card'];
    $pct      = $card['total'];
    $inPilot  = $entry['in_pilot'];
    $heat     = $inPilot ? Summary::heat($pct) : 'out';
    $trend    = $entry['trend'];
    $children = $entry['children'];
    $level    = Scorecard::levelWithPlace($node);
@endphp

<li x-data="{ open: {{ $entry['has_data'] ? 'true' : 'false' }} }" @cs-tree.window="open = $event.detail.open">
    @if($inPilot)
        <button type="button" class="cs-node cs-node-{{ $heat }}" @click="$dispatch('cs-select', {{ $node->id }})"
                @if($node->kind === \App\Cascadeo\Models\OrgNode::KIND_ZONA) data-cs-focus @endif
                :class="{ 'is-selected': selected === {{ $node->id }} }"
                title="Ver de dónde salen sus puntos">
            <span class="cs-node-level">{{ $level }}</span>
            <span class="cs-node-name">{{ Scorecard::responsibleName($node) }}</span>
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
        </button>
    @else
        {{-- Organigrama fuera del piloto: sin datos ni panel --}}
        <div class="cs-node cs-node-out" title="Fuera del piloto: este nivel aún no se mide">
            <span class="cs-node-level">{{ $level }}</span>
            <span class="cs-node-name">{{ Scorecard::responsibleName($node) }}</span>
            <span class="cs-src-tag">Fuera del piloto</span>
        </div>
    @endif

    @if($children)
        {{-- Abrir un nodo muestra solo el nivel inmediato: sus descendientes quedan cerrados --}}
        <button type="button" class="cs-node-toggle" @click="open = ! open; open && collapseBelow($el.parentElement)" :aria-expanded="open"
                :title="open ? 'Ocultar su equipo' : 'Ver su equipo'">
            <span x-text="open ? '−' : '+'">{{ $entry['has_data'] ? '−' : '+' }}</span> {{ count($children) }}
        </button>
        <ul x-show="open" @unless($entry['has_data']) style="display:none" @endunless>
            @foreach($children as $child)
                @include('cascadeo.partials.summary-node', ['entry' => $child])
            @endforeach
        </ul>
    @endif
</li>
