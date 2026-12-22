{{-- Filtro "Estado" de la lista de procedimientos: vigencia (semáforo) o aprobación.
     "Por vencer" y "Vencido" se ordenan del más cercano a vencer al más lejano. --}}
<div class="min-w-[200px]">
    <label class="block text-xs text-gray-500 mb-1">Estado</label>
    <select name="estado" class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
        <option value="">Todos</option>
        @foreach(\App\Models\Regulation::STATUS_FILTERS as $grupo => $opciones)
            <optgroup label="{{ $grupo }}">
                @foreach($opciones as $valor => $texto)
                    <option value="{{ $valor }}" @selected(($statusFilter ?? null) === $valor)>{{ $texto }}</option>
                @endforeach
            </optgroup>
        @endforeach
    </select>
</div>
