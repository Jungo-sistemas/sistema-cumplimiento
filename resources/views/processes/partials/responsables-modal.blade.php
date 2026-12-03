{{-- Ventana "Responsables" de la lista de procesos (solo admins). Se abre con el lápiz de la columna
     Responsable: $dispatch('editar-responsables', { id, proceso, buscar, guardar, lista }).
     Busca personas por nombre o correo (las del grupo con acceso a la empresa del proceso), las va
     agregando, se pueden quitar, y al guardar actualiza la celda sin recargar la página. --}}
<div x-data="{
        abierto: false,
        p: {},
        lista: [],
        q: '',
        resultados: [],
        buscando: false,
        guardando: false,
        error: '',
        temporizador: null,
        abrir(datos) {
            this.p = datos;
            this.lista = datos.lista ?? [];
            this.q = '';
            this.resultados = [];
            this.error = '';
            this.guardando = false;
            this.abierto = true;
            this.$nextTick(() => this.$refs.buscar.focus());
        },
        buscarPersonas() {
            clearTimeout(this.temporizador);
            const q = this.q.trim();
            if (q.length < 2) { this.resultados = []; return; }
            this.temporizador = setTimeout(async () => {
                this.buscando = true;
                try {
                    const r = await fetch(this.p.buscar + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                    this.resultados = r.ok ? await r.json() : [];
                } finally { this.buscando = false; }
            }, 250);
        },
        yaEsta(id) { return this.lista.some(r => r.id === id) },
        agregar(persona) {
            if (! this.yaEsta(persona.id)) this.lista.push({ id: persona.id, name: persona.name });
            this.q = '';
            this.resultados = [];
            this.$refs.buscar.focus();
        },
        quitar(id) { this.lista = this.lista.filter(r => r.id !== id) },
        async guardar() {
            this.guardando = true;
            this.error = '';
            try {
                const r = await fetch(this.p.guardar, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                    },
                    body: JSON.stringify({ responsables: this.lista.map(r => r.id) }),
                });
                if (! r.ok) throw new Error();
                const datos = await r.json();
                window.dispatchEvent(new CustomEvent('responsables-actualizados', { detail: { id: this.p.id, responsables: datos.responsables } }));
                this.abierto = false;
            } catch (e) {
                this.error = 'No se pudo guardar. Intenta de nuevo.';
            } finally {
                this.guardando = false;
            }
        },
     }"
     @editar-responsables.window="abrir($event.detail)"
     @keydown.escape.window="abierto = false"
     x-show="abierto" x-cloak
     class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-gray-900/50 p-4 backdrop-blur-sm sm:py-16">

    <div @click.outside="abierto = false" x-show="abierto" x-transition
         class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
        <div class="flex items-start justify-between gap-4 border-b border-gray-200 pb-4">
            <div class="min-w-0">
                <h2 class="text-lg font-bold text-gray-900">Responsables</h2>
                <p class="mt-0.5 truncate text-sm text-gray-500" x-text="p.proceso"></p>
            </div>
            <button type="button" @click="abierto = false" class="rounded-lg border border-gray-200 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">Cerrar</button>
        </div>

        {{-- Los actuales: el primero es el principal (el que sale en la lista). --}}
        <div class="mt-4">
            <p class="mb-2 text-sm font-semibold text-gray-900">Asignados</p>
            <div class="flex flex-wrap gap-2">
                <template x-for="(r, i) in lista" :key="r.id">
                    <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-semibold"
                          :class="i === 0 ? 'bg-brand text-white' : 'bg-brand-50 text-brand'">
                        <span x-text="r.name"></span>
                        <span x-show="i === 0" class="text-[11px] font-normal opacity-80">principal</span>
                        <button type="button" @click="quitar(r.id)" class="ml-0.5 opacity-70 hover:opacity-100" :aria-label="'Quitar a ' + r.name">×</button>
                    </span>
                </template>
                <p x-show="! lista.length" class="text-sm text-gray-500">Sin responsables. Busca a una persona para agregarla.</p>
            </div>
        </div>

        <div class="relative mt-5">
            <label for="buscar-responsable" class="mb-2 block text-sm font-semibold text-gray-900">Agregar persona</label>
            <input id="buscar-responsable" type="search" x-ref="buscar" x-model="q" @input="buscarPersonas()" autocomplete="off"
                   @keydown.enter.prevent="resultados.length && agregar(resultados[0])"
                   placeholder="Escribe un nombre o correo..."
                   class="h-11 w-full rounded-lg border-gray-200 text-[15px] focus:border-brand focus:ring-brand">
            <div x-show="q.trim().length >= 2" x-cloak
                 class="absolute z-10 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white py-1 shadow-lg">
                <template x-for="persona in resultados" :key="persona.id">
                    <button type="button" @click="agregar(persona)" :disabled="yaEsta(persona.id)"
                            class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-gray-50 disabled:cursor-default disabled:opacity-50">
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-gray-900" x-text="persona.name"></span>
                            <span class="block truncate text-xs text-gray-500" x-text="persona.email + (persona.role ? ' · ' + persona.role : '')"></span>
                        </span>
                        <span class="shrink-0 text-xs font-semibold" :class="yaEsta(persona.id) ? 'text-gray-400' : 'text-brand'"
                              x-text="yaEsta(persona.id) ? 'Ya está' : 'Agregar'"></span>
                    </button>
                </template>
                <p x-show="buscando" class="px-3 py-2 text-sm text-gray-500">Buscando…</p>
                <p x-show="! buscando && ! resultados.length" class="px-3 py-2 text-sm text-gray-500">Nadie coincide (solo salen personas con acceso a la empresa del proceso).</p>
            </div>
        </div>

        <p class="mt-3 text-xs text-gray-500">A quien agregues le llega el aviso de que ya tiene acceso al proceso.</p>
        <p x-show="error" x-text="error" class="mt-3 text-sm font-semibold text-red-600"></p>

        <div class="mt-6 flex justify-end gap-3">
            <button type="button" @click="abierto = false" class="rounded-lg border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancelar</button>
            <button type="button" @click="guardar()" :disabled="guardando"
                    class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-60">
                <span x-text="guardando ? 'Guardando…' : 'Guardar'"></span>
            </button>
        </div>
    </div>
</div>
