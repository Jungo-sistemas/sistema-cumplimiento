{{-- Selector de hora de la auditoría: un botón con la hora elegida que abre las horas de trabajo
     (7 a. m. a 8 p. m.) y los minutos en cuartos de hora, más "Otro minuto" para escribir cualquiera
     (p. ej. :20). Lee y escribe la variable "hora" (HH:MM)
     del x-data de la ventana que lo incluye y la manda como campo "hora". Variable: $id. --}}
<div class="relative"
     x-data="{
        reloj: false,
        otro: '',
        horasReloj: Array.from({ length: 14 }, (_, i) => i + 7),
        minutosReloj: ['00', '15', '30', '45'],
        horaDe(valor) { return valor ? parseInt(String(valor).slice(0, 2), 10) : null },
        minutoDe(valor) { return valor ? String(valor).slice(3, 5) : '00' },
        doce(h) { return ((h + 11) % 12) + 1 },
        sufijo(h) { return h < 12 ? 'a. m.' : 'p. m.' },
        texto(valor) {
            if (! valor) return 'Elige la hora';
            const h = this.horaDe(valor);
            return this.doce(h) + ':' + this.minutoDe(valor) + ' ' + this.sufijo(h);
        },
        elegirHora(h) { hora = String(h).padStart(2, '0') + ':' + this.minutoDe(hora) },
        elegirMinuto(m) { hora = String(this.horaDe(hora) ?? 10).padStart(2, '0') + ':' + m },
     }"
     @click.outside="reloj = false"
     @keydown.escape.stop="reloj = false">
    <input type="hidden" name="hora" :value="hora ? String(hora).slice(0, 5) : ''">

    <button type="button" id="{{ $id }}"
            @click="reloj = ! reloj; otro = hora && ! minutosReloj.includes(minutoDe(hora)) ? minutoDe(hora) : ''"
            :class="reloj ? 'border-brand ring-1 ring-brand' : 'border-gray-200 hover:border-gray-300'"
            class="flex h-12 w-full items-center justify-between rounded-lg border bg-white px-3 text-left text-[15px] text-gray-900 transition">
        <span class="flex items-center gap-2.5">
            <svg class="h-5 w-5 text-brand" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 7v5l3 2"/></svg>
            <span x-text="texto(hora)" :class="hora ? 'font-semibold' : 'text-gray-400'"></span>
        </span>
        <svg class="h-4 w-4 text-gray-400 transition" :class="reloj && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
    </button>

    {{-- Ancho y bajo: abre hacia la izquierda sobre la fecha, para que la ventana no tenga que hacer scroll. --}}
    <div x-show="reloj" x-cloak x-transition.origin.top.right
         class="absolute right-0 z-20 mt-2 w-[38rem] max-w-[calc(100vw-3rem)] rounded-xl border border-gray-200 bg-white p-4 shadow-lg">
        <p class="mb-2 text-xs font-bold uppercase tracking-wider text-gray-400">Hora</p>
        <div class="grid grid-cols-4 gap-1.5 sm:grid-cols-7">
            <template x-for="h in horasReloj" :key="h">
                <button type="button" @click="elegirHora(h)"
                        :class="horaDe(hora) === h ? 'bg-brand text-white' : 'bg-gray-50 text-gray-700 hover:bg-brand-50 hover:text-brand'"
                        class="rounded-lg px-1 py-2 text-sm font-semibold transition">
                    <span x-text="doce(h)"></span><span class="ml-0.5 text-[11px] font-normal opacity-75" x-text="h < 12 ? 'am' : 'pm'"></span>
                </button>
            </template>
        </div>

        {{-- Minutos, otro minuto (p. ej. :20, se escribe a mano) y Listo, en una sola fila. --}}
        <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-gray-100 pt-3">
            <span class="text-xs font-bold uppercase tracking-wider text-gray-400">Minutos</span>
            <div class="flex gap-1.5">
                <template x-for="m in minutosReloj" :key="m">
                    <button type="button" @click="elegirMinuto(m); otro = ''"
                            :class="hora && minutoDe(hora) === m ? 'bg-brand text-white' : 'bg-gray-50 text-gray-700 hover:bg-brand-50 hover:text-brand'"
                            class="w-12 rounded-lg py-2 text-sm font-semibold transition" x-text="':' + m"></button>
                </template>
            </div>
            <div class="flex items-center gap-1.5">
                <label for="{{ $id }}-minuto" class="text-sm text-gray-500">Otro:</label>
                <div class="flex items-center rounded-lg border px-2"
                     :class="hora && ! minutosReloj.includes(minutoDe(hora)) ? 'border-brand ring-1 ring-brand' : 'border-gray-200'">
                    <span class="text-sm font-semibold text-gray-500">:</span>
                    <input id="{{ $id }}-minuto" type="text" inputmode="numeric" maxlength="2" placeholder="20"
                           x-model="otro"
                           @input="otro = otro.replace(/\D/g, ''); const n = parseInt(otro, 10);
                                   if (! isNaN(n) && n >= 0 && n <= 59) elegirMinuto(String(n).padStart(2, '0'))"
                           @keydown.enter.prevent="reloj = false"
                           class="w-9 border-0 p-1.5 text-center text-sm font-semibold text-gray-900 focus:ring-0">
                </div>
            </div>
            <button type="button" @click="reloj = false"
                    class="ml-auto rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark">Listo</button>
        </div>
        <p class="mt-2 text-xs text-gray-400">Hora de México</p>
    </div>
</div>
