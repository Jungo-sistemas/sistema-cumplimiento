@use('App\Cascadeo\Services\Scorecard')
@use('App\Cascadeo\Services\Summary')

{{-- Nodo del árbol de MDI dentro del árbol de INTERA (vista de grupo): liga a su boleta. Recibe $card y $q. --}}
<a href="{{ route('cascadeo.show', [$card['node']] + $q) }}" class="cs-it-node cs-heat-{{ Summary::heat($card['total']) }}" title="Ver su boleta">
    <span class="cs-it-level">{{ Scorecard::levelWithPlace($card['node']) }}</span>
    <span class="cs-it-name">{{ Scorecard::responsibleName($card['node']) }}</span>
    <span class="cs-g-pct @if($card['total'] === null) is-none @endif">{{ $card['total'] !== null ? number_format($card['total'], 1) . '%' : 'Sin datos' }}</span>
    <span class="cs-bar"><span style="width: {{ Summary::barWidth($card['total']) }}%"></span></span>
</a>
