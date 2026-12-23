{{-- Leyenda de la unidad de negocio: qué incluyen sus objetivos (config cascadeo.grupo.cobertura).
     $unitLegend: ['key', 'label', 'short'] y, en la boleta y el resumen, 'unit' (nombre de la unidad). --}}
@if($unitLegend ?? null)
    <div class="cs-g-legend cs-g-cov-{{ $unitLegend['key'] }}">
        <x-cascadeo.icon name="info" class="h-4 w-4 shrink-0" />
        <span>
            @isset($unitLegend['unit'])<span style="font-weight:700">{{ $unitLegend['unit'] }}</span> · @endisset{{ $unitLegend['label'] }}
        </span>
    </div>
@endif
