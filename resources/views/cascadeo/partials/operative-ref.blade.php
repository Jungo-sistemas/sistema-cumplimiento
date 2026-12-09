@use('App\Cascadeo\Services\Scorecard')
{{-- Meta operativa de referencia (no califica) de los litros de una zona, región o dirección, que se califican contra el plan. Recibe $operative (Scorecard::operativeFields) y $unit. --}}
<div class="cs-plan-ref"
     title="Meta operativa: la suma de las metas de contado y crédito de sus supervisores, contra lo que ellos vendieron ({{ Scorecard::format($operative['result'], $unit) }}). No incluye la venta sin supervisor. Es referencia: la calificación usa el plan.">
    Meta operativa: {{ Scorecard::format($operative['target_cut'], $unit) }}@if($operative['pct'] !== null) · {{ number_format($operative['pct'], 1) }}%@endif
</div>
