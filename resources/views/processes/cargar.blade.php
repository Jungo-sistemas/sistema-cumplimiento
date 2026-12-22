<x-layouts.vigia :title="$isAnnex ? 'Cargar anexo' : 'Cargar proceso'">

    <x-slot name="breadcrumb">
        <a href="{{ route('processes.index') }}" class="text-gray-500 hover:underline">Procesos</a>
        <span class="mx-2 text-gray-400">/</span>
        @if($selectedCompanyId)
            <a href="{{ route('processes.index', ['company_id' => $selectedCompanyId]) }}" class="text-gray-500 hover:underline">
                {{ $companies->firstWhere('id', $selectedCompanyId)?->procesos_name ?? 'Empresa' }}
            </a>
            <span class="mx-2 text-gray-400">/</span>
        @endif
        <span class="text-gray-700 font-medium">{{ $isAnnex ? 'Cargar anexo' : 'Cargar proceso' }}</span>
    </x-slot>

    <div x-data="cargarForm({
            approvalMode: @js(old('approval_mode', 'approved')),
            replacing: @js($replacing ? ['id' => $replacing->id, 'code' => $replacing->code, 'name' => $replacing->name, 'company' => $replacing->company?->procesos_name] : null),
            searchUrl: @js(route('processes.cargar.outdated', $isAnnex ? ['anexo' => 1] : [])),
        })">

        {{-- ENCABEZADO --}}
        <div class="mb-6">
            <h1 class="text-2xl font-semibold text-brand">{{ $isAnnex ? 'Cargar anexo existente' : 'Cargar proceso existente' }}</h1>
            <p class="text-sm text-gray-500 mt-1">
                Para documentos ya redactados fuera del sistema — indica abajo si ya fue aprobado antes de
                subirlo, o si necesita pasar por el flujo de aprobación de aquí.
            </p>
        </div>

        @if($errors->any())
            <div class="mb-5 rounded-lg border border-red-200 bg-red-50 p-3 text-red-800 text-sm">
                <ul class="list-disc list-inside space-y-0.5">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST"
              action="{{ route('processes.storeCargar') }}"
              enctype="multipart/form-data">
            @csrf

            {{-- DOS COLUMNAS --}}
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">

                {{-- ── COLUMNA IZQUIERDA: Identificación ── --}}
                <div class="bg-white border rounded-xl shadow-sm overflow-hidden">
                    <div class="px-5 py-3.5 border-b bg-brand">
                        <h2 class="text-sm font-semibold text-white">Identificación del documento</h2>
                    </div>
                    <div class="p-5 space-y-4">

                        {{-- Reemplazar un desactualizado (opcional) --}}
                        <div class="rounded-lg border p-3" :class="replaceOn ? 'border-brand bg-brand-50' : 'border-gray-200'">
                            <label class="flex items-start gap-2 cursor-pointer">
                                <input type="checkbox" x-model="replaceOn" @change="if (!replaceOn) clearReplacing()"
                                       class="mt-0.5 rounded border-gray-300 text-brand focus:ring-brand">
                                <span>
                                    <span class="block text-sm font-semibold text-gray-800">Reemplaza a un documento desactualizado</span>
                                    <span class="block text-xs text-gray-500">Al guardar, el desactualizado se envía a Obsoleto y ya no se puede regresar a Procedimientos.</span>
                                </span>
                            </label>

                            <div x-show="replaceOn" x-cloak class="mt-3">
                                <input type="hidden" name="replaces_id" :value="replacing ? replacing.id : ''" :disabled="!replaceOn">

                                <template x-if="replacing">
                                    <div class="flex items-start justify-between gap-3 rounded-md border border-gray-200 bg-white px-3 py-2">
                                        <div class="min-w-0">
                                            <p class="font-mono text-xs text-gray-500" x-text="replacing.code"></p>
                                            <p class="text-sm font-medium text-gray-800" x-text="replacing.name"></p>
                                            <p class="text-xs text-gray-400" x-text="replacing.company"></p>
                                        </div>
                                        <button type="button" @click="clearReplacing()" class="text-xs text-brand hover:underline shrink-0">Cambiar</button>
                                    </div>
                                </template>

                                <div x-show="!replacing" class="relative">
                                    <input type="text" x-model="query" @input.debounce.300ms="search()"
                                           placeholder="Busca por código, ej. P-COM-001"
                                           class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
                                    <p x-show="loading" class="text-xs text-gray-400 mt-1">Buscando…</p>
                                    <p x-show="!loading && searched && results.length === 0" class="text-xs text-gray-500 mt-1">
                                        No hay desactualizados con ese código.
                                    </p>
                                    <ul x-show="results.length" class="mt-1 max-h-64 overflow-y-auto rounded-md border border-gray-200 bg-white divide-y divide-gray-100">
                                        <template x-for="r in results" :key="r.id">
                                            <li>
                                                <button type="button" @click="pick(r)" class="w-full text-left px-3 py-2 hover:bg-gray-50">
                                                    <span class="font-mono text-xs text-gray-500" x-text="r.code"></span>
                                                    <span class="block text-sm text-gray-800" x-text="r.name"></span>
                                                    <span class="block text-xs text-gray-400" x-text="[r.company, r.process_type].filter(Boolean).join(' · ')"></span>
                                                </button>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                                @error('replaces_id')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        {{-- Empresa --}}
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">Empresa</label>
                            <div class="w-full rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700"
                                 x-text="replacing?.company || @js($companies->firstWhere('id', $selectedCompanyId)?->procesos_name ?? auth()->user()->company?->procesos_name ?? '—')">
                            </div>
                            {{-- Al reemplazar, el servidor usa la empresa del desactualizado. --}}
                            <input type="hidden" name="company_id" value="{{ $selectedCompanyId ?? auth()->user()->company_id }}">
                        </div>

                        {{-- Tipo de proceso + Tipo de documento en fila --}}
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                    Tipo de proceso <span class="text-red-500">*</span>
                                </label>
                                <select name="process_type_id" x-ref="process_type_id"
                                        class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('process_type_id') border-red-400 @enderror">
                                    <option value="">— Seleccionar —</option>
                                    @foreach($processTypes as $pt)
                                        <option value="{{ $pt->id }}" {{ old('process_type_id', request('process_type_id')) == $pt->id ? 'selected' : '' }}>
                                            {{ $pt->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('process_type_id')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                    Tipo de documento <span class="text-red-500">*</span>
                                </label>
                                <select name="document_type" x-ref="document_type"
                                        class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('document_type') border-red-400 @enderror">
                                    <option value="">— Seleccionar —</option>
                                    @foreach($documentTypes as $dt)
                                        <option value="{{ $dt }}" {{ old('document_type') === $dt ? 'selected' : '' }}>
                                            {{ $dt }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('document_type')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        {{-- Impacto para evaluación (opcional; también se cambia desde el listado) --}}
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                Nivel de impacto
                                @if($isAnnex)
                                    <span class="normal-case font-normal text-gray-400">(opcional)</span>
                                @else
                                    <span class="text-red-500">*</span>
                                @endif
                            </label>
                            <select name="evaluation_impact" x-ref="evaluation_impact" @unless($isAnnex) required @endunless
                                    class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('evaluation_impact') border-red-400 @enderror">
                                <option value="">{{ $isAnnex ? '— Sin definir —' : '— Seleccionar —' }}</option>
                                @foreach(\App\Models\Regulation::EVALUATION_IMPACTS as $val => $lbl)
                                    <option value="{{ $val }}" {{ old('evaluation_impact') === $val ? 'selected' : '' }}>{{ $lbl }}</option>
                                @endforeach
                            </select>
                            <p class="text-xs text-gray-400 mt-1">Define cada cuánto se audita el proceso.</p>
                            @error('evaluation_impact')
                                <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Si es anexo lo decide la pestaña desde la que se entró (Procesos o Anexos). --}}
                        @if($isAnnex)
                            <input type="hidden" name="is_annex" value="1">
                        @endif

                        {{-- Nombre --}}
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                Nombre del documento <span class="text-red-500">*</span>
                            </label>
                            <input type="text"
                                   name="nombre" x-ref="nombre"
                                   value="{{ old('nombre') }}"
                                   placeholder="{{ $isAnnex ? 'Ej: Formato de Alta de Proveedores' : 'Ej: Procedimiento de Alta de Proveedores' }}"
                                   class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('nombre') border-red-400 @enderror">
                            @error('nombre')
                                <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Código --}}
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                Código <span class="text-red-500">*</span>
                            </label>
                            <input type="text"
                                   name="codigo" x-ref="codigo"
                                   value="{{ old('codigo') }}"
                                   placeholder="Ej: P-COM-001"
                                   class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('codigo') border-red-400 @enderror">
                            @error('codigo')
                                <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Elaborado + Aprobado en fila --}}
                        <div class="grid grid-cols-1 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                    Elaborado por <span class="text-red-500">*</span>
                                </label>
                                <input type="text"
                                       name="quien_elabora" x-ref="quien_elabora"
                                       value="{{ old('quien_elabora') }}"
                                       placeholder="Ej: Juan Pérez — Jefe de Compras"
                                       class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('quien_elabora') border-red-400 @enderror">
                                @error('quien_elabora')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                    Aprobado por <span class="text-red-500">*</span>
                                </label>
                                <input type="text"
                                       name="quien_aprueba" x-ref="quien_aprueba"
                                       value="{{ old('quien_aprueba') }}"
                                       placeholder="Ej: María López — Directora de Operaciones"
                                       class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('quien_aprueba') border-red-400 @enderror">
                                @error('quien_aprueba')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        {{-- Estado de aprobación --}}
                        <div class="pt-2 border-t border-gray-100">
                            <label class="block text-xs font-medium text-gray-500 mb-2 uppercase tracking-wide">
                                Estado de aprobación <span class="text-red-500">*</span>
                            </label>

                            <div class="inline-flex rounded-lg border border-gray-300 p-1 gap-1">
                                <label class="flex items-center px-3 py-2 rounded-md text-sm font-semibold cursor-pointer transition"
                                       :class="approvalMode === 'approved' ? 'bg-brand text-white' : 'text-gray-600 hover:bg-gray-50'">
                                    <input type="radio" name="approval_mode" value="approved" x-model="approvalMode" class="sr-only">
                                    Ya está aprobado
                                </label>
                                <label class="flex items-center px-3 py-2 rounded-md text-sm font-semibold cursor-pointer transition"
                                       :class="approvalMode === 'flow' ? 'bg-brand text-white' : 'text-gray-600 hover:bg-gray-50'">
                                    <input type="radio" name="approval_mode" value="flow" x-model="approvalMode" class="sr-only">
                                    Enviar a flujo de aprobación
                                </label>
                            </div>

                            <p x-show="approvalMode === 'approved'" class="text-xs text-gray-500 mt-2">
                                El documento se registra directamente como
                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-green-100 text-green-700 text-xs font-medium">aprobado</span>.
                            </p>

                            {{-- El nivel de impacto no se pide aquí para no agregar un paso extra a
                                 la carga — se elige después desde "Asignar flujo" en la tabla de
                                 procedimientos, igual que cualquier reglamento nuevo creado con el
                                 wizard de IA. --}}
                            <p x-show="approvalMode === 'flow'" class="text-xs text-gray-500 mt-2">
                                El documento queda
                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-yellow-100 text-yellow-700 text-xs font-medium">sin flujo asignado</span>
                                — podrás elegir el nivel de impacto y a los aprobadores desde "Asignar flujo" en la tabla de procedimientos.
                            </p>
                        </div>

                    </div>
                </div>

                {{-- ── COLUMNA DERECHA: Archivo y vigencia ── --}}
                <div class="bg-white border rounded-xl shadow-sm overflow-hidden">
                    <div class="px-5 py-3.5 border-b bg-brand">
                        <h2 class="text-sm font-semibold text-white">Archivo y vigencia</h2>
                        <p class="text-blue-200 text-xs mt-0.5">Sube el PDF y define las fechas de vigencia.</p>
                    </div>
                    <div class="p-5 space-y-4">

                        {{-- Zona de carga de archivo --}}
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                Archivo (PDF o imagen) <span class="text-red-500">*</span>
                            </label>
                            <label class="relative flex flex-col items-center justify-center w-full h-32 border-2 border-dashed rounded-lg cursor-pointer transition
                                          border-gray-300 bg-gray-50 hover:bg-brand-50 hover:border-brand"
                                   :class="fileName ? 'border-brand bg-blue-50' : ''">
                                <div class="flex flex-col items-center gap-1.5 text-center px-4">
                                    <template x-if="!fileName">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7 text-gray-400" fill="none"
                                             viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                  d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                                        </svg>
                                    </template>
                                    <template x-if="fileName">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7 text-brand" fill="none"
                                             viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                  d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                                        </svg>
                                    </template>
                                    <span class="text-sm font-medium"
                                          :class="fileName ? 'text-brand' : 'text-gray-500'"
                                          x-text="fileName || 'Haz clic para seleccionar archivo'"></span>
                                    <span x-show="!fileName" class="text-xs text-gray-400">PDF, Word, Excel o PowerPoint — máx. 10 MB</span>
                                </div>
                                <input type="file"
                                       name="file"
                                       accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx"
                                       class="sr-only"
                                       @change="fileName = $event.target.files[0]?.name ?? ''">
                            </label>
                            @error('file')
                                <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                            @enderror
                            <p class="text-xs text-gray-400 mt-1">PDF, Word, Excel o PowerPoint — máx. 10 MB</p>
                        </div>

                        {{-- Fechas --}}
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                    Fecha de emisión
                                </label>
                                <input type="date"
                                       name="issued_at"
                                       value="{{ old('issued_at') }}"
                                       class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('issued_at') border-red-400 @enderror">
                                @error('issued_at')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1 uppercase tracking-wide">
                                    Fecha de vencimiento
                                    <span x-show="approvalMode === 'approved'" class="text-red-500">*</span>
                                </label>
                                <input type="date"
                                       name="valid_until"
                                       value="{{ old('valid_until') }}"
                                       :required="approvalMode === 'approved'"
                                       class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand @error('valid_until') border-red-400 @enderror">
                                @error('valid_until')
                                    <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                                @enderror
                                <p x-show="approvalMode === 'flow'" class="text-xs text-gray-400 mt-1">
                                    Se asignará automáticamente cuando se apruebe.
                                </p>
                            </div>
                        </div>

                        {{-- Nota informativa --}}
                        <div class="rounded-lg bg-blue-50 border border-blue-100 px-4 py-3 text-xs text-blue-700 flex gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 mt-0.5 text-blue-400" fill="none"
                                 viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                      d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                            </svg>
                            <span x-show="approvalMode === 'approved'">El documento quedará registrado como <strong>versión 1</strong> y se marcará como vigente de forma inmediata.</span>
                            <span x-show="approvalMode === 'flow'">El documento quedará registrado como <strong>versión 1</strong>, sin flujo asignado — asígnalo desde la tabla de procedimientos para que entre en revisión.</span>
                        </div>

                    </div>
                </div>

            </div>{{-- fin grid --}}

            {{-- ── ACCIONES ── --}}
            <div class="mt-6 flex items-center justify-end gap-3">
                <a href="{{ route('processes.index', array_filter(['company_id' => $selectedCompanyId, 'anexos' => $isAnnex ? 1 : null])) }}"
                   class="px-5 py-2 rounded-md border border-gray-300 bg-white text-sm font-semibold text-gray-700 hover:bg-gray-50">
                    Cancelar
                </a>
                <button type="submit"
                        class="px-6 py-2 rounded-md bg-brand text-white text-sm font-semibold hover:bg-brand-dark">
                    {{ $isAnnex ? 'Guardar anexo' : 'Guardar procedimiento' }}
                </button>
            </div>

        </form>
    </div>

    <script>
        function cargarForm({ approvalMode, replacing, searchUrl }) {
            return {
                fileName: '',
                approvalMode,
                replaceOn: !!replacing,
                replacing,
                query: '',
                results: [],
                loading: false,
                searched: false,
                async search() {
                    const q = this.query.trim();
                    this.searched = false;
                    if (q.length < 2) { this.results = []; return; }
                    this.loading = true;
                    try {
                        const res = await fetch(searchUrl + (searchUrl.includes('?') ? '&' : '?') + 'q=' + encodeURIComponent(q),
                            { headers: { 'Accept': 'application/json' } });
                        // Solo vale la respuesta de lo último que se escribió.
                        if (q === this.query.trim()) {
                            this.results = res.ok ? await res.json() : [];
                            this.searched = true;
                        }
                    } finally {
                        this.loading = false;
                    }
                },
                // Llena el formulario con los datos del desactualizado; se pueden corregir antes de guardar.
                pick(r) {
                    this.replacing = r;
                    this.results = [];
                    this.query = '';
                    const set = (ref, value) => { if (this.$refs[ref] && value) this.$refs[ref].value = value; };
                    set('codigo', r.code);
                    set('nombre', r.name);
                    set('process_type_id', r.process_type_id);
                    set('document_type', r.document_type);
                    set('evaluation_impact', r.evaluation_impact);
                    set('quien_elabora', r.quien_elabora);
                    set('quien_aprueba', r.quien_aprueba);
                },
                clearReplacing() {
                    this.replacing = null;
                    this.results = [];
                    this.searched = false;
                },
            };
        }
    </script>

</x-layouts.vigia>
