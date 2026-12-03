<x-layouts.vigia title="Mis documentos">
    <x-slot name="breadcrumb">
        <span>Procesos</span>
        <span class="text-gray-400">›</span>
        <span class="font-medium text-gray-700">Mis documentos</span>
    </x-slot>

    @include('mi-espacio.partials.header', [
        'title'    => 'Mis documentos',
        'subtitle' => 'Consulta los procesos que te aplican. Siempre ves la última versión aprobada.',
    ])

    @php
        $multiCompany = $companies->count() > 1;
        $tabUrl = fn ($t) => route('mi-espacio.documents', ['tab' => $t]);
    @endphp

    @if($missingCompany)
        <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 px-5 py-4 text-[15px] text-amber-900">
            <p class="font-semibold">No tienes una empresa asignada.</p>
            <p class="mt-1">Necesitas una empresa para ver los procesos. Pide a un administrador que te la asigne. Mientras tanto solo ves los documentos donde te mencionan.</p>
        </div>
    @endif

    {{-- Pestañas: Te mencionan / Procesos de mi empresa --}}
    <div class="mb-6 flex gap-1 border-b border-gray-200">
        @foreach([
            'menciones' => 'Te mencionan' . ($mentionsCount ? " ({$mentionsCount})" : ''),
            'empresa'   => $multiCompany || $companies->isEmpty() ? 'Procesos de mis empresas' : 'Procesos de mi empresa',
        ] as $key => $label)
            <a href="{{ $tabUrl($key) }}"
               @class([
                   '-mb-px border-b-2 px-4 py-3 text-[15px] font-semibold transition',
                   'border-brand text-brand' => $tab === $key,
                   'border-transparent text-gray-500 hover:text-brand' => $tab !== $key,
               ])>{{ $label }}</a>
        @endforeach
    </div>

    @if($tab === 'empresa' && $companies->isNotEmpty())
        {{-- Filtros: buscador, empresa (si tiene varias) y carpeta (tipo de proceso) --}}
        <form method="GET" action="{{ route('mi-espacio.documents') }}"
              class="mb-5 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
            <input type="hidden" name="tab" value="empresa">
            <input type="search" name="q" value="{{ $search }}" placeholder="Buscar por código o nombre..."
                   class="h-12 w-full rounded-xl border-gray-200 px-4 text-[15px] focus:border-brand focus:ring-brand sm:w-80">
            @if($multiCompany)
                <select name="company_id" onchange="this.form.submit()"
                        class="h-12 w-full rounded-xl border-gray-200 px-4 text-[15px] focus:border-brand focus:ring-brand sm:w-64">
                    <option value="">Todas mis empresas</option>
                    @foreach($companies as $company)
                        <option value="{{ $company->id }}" @selected($selectedCompany?->id === $company->id)>{{ $company->procesos_name }}</option>
                    @endforeach
                </select>
            @endif
            <select name="process_type_id" onchange="this.form.submit()"
                    class="h-12 w-full rounded-xl border-gray-200 px-4 text-[15px] focus:border-brand focus:ring-brand sm:w-72">
                <option value="">Todas las carpetas</option>
                @foreach($folders as $folder)
                    <option value="{{ $folder->id }}" @selected($selectedFolder === $folder->id)>
                        {{ $folder->sort_order ? str_pad($folder->sort_order, 2, '0', STR_PAD_LEFT) . ' · ' : '' }}{{ $folder->name }}
                    </option>
                @endforeach
            </select>
            @if($search !== '' || $selectedFolder || ($multiCompany && $selectedCompany))
                <a href="{{ $tabUrl('empresa') }}" class="text-sm font-semibold text-brand hover:underline">Limpiar filtros</a>
            @endif
        </form>
    @elseif($tab === 'menciones' && $mentionsCount > 0)
        <form method="GET" action="{{ route('mi-espacio.documents') }}" class="mb-5 sm:w-96">
            <input type="hidden" name="tab" value="menciones">
            <input type="search" name="q" value="{{ $search }}" placeholder="Buscar por código o nombre..."
                   class="h-12 w-full rounded-xl border-gray-200 px-4 text-[15px] focus:border-brand focus:ring-brand">
        </form>
    @endif

    @if($tab === 'empresa' && $companies->isEmpty())
        <div class="rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center text-[15px] text-gray-600">
            No hay procesos de empresa que mostrar.
        </div>

    @else
        {{-- Lista: menciones o procedimientos de sus empresas --}}
        @include('mi-espacio.partials.documents-table', [
            'showCompany' => $tab === 'menciones' || ($multiCompany && ! $selectedCompany),
            'emptyText'   => match (true) {
                $search !== ''           => 'Ningún documento coincide con la búsqueda.',
                $tab === 'menciones'     => 'Ningún documento publicado te menciona todavía.',
                (bool) $selectedFolder   => 'Esta carpeta no tiene procesos publicados.',
                default                  => 'No hay procesos publicados.',
            },
        ])

        @if($documents instanceof \Illuminate\Contracts\Pagination\Paginator && $documents->hasPages())
            <div class="mt-4">{{ $documents->links() }}</div>
        @endif
    @endif
</x-layouts.vigia>
