<div class="flex flex-col items-end gap-2">
    <form method="GET">
        @if($vista)
            <input type="hidden" name="vista" value="{{ $vista }}">
        @endif
        {{-- Filtro de zonas del resumen: se conserva al cambiar de periodo --}}
        @foreach($zoneIds ?? [] as $zoneId)
            <input type="hidden" name="zonas[]" value="{{ $zoneId }}">
        @endforeach
        <label for="periodo" class="sr-only">Periodo</label>
        <select id="periodo" name="periodo" class="cs-select" onchange="this.form.submit()">
            @foreach($periods as $value => $label)
                <option value="{{ $value }}" @selected($value === $period)>Periodo: {{ $label }}</option>
            @endforeach
        </select>
    </form>
    {{-- Switch Mensual / Anual: anual = acumulado de enero al mes elegido --}}
    <div class="cs-switch" role="group" aria-label="Vista mensual o anual">
        <a href="{{ request()->fullUrlWithQuery(['vista' => null]) }}" @class(['on' => ! $annual]) @if(! $annual) aria-current="true" @endif>Mensual</a>
        <a href="{{ request()->fullUrlWithQuery(['vista' => 'anual']) }}" @class(['on' => $annual]) @if($annual) aria-current="true" @endif>Anual</a>
    </div>
</div>
