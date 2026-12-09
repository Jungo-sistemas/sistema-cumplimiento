{{--
    Selector de varias opciones con checkboxes, búsqueda y botón "Aplicar" (envía el formulario
    que lo contiene). Las opciones elegidas viajan como name[]; si se eligen todas y se pasa
    allValue, viaja solo name=allValue (URL corta y "todas" sigue significando todas aunque se
    agreguen opciones nuevas).

    <x-multi-select name="empresas" :options="[1 => 'Videnci', 2 => 'IBPME']" :selected="[1]"
                    :disabled="[2 => 'Credenciales vencidas']"
                    all-value="todas" placeholder="Selecciona empresas…" all-label="Todas las empresas"
                    :unit="['empresa', 'empresas']" />

    disabled: [valor => motivo] de opciones que se ven pero no se pueden elegir (en gris, con el
    motivo); "Seleccionar todas" y "todas" no las incluyen.
--}}
@props([
    'name',
    'options'     => [],
    'selected'    => [],
    'disabled'    => [],
    'allValue'    => null,
    'placeholder' => 'Selecciona…',
    'allLabel'    => 'Todas',
    'unit'        => ['opción', 'opciones'],
])

@php
    $items = collect($options)->map(fn ($label, $value) => [
        'value'    => (string) $value,
        'label'    => $label,
        'disabled' => array_key_exists($value, $disabled),
        'hint'     => $disabled[$value] ?? null,
    ])->values();
    $selectable = $items->reject(fn ($i) => $i['disabled'])->pluck('value');
    $initial = array_values(array_intersect(array_map('strval', (array) $selected), $selectable->all()));
@endphp

<div x-data="{
        open: false,
        search: '',
        items: @js($items),
        selected: @js($initial),
        get selectable() { return this.items.filter(i => ! i.disabled) },
        get filtered() {
            const q = this.search.trim().toLowerCase();
            return q ? this.items.filter(i => i.label.toLowerCase().includes(q)) : this.items;
        },
        get allSelected() { return this.selectable.length > 0 && this.selected.length === this.selectable.length },
        get label() {
            if (! this.selected.length) return @js($placeholder);
            if (this.allSelected) return @js($allLabel);
            if (this.selected.length === 1) return this.items.find(i => i.value === this.selected[0])?.label ?? '';
            return this.selected.length + ' ' + @js($unit[1]);
        },
        toggle(value) {
            this.selected = this.selected.includes(value)
                ? this.selected.filter(v => v !== value)
                : [...this.selected, value];
        },
        apply(event) {
            this.open = false;
            this.$nextTick(() => event.target.closest('form').requestSubmit());
        },
     }"
     @keydown.escape.window="open = false"
     @click.outside="open = false"
     {{ $attributes->merge(['class' => 'relative']) }}>

    <button type="button" @click="open = ! open"
            class="mt-1 flex w-full items-center justify-between gap-2 rounded-md border border-gray-300 bg-white px-3 py-2 text-left text-sm font-normal focus:border-brand focus:outline-none focus:ring-1 focus:ring-brand"
            :class="selected.length ? 'text-gray-900' : 'text-gray-500'">
        <span class="truncate" x-text="label"></span>
        <x-icon name="chevron" class="h-4 w-4 shrink-0 text-gray-400 transition-transform" ::class="{ 'rotate-180': open }" />
    </button>

    {{-- Lo que se envía con el formulario. --}}
    <template x-if="@js($allValue) && allSelected">
        <input type="hidden" name="{{ $name }}" value="{{ $allValue }}">
    </template>
    <template x-if="! (@js($allValue) && allSelected)">
        <div>
            <template x-for="value in selected" :key="value">
                <input type="hidden" name="{{ $name }}[]" :value="value">
            </template>
        </div>
    </template>

    <div x-show="open" x-transition.opacity x-cloak
         class="absolute left-0 z-30 mt-1 w-72 max-w-[90vw] rounded-lg border border-gray-200 bg-white text-sm font-normal text-gray-700 shadow-lg">
        <div class="border-b border-gray-100 p-2">
            <input type="text" x-model="search" placeholder="Buscar…" @keydown.enter.prevent
                   class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
        </div>

        <div class="flex items-center justify-between px-3 py-2 text-xs font-semibold">
            <button type="button" @click="selected = selectable.map(i => i.value)" class="text-brand hover:underline">Seleccionar todas</button>
            <button type="button" @click="selected = []" class="text-gray-500 hover:underline">Quitar todas</button>
        </div>

        <ul class="max-h-64 overflow-y-auto py-1">
            <template x-for="item in filtered" :key="item.value">
                <li>
                    <label class="flex items-center gap-2 px-3 py-1.5"
                           :class="item.disabled ? 'cursor-not-allowed text-gray-400' : 'cursor-pointer hover:bg-gray-50'"
                           :title="item.hint ?? ''">
                        <input type="checkbox" class="rounded border-gray-300 text-brand focus:ring-brand disabled:bg-gray-100"
                               :checked="selected.includes(item.value)" :disabled="item.disabled" @change="toggle(item.value)">
                        <span class="min-w-0 flex-1">
                            <span class="block truncate" x-text="item.label"></span>
                            <span x-show="item.hint" class="block text-xs text-red-500" x-text="item.hint"></span>
                        </span>
                    </label>
                </li>
            </template>
            <li x-show="! filtered.length" class="px-3 py-2 text-gray-500">Sin resultados</li>
        </ul>

        <div class="flex items-center justify-between border-t border-gray-100 p-2">
            <span class="text-xs text-gray-500" x-text="selected.length + ' de ' + selectable.length"></span>
            <button type="button" @click="apply($event)" :disabled="! selected.length"
                    class="rounded-md bg-brand px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-40">
                Aplicar
            </button>
        </div>
    </div>
</div>
