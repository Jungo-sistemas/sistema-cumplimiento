<x-layouts.vigia title="Flujos de aprobación de inversión">

    <x-slot name="breadcrumb">
        <a href="{{ route('investment-requests.my-approvals') }}" class="text-gray-500 hover:text-gray-700">Mis aprobaciones de inversión</a>
        <span class="mx-2 text-gray-300">/</span>
        <span class="text-gray-700 font-medium">Flujos de aprobación</span>
    </x-slot>

    <h1 class="text-2xl font-semibold text-brand">Flujos de aprobación de inversión</h1>
    <p class="mt-1 text-sm text-gray-500 max-w-3xl">
        Los flujos de Anexos 8 donde apruebas. Puedes agregar o quitar personas, cambiar a quién le toca cada puesto
        y el orden. Los cambios aplican a las solicitudes que se capturen después; las que ya están en flujo siguen con el suyo.
    </p>

    @if(session('success'))
        <div class="mt-4 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>
    @endif

    <script>
        window.investmentFlowPeople = @js($people);

        window.investmentFlowEditor = (pasos) => ({
            pasos: pasos.map((p, i) => ({ ...p, key: i + '-' + (p.user_id ?? 'x'), q: '', buscando: false })),
            siguiente: pasos.length,
            cambios: false,
            resultados(paso) {
                const q = paso.q.trim().toLowerCase();
                if (q.length < 2) return [];
                return window.investmentFlowPeople
                    .filter(p => (p.name + ' ' + p.email).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
                        .includes(q.normalize('NFD').replace(/[̀-ͯ]/g, '')))
                    .slice(0, 8);
            },
            yaEsta(id) { return this.pasos.some(p => p.user_id === id) },
            elegir(paso, persona) {
                paso.user_id = persona.id;
                paso.name = persona.name;
                paso.invited = persona.invited;
                paso.missing = false;
                paso.q = '';
                paso.buscando = false;
                this.cambios = true;
            },
            agregar() {
                this.pasos.push({ key: 'n' + this.siguiente++, position: '', user_id: null, name: '', approver_name: '', missing: false, invited: false, q: '', buscando: true });
                this.cambios = true;
            },
            quitar(i) { this.pasos.splice(i, 1); this.cambios = true; },
            mover(i, d) {
                const j = i + d;
                if (j < 0 || j >= this.pasos.length) return;
                [this.pasos[i], this.pasos[j]] = [this.pasos[j], this.pasos[i]];
                this.cambios = true;
            },
        });
    </script>

    <datalist id="puestos-inversion">
        @foreach($positions as $position)
            <option value="{{ $position }}">
        @endforeach
    </datalist>

    <div class="mt-6 space-y-6">
        @foreach($entities as $entity)
            @php
                $pasos = $entity->steps->map(fn ($s) => [
                    'position'      => $s->position,
                    'user_id'       => $s->user_id,
                    'name'          => $s->user?->name ?? $s->approver_name,
                    'approver_name' => $s->approver_name,
                    'missing'       => $s->user_id === null,
                    'invited'       => $s->user && $s->user->status !== 'active',
                ])->values();
            @endphp

            <form id="flujo-{{ $entity->id }}" method="POST" action="{{ route('investment-requests.flows.update', $entity) }}"
                  x-data="investmentFlowEditor(@js($pasos))"
                  class="scroll-mt-6 rounded-xl border border-gray-200 bg-white shadow-sm">
                @csrf
                @method('PUT')

                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-100 px-5 py-4">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-900">{{ $entity->name }}</h2>
                        <p class="text-xs text-gray-500">
                            {{ $entity->holding ?: 'Sin tenedora' }} · {{ $entity->company?->name ?? 'A nivel grupo' }}
                            @if($entity->flow_edited_at)
                                · Último cambio: {{ $entity->flowEditor?->name ?? 'alguien' }}, {{ $entity->flow_edited_at->format('d/m/Y H:i') }}
                            @endif
                        </p>
                    </div>
                    <span x-show="cambios" x-cloak class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Cambios sin guardar</span>
                </div>

                <ol class="divide-y divide-gray-100">
                    <template x-for="(paso, i) in pasos" :key="paso.key">
                        <li class="flex flex-wrap items-center gap-3 px-5 py-3">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                                  :class="paso.user_id ? 'bg-brand text-white' : 'bg-gray-200 text-gray-500'" x-text="i + 1"></span>

                            <input type="text" list="puestos-inversion" x-model="paso.position" @input="cambios = true"
                                   :name="'steps[' + i + '][position]'" required maxlength="50" placeholder="Puesto"
                                   class="w-44 rounded-md border-gray-300 text-sm">

                            <input type="hidden" :name="'steps[' + i + '][user_id]'" :value="paso.user_id ?? ''">
                            <input type="hidden" :name="'steps[' + i + '][approver_name]'" :value="paso.approver_name ?? ''">

                            {{-- Persona: el nombre y "Cambiar", o el buscador --}}
                            <div class="relative min-w-[16rem] flex-1">
                                <div x-show="! paso.buscando" class="flex items-center gap-2 text-sm">
                                    <span :class="paso.user_id ? 'font-medium text-gray-900' : 'text-gray-400'" x-text="paso.name || 'Sin persona'"></span>
                                    <span x-show="paso.missing" class="text-xs text-amber-700">(sin usuario)</span>
                                    <span x-show="paso.invited" class="text-xs text-amber-700">(no ha aceptado la invitación)</span>
                                    <button type="button" @click="paso.buscando = true; $nextTick(() => $el.closest('li').querySelector('input[type=search]').focus())"
                                            class="text-xs font-semibold text-blue-600 hover:underline">Cambiar</button>
                                </div>
                                <div x-show="paso.buscando" x-cloak>
                                    <input type="search" x-model="paso.q" autocomplete="off"
                                           @keydown.enter.prevent="resultados(paso).length && elegir(paso, resultados(paso)[0])"
                                           @keydown.escape.prevent="paso.buscando = false; paso.q = ''"
                                           placeholder="Escribe un nombre o correo..."
                                           class="w-full rounded-md border-gray-300 text-sm">
                                    <div x-show="paso.q.trim().length >= 2"
                                         class="absolute z-10 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white py-1 shadow-lg">
                                        <template x-for="persona in resultados(paso)" :key="persona.id">
                                            <button type="button" @click="elegir(paso, persona)" :disabled="yaEsta(persona.id) && paso.user_id !== persona.id"
                                                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-gray-50 disabled:cursor-default disabled:opacity-50">
                                                <span class="min-w-0">
                                                    <span class="block truncate text-sm font-semibold text-gray-900" x-text="persona.name"></span>
                                                    <span class="block truncate text-xs text-gray-500" x-text="persona.email + (persona.invited ? ' · invitación pendiente' : '')"></span>
                                                </span>
                                                <span class="shrink-0 text-xs font-semibold" :class="yaEsta(persona.id) ? 'text-gray-400' : 'text-brand'"
                                                      x-text="yaEsta(persona.id) ? 'Ya está' : 'Elegir'"></span>
                                            </button>
                                        </template>
                                        <p x-show="! resultados(paso).length" class="px-3 py-2 text-sm text-gray-500">Nadie coincide.</p>
                                    </div>
                                    <button type="button" x-show="paso.name" @click="paso.buscando = false; paso.q = ''"
                                            class="mt-1 text-xs text-gray-500 hover:underline">Cancelar</button>
                                </div>
                            </div>

                            <div class="flex shrink-0 items-center gap-1">
                                <button type="button" @click="mover(i, -1)" :disabled="i === 0" title="Subir"
                                        class="rounded-md border border-gray-200 px-2 py-1 text-sm text-gray-600 hover:bg-gray-50 disabled:opacity-30">↑</button>
                                <button type="button" @click="mover(i, 1)" :disabled="i === pasos.length - 1" title="Bajar"
                                        class="rounded-md border border-gray-200 px-2 py-1 text-sm text-gray-600 hover:bg-gray-50 disabled:opacity-30">↓</button>
                                <button type="button" @click="quitar(i)" :disabled="pasos.length === 1" title="Quitar del flujo"
                                        class="rounded-md border border-red-200 px-2 py-1 text-sm text-red-600 hover:bg-red-50 disabled:opacity-30">Quitar</button>
                            </div>
                        </li>
                    </template>
                </ol>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 px-5 py-4">
                    <button type="button" @click="agregar()" class="text-sm font-semibold text-blue-600 hover:underline">+ Agregar persona</button>
                    <div class="flex items-center gap-3">
                        <p class="text-xs text-gray-500">Aprueban uno tras otro, en este orden.</p>
                        <button type="submit" :disabled="! cambios"
                                class="rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-50">
                            Guardar flujo
                        </button>
                    </div>
                </div>
            </form>
        @endforeach
    </div>
</x-layouts.vigia>
