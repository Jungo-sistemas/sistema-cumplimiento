@use('App\Cascadeo\Services\Scorecard')
{{-- Resumen, dirección y regionales: ver solo una o varias zonas. Recibe $zoneOptions (región => zonas), $zoneIds, $period y $vista. --}}
@if($zoneOptions->isNotEmpty())
    <details class="cs-zone-filter">
        <summary class="cs-btn">
            <x-cascadeo.icon name="filter" />Zonas: {{ $zoneIds ? count($zoneIds) . ' de ' . $zoneOptions->flatten()->count() : 'todas' }}
        </summary>
        <form method="GET" class="cs-zone-panel">
            <input type="hidden" name="periodo" value="{{ $period }}">
            @if($vista)
                <input type="hidden" name="vista" value="{{ $vista }}">
            @endif
            @foreach($zoneOptions as $region => $zones)
                <fieldset x-data>
                    <legend>
                        {{ $region }}
                        <button type="button" class="cs-link-btn" @click="$el.closest('fieldset').querySelectorAll('input').forEach(i => i.checked = true)">todas</button>
                    </legend>
                    @foreach($zones as $zone)
                        <label>
                            <input type="checkbox" name="zonas[]" value="{{ $zone->id }}" @checked(in_array($zone->id, $zoneIds, true))>
                            {{ Scorecard::placeLabel($zone) }} <span style="color:var(--cs-muted)">· {{ Scorecard::responsibleName($zone) }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
            <div class="cs-zone-actions">
                <a href="{{ route('cascadeo.summary', array_filter(['periodo' => $period, 'vista' => $vista])) }}" class="cs-link-btn">Ver todas</a>
                <button type="submit" class="cs-btn">Aplicar</button>
            </div>
        </form>
    </details>
@endif
