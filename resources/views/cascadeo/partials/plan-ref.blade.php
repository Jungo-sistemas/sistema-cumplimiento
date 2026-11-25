@use('App\Cascadeo\Services\Scorecard')
{{-- Plan de la Plataforma KPI como referencia (no califica). Recibe $plan, $pct (null = sin %) y $unit. --}}
<div class="cs-plan-ref"
     title="Plan de venta de la Plataforma KPI. El de la zona se reparte entre sus supervisores por segmento (ATQ, EC): el contado según su meta de contado y el crédito según su meta de crédito. Es referencia: no entra en la calificación, que usa la meta operativa.">
    Plan: {{ Scorecard::format($plan, $unit) }}@if($pct !== null) · {{ number_format($pct, 1) }}%@endif
</div>
