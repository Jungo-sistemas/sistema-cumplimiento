@use('App\Cascadeo\Services\Scorecard')
{{--
    Referencia bajo un valor (no califica). Recibe $plan, $pct (null = sin %) y $unit; opcional $refLabel.
      - "Plan" (por omisión): plan de la Plataforma KPI del supervisor, para los perfiles de arriba.
      - "Meta": la meta del supervisor, cuando el desglose lo muestra contra plan.
    No se llama $label: @include hereda las variables de la vista y varias ya usan $label en sus
    ciclos (palancas, periodos, leyenda), que se colaba aquí ("contado: …").
--}}
@php $label = $refLabel ?? 'Plan'; @endphp
<div class="cs-plan-ref"
     title="{{ $label === 'Plan'
         ? 'Plan de venta de la Plataforma KPI. El de la zona se reparte entre sus supervisores por segmento (ATQ, EC): el contado según su meta de contado y el crédito según su meta de crédito. Es referencia: la calificación del supervisor usa su meta.'
         : 'Meta del supervisor (contado + crédito de Comercial). Es la que usa su calificación.' }}">
    {{ $label }}: {{ Scorecard::format($plan, $unit) }}@if($pct !== null) · {{ number_format($pct, 1) }}%@endif
</div>
