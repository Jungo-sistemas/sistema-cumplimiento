{{-- Aviso en vivo bajo la fecha y hora, y la confirmación al guardar, cuando la auditoría sería con
     menos de las horas mínimas. Usa los métodos de auditScheduling() (scheduling-helpers). --}}
<div x-show="pocaAnticipacion()" x-cloak
     class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
    <svg class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
    <p>
        La auditoría sería <strong x-text="faltanTexto()"></strong>, menos de <span x-text="minHoras"></span> horas.
        Se puede, pero te pediremos confirmarlo y los auditados reciben el aviso en ese momento.
    </p>
</div>
<input type="hidden" name="confirmar_poca_anticipacion" :value="confirmado ? 1 : 0">

<div x-show="confirmando" x-cloak x-transition.opacity
     class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/50 p-4"
     @keydown.escape.stop="confirmando = false">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl" @click.outside="confirmando = false">
        <div class="flex items-start gap-4">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-amber-100">
                <svg class="h-6 w-6 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
            </div>
            <div>
                <h3 class="text-lg font-bold text-gray-900">¿Programar con menos de <span x-text="minHoras"></span> horas?</h3>
                <p class="mt-2 text-[15px] text-gray-700">
                    La auditoría sería <strong x-text="faltanTexto()"></strong>
                    (<span x-text="fechaTexto()"></span>).
                </p>
                <p class="mt-2 text-sm text-gray-600">
                    Si continúas, a los auditados les llega el aviso por correo en este momento y quien administra
                    las auditorías lo verá en sus notificaciones.
                </p>
            </div>
        </div>
        <div class="mt-6 flex justify-end gap-3">
            <button type="button" @click="confirmando = false"
                    class="rounded-lg border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancelar</button>
            <button type="button" @click="confirmar()"
                    class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-600">Sí, programar y avisar</button>
        </div>
    </div>
</div>
