@use('App\Cascadeo\Services\Scorecard')
{{-- Dirección y regionales: ir directo a la boleta de una zona. Recibe $zoneOptions (región => zonas), $node y $q. --}}
@if($zoneOptions->isNotEmpty())
    <div>
        <label for="ir-a-zona" class="sr-only">Ir a una zona</label>
        <select id="ir-a-zona" class="cs-select" onchange="if (this.value) window.location.href = this.value">
            <option value="">Ir a zona…</option>
            @foreach($zoneOptions as $region => $zones)
                <optgroup label="{{ $region }}">
                    @foreach($zones as $zone)
                        <option value="{{ route('cascadeo.show', [$zone] + $q) }}" @selected($zone->id === $node->id)>
                            {{ Scorecard::placeLabel($zone) }} · {{ Scorecard::responsibleName($zone) }}
                        </option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
    </div>
@endif
