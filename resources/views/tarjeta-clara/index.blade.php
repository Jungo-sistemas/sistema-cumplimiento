{{-- Flujos › Administración de Gastos de Tarjeta Clara. Datos de clara_transactions (API de Clara). --}}
<x-layouts.vigia :title="$section['label']">
    <x-slot name="breadcrumb">
        <span>Flujos</span>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Tarjeta Clara</span>
    </x-slot>

    @php
        $k = $report['kpis'];
        $money = fn ($n) => '$' . number_format((float) $n, 0);
        $moneyFull = fn ($n) => '$' . number_format((float) $n, 2);
        $pct = fn ($n) => $n === null ? '—' : number_format($n, 1) . '%';
        $hasFilters = collect($filters)->filter()->isNotEmpty();
        $today = \Carbon\CarbonImmutable::now(config('services.clara.timezone', 'America/Mexico_City'))->toDateString();
        // Encabezado ordenable (clic: ascendente / descendente). Ver el script data-clara-sort al final.
        $sortTh = 'cursor-pointer select-none whitespace-nowrap hover:text-gray-700';
        $sortIcon = '<span data-sort-icon class="ml-1 text-gray-300">↕</span>';
        // Botón "Buscar folio": solo administradores y solo compras más viejas que la ventana de la
        // lista de facturas (las demás se buscan solas en la siguiente actualización).
        $folioButton = fn ($row) => $canFetchFolio && $row['operation_date'] && $row['operation_date'] < $folioCutoff;
        $statusPill = [
            'authorized'   => 'bg-green-50 text-green-700',
            'rejected'     => 'bg-red-50 text-red-700',
            'pending'      => 'bg-amber-50 text-amber-800',
        ];
        $grayPill = 'bg-gray-100 text-gray-700';
        $period = $options['from'] ? (\Illuminate\Support\Carbon::parse($options['from'])->locale('es')->isoFormat('D MMM YYYY')
            . ' – ' . \Illuminate\Support\Carbon::parse($options['to'])->locale('es')->isoFormat('D MMM YYYY')) : null;
        $syncCounts = collect($syncStatus)->countBy('state');
        $syncProblems = collect($syncStatus)->whereIn('state', ['error', 'blocked']);
        $isSingle = count($syncStatus) === 1;
        $approvalPill = [
            'approved'       => 'bg-green-50 text-green-700',
            'needs_approval' => 'bg-amber-50 text-amber-800',
            'rejected'       => 'bg-red-50 text-red-700',
        ];
        $statuses = \App\Services\Clara\ClaraSpendSummary::STATUSES;
        $approvals = \App\Services\Clara\ClaraSpendSummary::APPROVAL_STATUSES;
        $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->locale('es')->isoFormat('D MMM YYYY');
    @endphp

    {{-- ENCABEZADO --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex items-start gap-4">
            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand">
                <x-icon :name="$section['icon']" class="h-6 w-6" />
            </div>
            <div>
                <h1 class="text-2xl font-semibold text-brand">Gastos de Tarjeta Clara</h1>
                <p class="mt-1 text-sm text-gray-600">
                    Gasto corporativo por empresa, persona y categoría{{ $period ? ' · ' . $period : '' }}
                </p>
            </div>
        </div>

        <div class="flex items-center gap-2">
            @if($canImport)
                <button type="button" x-data @click="$dispatch('open-modal', 'clara-import')"
                        class="inline-flex items-center gap-2 rounded-md border border-brand bg-white px-4 py-2 text-sm font-semibold text-brand hover:bg-brand-50">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0l-4 4m4-4l4 4M4 20h16"/></svg>
                    Importar Excel
                </button>
            @endif

            <button type="button" disabled title="Próximamente"
                    class="inline-flex cursor-not-allowed items-center gap-2 rounded-md bg-brand/40 px-4 py-2 text-sm font-semibold text-white">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16"/></svg>
                Exportar Excel
            </button>

            @if($warnings)
                {{-- Avisos: gris sin avisos; ámbar con contador si hay credenciales por vencer o muchas llamadas. --}}
                <button type="button" x-data @click="$dispatch('open-modal', 'clara-warnings')"
                        title="{{ $warnings['count'] ? 'Ver avisos' : 'Sin avisos' }}"
                        @class([
                            'relative inline-flex h-10 w-10 items-center justify-center rounded-md border',
                            'border-gray-300 bg-white text-gray-400 hover:bg-gray-50' => ! $warnings['count'],
                            'border-amber-300 bg-amber-50 text-amber-600 hover:bg-amber-100' => $warnings['count'],
                        ])>
                    <x-icon name="alert" class="h-5 w-5" />
                    @if($warnings['count'])
                        <span class="absolute -right-1.5 -top-1.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-yellow-400 px-1.5 text-xs font-bold text-yellow-900">{{ $warnings['count'] }}</span>
                    @endif
                </button>
            @endif
        </div>
    </div>

    @if($warnings)
        @php
            $calls = $warnings['calls'];
            $barColor = $calls['pct'] >= 100 ? 'bg-red-500' : ($calls['isWarning'] ? 'bg-amber-400' : 'bg-brand');
        @endphp
        <x-modal name="clara-warnings" maxWidth="2xl">
            <div class="border-b border-gray-100 px-6 py-4">
                <h2 class="text-lg font-semibold text-gray-900">Avisos de Tarjeta Clara</h2>
                <p class="text-sm text-gray-500">Consumo de la API y vigencia de las credenciales.</p>
            </div>

            <div class="max-h-[70vh] space-y-6 overflow-y-auto px-6 py-5 text-sm">
                {{-- Llamadas del mes --}}
                <section>
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold text-gray-900">Llamadas a la API · {{ $calls['month'] }}</h3>
                        @if($calls['warningAccounts'])
                            <span class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800">
                                {{ $calls['warningAccounts'] }} {{ $calls['warningAccounts'] === 1 ? 'empresa' : 'empresas' }} sobre el {{ $calls['warnPct'] }}%
                            </span>
                        @elseif($calls['isWarning'])
                            <span class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Consumo alto</span>
                        @endif
                    </div>
                    <div class="mt-3 flex items-baseline justify-between">
                        <span class="text-2xl font-extrabold text-brand-ink">{{ number_format($calls['remaining']) }}</span>
                        <span class="text-gray-500">de {{ number_format($calls['limit']) }} disponibles (suma de los límites por empresa)</span>
                    </div>
                    <div class="mt-2 h-2 w-full rounded-full bg-gray-100">
                        <div class="h-2 rounded-full {{ $barColor }}" style="width: {{ round($calls['pct'], 1) }}%"></div>
                    </div>
                    <p class="mt-2 text-xs text-gray-500">
                        Usadas: {{ number_format($calls['used']) }}
                        ({{ number_format($calls['synced']) }} del sistema + {{ number_format($calls['reserved']) }} apartadas para pruebas).
                        El límite de cada empresa es la mitad del acuerdo con Clara (la otra mitad es de otro desarrollo,
                        cuyas llamadas no se ven aquí). El dato oficial está en el portal de Clara › Insights.
                    </p>

                    @if($calls['byAccount'])
                        @php $hasOther = $calls['byKind']['other'] > 0; @endphp
                        {{-- Desglose del mes por tipo de llamada (clara_sync_runs). --}}
                        <div class="mt-3 overflow-x-auto">
                            <table class="w-full whitespace-nowrap text-xs">
                                <thead class="text-left uppercase tracking-wide text-gray-500">
                                    <tr>
                                        <th class="py-1.5 pr-2">Empresa</th>
                                        <th class="px-2 py-1.5 text-right" title="Actualizaciones del día (y búsquedas manuales de folio)">Actualiz.</th>
                                        <th class="px-2 py-1.5 text-right" title="Llave de acceso, una vez al día por empresa">Token</th>
                                        <th class="px-2 py-1.5 text-right" title="Páginas de movimientos, 100 por llamada">Pagos</th>
                                        <th class="px-2 py-1.5 text-right" title="Páginas de la lista de facturas, 100 por llamada">Lista fact.</th>
                                        <th class="px-2 py-1.5 text-right" title="Facturas consultadas una por una (automático o botón Buscar folio)">Fact. indiv.</th>
                                        @if($hasOther)
                                            <th class="px-2 py-1.5 text-right" title="Llamadas de antes del desglose: solo se guardó el total">Sin desglose</th>
                                        @endif
                                        <th class="px-2 py-1.5 text-right">Usadas</th>
                                        <th class="px-2 py-1.5 text-right" title="Límite mensual de esta empresa para este sistema">Límite</th>
                                        <th class="py-1.5 pl-2 text-right">%</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 text-sm">
                                    @foreach($calls['byAccount'] as $row)
                                        <tr>
                                            <td class="py-1.5 pr-2 text-gray-700">{{ $row['name'] }}</td>
                                            <td class="px-2 py-1.5 text-right text-gray-600">
                                                {{ $row['runs'] }}
                                                @if($row['manual_runs'])
                                                    <span class="text-xs text-gray-400" title="Búsquedas manuales de folio">+{{ $row['manual_runs'] }} man.</span>
                                                @endif
                                            </td>
                                            <td class="px-2 py-1.5 text-right text-gray-600">{{ number_format($row['token']) }}</td>
                                            <td class="px-2 py-1.5 text-right text-gray-600">{{ number_format($row['transactions']) }}</td>
                                            <td class="px-2 py-1.5 text-right text-gray-600">{{ number_format($row['invoice_list']) }}</td>
                                            <td class="px-2 py-1.5 text-right text-gray-600">{{ number_format($row['invoice_single']) }}</td>
                                            @if($hasOther)
                                                <td class="px-2 py-1.5 text-right text-gray-400">{{ number_format($row['other']) }}</td>
                                            @endif
                                            <td class="px-2 py-1.5 text-right font-semibold text-gray-900">{{ number_format($row['calls']) }}</td>
                                            <td class="px-2 py-1.5 text-right text-gray-500">{{ number_format($row['limit']) }}</td>
                                            <td class="py-1.5 pl-2 text-right">
                                                <span @class([
                                                    'rounded-full px-2 py-0.5 text-xs font-semibold',
                                                    'bg-red-50 text-red-700'     => $row['pct'] >= 100,
                                                    'bg-amber-50 text-amber-800' => $row['isWarning'] && $row['pct'] < 100,
                                                    'text-gray-500'              => ! $row['isWarning'],
                                                ])>{{ number_format($row['pct'], $row['pct'] > 0 && $row['pct'] < 1 ? 1 : 0) }}%</span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="border-t border-gray-200 text-sm font-semibold text-gray-900">
                                    <tr>
                                        <td class="py-1.5 pr-2">Total</td>
                                        <td></td>
                                        <td class="px-2 py-1.5 text-right">{{ number_format($calls['byKind']['token']) }}</td>
                                        <td class="px-2 py-1.5 text-right">{{ number_format($calls['byKind']['transactions']) }}</td>
                                        <td class="px-2 py-1.5 text-right">{{ number_format($calls['byKind']['invoice_list']) }}</td>
                                        <td class="px-2 py-1.5 text-right">{{ number_format($calls['byKind']['invoice_single']) }}</td>
                                        @if($hasOther)
                                            <td class="px-2 py-1.5 text-right text-gray-400">{{ number_format($calls['byKind']['other']) }}</td>
                                        @endif
                                        <td class="px-2 py-1.5 text-right">{{ number_format($calls['synced']) }}</td>
                                        <td class="px-2 py-1.5 text-right text-gray-500">{{ number_format($calls['limit']) }}</td>
                                        <td class="py-1.5 pl-2 text-right">{{ number_format($calls['synced'] * 100 / max(1, $calls['limit']), 0) }}%</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        @if($hasOther)
                            <p class="mt-2 text-xs text-gray-500">"Sin desglose": llamadas de antes de que se guardara el tipo; solo se conoce su total.</p>
                        @endif
                    @else
                        <p class="mt-3 text-gray-500">Este mes el sistema todavía no ha llamado a Clara.</p>
                    @endif
                </section>

                {{-- Credenciales --}}
                <section>
                    <h3 class="font-semibold text-gray-900">Credenciales de la API</h3>
                    @if($warnings['expired']->isEmpty() && $warnings['expiring']->isEmpty())
                        <p class="mt-2 flex items-center gap-2 text-gray-600">
                            <x-icon name="check" class="h-4 w-4 text-green-600" />
                            Todas las credenciales están vigentes por más de {{ \App\Models\ClaraAccount::EXPIRY_WARNING_DAYS }} días.
                        </p>
                    @else
                        <ul class="mt-2 divide-y divide-gray-100">
                            @foreach($warnings['expired'] as $account)
                                <li class="flex items-center justify-between gap-3 py-2">
                                    <span class="text-gray-800">{{ $account->name }}</span>
                                    <span class="rounded-full bg-red-50 px-2.5 py-0.5 text-xs font-semibold text-red-700">
                                        Vencida desde {{ $account->credentials_expire_at->format('d/m/Y') }}
                                    </span>
                                </li>
                            @endforeach
                            @foreach($warnings['expiring'] as $account)
                                @php $days = (int) now()->startOfDay()->diffInDays($account->credentials_expire_at->copy()->startOfDay()); @endphp
                                <li class="flex items-center justify-between gap-3 py-2">
                                    <span class="text-gray-800">{{ $account->name }}</span>
                                    <span class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800">
                                        Vence en {{ $days }} {{ $days === 1 ? 'día' : 'días' }} ({{ $account->credentials_expire_at->format('d/m/Y') }})
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-xs text-gray-500">Las credenciales se renuevan en el portal de Clara › Integrations › Clara API (duran máximo 360 días).</p>
                    @endif
                </section>
            </div>

            <div class="flex justify-end border-t border-gray-100 px-6 py-4">
                <button type="button" x-on:click="$dispatch('close-modal', 'clara-warnings')"
                        class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                    Cerrar
                </button>
            </div>
        </x-modal>
    @endif

    @if($canImport)
        @php
            $import = session('clara_import');
            $importErrors = $errors->getBag('claraImport');
        @endphp
        {{-- IMPORTAR EXCEL: 1) subir y revisar empresas · 2) confirmar equivalencias e importar --}}
        <x-modal name="clara-import" maxWidth="2xl" :show="(bool) $import || $importErrors->any()">
            <div class="border-b border-gray-100 px-6 py-4">
                <div class="flex items-center justify-between gap-4">
                    <h2 class="text-lg font-semibold text-gray-900">Importar transacciones desde Excel</h2>
                    <a href="{{ route('tarjeta-clara.imports.index') }}" class="shrink-0 text-sm font-semibold text-brand hover:underline">Ver historial</a>
                </div>
                <p class="text-sm text-gray-500">
                    Usa el reporte de transacciones que se descarga del portal de Clara. No gasta llamadas a la API
                    y no duplica: lo que ya existe se actualiza.
                </p>
            </div>

            @if($importErrors->any())
                <div class="mx-6 mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    @foreach($importErrors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            @if(! $import)
                <form method="POST" action="{{ route('tarjeta-clara.import.preview') }}" enctype="multipart/form-data"
                      x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <div class="px-6 py-5 text-sm">
                        <label for="clara-archivo" class="block font-medium text-gray-700">Archivo (.xlsx, máximo 20 MB)</label>
                        <input id="clara-archivo" type="file" name="archivo" accept=".xlsx" required
                               class="mt-2 block w-full text-sm text-gray-700 file:mr-4 file:rounded-md file:border-0 file:bg-brand-50 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-brand hover:file:bg-brand-100">
                        <p class="mt-3 text-gray-500">
                            Primero revisamos el archivo y te mostramos qué empresas trae para que confirmes a qué cuenta
                            corresponde cada una. Todavía no se guarda nada.
                        </p>
                    </div>
                    <div class="flex justify-end gap-2 border-t border-gray-100 px-6 py-4">
                        <button type="button" x-on:click="$dispatch('close-modal', 'clara-import')"
                                class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="sending"
                                class="inline-flex items-center gap-2 rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-60">
                            <span x-show="! sending">Revisar archivo</span>
                            <span x-show="sending" x-cloak>Revisando…</span>
                        </button>
                    </div>
                </form>
            @else
                <form method="POST" action="{{ route('tarjeta-clara.import.store') }}"
                      x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <div class="max-h-[60vh] overflow-y-auto px-6 py-5 text-sm">
                        <p class="text-gray-700">
                            <span class="font-semibold">{{ $import['name'] }}</span> ·
                            {{ number_format($import['rows']) }} transacciones de {{ count($import['companies']) }}
                            {{ count($import['companies']) === 1 ? 'empresa' : 'empresas' }}.
                            Confirma a qué cuenta corresponde cada empresa del Excel; la equivalencia se guarda para la próxima vez.
                        </p>

                        {{-- Transacciones que ya existen (mismo uuid): no se duplican; se avisa qué les cambiaría. --}}
                        @if(($import['existing'] ?? 0) > 0 || ($import['duplicates'] ?? 0) > 0)
                            <div x-data="{ details: false }" @class([
                                'mt-4 rounded-md border px-4 py-3',
                                'border-amber-300 bg-amber-50 text-amber-900' => $import['changed'] > 0,
                                'border-gray-200 bg-gray-50 text-gray-700' => $import['changed'] === 0,
                            ])>
                                <div class="flex items-start gap-2">
                                    <x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0" />
                                    <div class="space-y-1">
                                        @if($import['existing'] > 0)
                                            <p>
                                                <span class="font-semibold">{{ number_format($import['existing']) }}</span> transacciones ya existen en el sistema y no se duplican.
                                                @if($import['changed'] > 0)
                                                    <span class="font-semibold">{{ number_format($import['changed']) }}</span> cambiarían con este archivo;
                                                @endif
                                                {{ number_format($import['unchanged']) }} quedan igual.
                                            </p>
                                        @endif
                                        @if($import['duplicates'] > 0)
                                            <p>El archivo trae {{ number_format($import['duplicates']) }} {{ $import['duplicates'] === 1 ? 'ID repetido' : 'IDs repetidos' }}: se toma la última fila de cada uno.</p>
                                        @endif
                                        @if($import['changed'] > 0)
                                            <div class="flex flex-wrap gap-1.5 pt-1">
                                                @foreach($import['fields'] as $field => $total)
                                                    <span class="rounded-full bg-white px-2 py-0.5 text-xs font-semibold text-amber-800 ring-1 ring-amber-200">
                                                        {{ \App\Services\Clara\ClaraExcelImporter::FIELD_LABELS[$field] ?? $field }}: {{ number_format($total) }}
                                                    </span>
                                                @endforeach
                                            </div>
                                            <button type="button" @click="details = ! details" class="pt-1 text-xs font-semibold underline">
                                                <span x-show="! details">Ver cambios</span>
                                                <span x-show="details" x-cloak>Ocultar cambios</span>
                                            </button>
                                        @endif
                                    </div>
                                </div>

                                @if($import['changed'] > 0)
                                    <div x-show="details" x-cloak class="mt-3 max-h-64 overflow-auto rounded border border-amber-200 bg-white">
                                        <table class="w-full text-left text-xs text-gray-700">
                                            <thead class="sticky top-0 bg-gray-50 text-gray-500">
                                                <tr>
                                                    <th class="px-2 py-1.5">Compra</th>
                                                    <th class="px-2 py-1.5">Campo</th>
                                                    <th class="px-2 py-1.5">Antes</th>
                                                    <th class="px-2 py-1.5">Después</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-100">
                                                @foreach($import['sample'] as $change)
                                                    <tr>
                                                        <td class="px-2 py-1.5">
                                                            <div class="font-medium text-gray-900">{{ $change['comercio'] ?? '—' }}</div>
                                                            <div class="text-gray-500">{{ $change['empresa'] }} · {{ $change['fecha'] ? $date($change['fecha']) : '—' }}</div>
                                                        </td>
                                                        <td class="px-2 py-1.5 font-semibold">{{ $change['campo'] }}</td>
                                                        <td class="px-2 py-1.5 text-red-700 line-through decoration-red-300">{{ $change['antes'] ?? 'vacío' }}</td>
                                                        <td class="px-2 py-1.5 text-green-700">{{ $change['despues'] ?? 'vacío' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                        @if(array_sum($import['fields']) > count($import['sample']))
                                            <p class="border-t border-gray-100 px-2 py-1.5 text-gray-500">
                                                Se muestran los primeros {{ count($import['sample']) }} cambios. Al importar, todos quedan en el historial.
                                            </p>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endif

                        <table class="mt-4 w-full text-left">
                            <thead class="text-xs uppercase tracking-wide text-gray-500">
                                <tr class="border-b border-gray-200">
                                    <th class="py-2 pr-3">Empresa en el Excel</th>
                                    <th class="py-2 pr-3 text-right">Transacciones</th>
                                    <th class="py-2 pr-3 text-right">Ya existen</th>
                                    <th class="py-2 pr-3">Periodo</th>
                                    <th class="py-2">Importar en la cuenta</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($import['companies'] as $index => $company)
                                    <tr>
                                        <td class="py-2 pr-3 font-semibold text-gray-900">{{ $company['label'] }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums">{{ number_format($company['count']) }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600">
                                            {{ number_format($company['existing'] ?? 0) }}
                                            @if(($company['changed'] ?? 0) > 0)
                                                <span class="block text-xs font-semibold text-amber-700">{{ number_format($company['changed']) }} con cambios</span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap py-2 pr-3 text-gray-600">
                                            @if($company['from'])
                                                {{ $date($company['from']) }} – {{ $date($company['to']) }}
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="py-2">
                                            <select name="cuentas[{{ $index }}]"
                                                    class="w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
                                                <option value="">— No importar —</option>
                                                @foreach($options['companies'] as $id => $name)
                                                    <option value="{{ $id }}" @selected((int) old("cuentas.$index", $company['suggested']) === $id)>{{ $name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>

                        <p class="mt-4 text-xs text-gray-500">
                            Si una transacción ya llegó por la API, se respetan sus montos y estado; del Excel solo se completan
                            correo, grupos, ubicación, aprobación y folio fiscal. Puede tardar un minuto con archivos grandes.
                        </p>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-gray-100 px-6 py-4">
                        <button type="submit" form="clara-import-cancel" :disabled="sending"
                                class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="sending"
                                class="inline-flex items-center gap-2 rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-60">
                            <span x-show="! sending">Importar</span>
                            <span x-show="sending" x-cloak>Importando…</span>
                        </button>
                    </div>
                </form>
                <form id="clara-import-cancel" method="POST" action="{{ route('tarjeta-clara.import.cancel') }}" class="hidden">
                    @csrf
                </form>
            @endif
        </x-modal>
    @endif

    @if(! $hasAccounts)
        <div class="mt-6 rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center text-gray-500">
            No tienes empresas con Tarjeta Clara. Si deberías verlas, pide a un administrador que revise tu acceso.
        </div>
    @else

    @unless($needsSelection)
    {{-- ESTADO DE ACTUALIZACIÓN (una vez al día por empresa, al consultarla) --}}
    <div x-data="{ open: false }" class="mt-4 rounded-lg border border-gray-200 bg-white px-4 py-3 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-gray-700">
                @if($updating)
                    <svg class="h-4 w-4 animate-spin text-brand" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                    <span>
                        Actualizando {{ count($updating) }} {{ count($updating) === 1 ? 'empresa' : 'empresas' }} con Clara…
                        @if($queueStuck)
                            <span class="font-semibold text-amber-700">La cola de trabajos parece detenida: avisa a soporte (falta correr php artisan queue:work).</span>
                        @elseif(request()->boolean('recargado'))
                            sigue en proceso; recarga en unos minutos.
                        @else
                            la página se recargará sola.
                        @endif
                    </span>
                    @if(request()->boolean('recargado') || $queueStuck)
                        <a href="{{ request()->fullUrl() }}" class="font-semibold text-brand hover:underline">Recargar</a>
                    @endif
                @elseif($isSingle)
                    @php $s = $syncStatus[0]; @endphp
                    <x-icon :name="in_array($s['state'], ['ok']) ? 'check' : 'clock'" class="h-4 w-4 {{ $s['state'] === 'ok' ? 'text-green-600' : 'text-gray-400' }}" />
                    <span>
                        {{ $s['syncedAt'] ? 'Datos de Clara al ' . $s['syncedAt']->locale('es')->isoFormat('D MMM YYYY, HH:mm') : 'Esta empresa todavía no tiene datos de Clara.' }}
                    </span>
                @else
                    <x-icon name="check" class="h-4 w-4 text-green-600" />
                    <span>{{ $syncCounts['ok'] ?? 0 }} de {{ count($syncStatus) }} empresas actualizadas hoy con Clara.</span>
                @endif
            </div>
            @if($syncProblems->isNotEmpty())
                <button type="button" @click="open = !open" class="font-semibold text-amber-700 hover:underline">
                    {{ $syncProblems->count() }} {{ $syncProblems->count() === 1 ? 'aviso' : 'avisos' }}
                </button>
            @endif
        </div>
        @if($syncProblems->isNotEmpty())
            <ul x-show="open" x-cloak class="mt-2 space-y-1 border-t border-gray-100 pt-2 text-amber-800">
                @foreach($syncProblems as $problem)
                    <li><span class="font-semibold">{{ $problem['name'] }}:</span> {{ $problem['message'] }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    @if($updating && ! $queueStuck && ! request()->boolean('recargado'))
        {{-- Una sola recarga automática: si la cola tarda más, el aviso se queda y basta recargar. --}}
        <script>
            setTimeout(() => {
                const url = new URL(window.location.href);
                url.searchParams.set('recargado', '1');
                window.location.replace(url);
            }, 20000);
        </script>
    @endif
    @endunless

    {{-- FILTROS --}}
    <form method="GET" action="{{ route('coming-soon', 'tarjeta-clara') }}"
          class="mt-6 grid grid-cols-1 items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-8">
        <div class="text-xs font-medium text-gray-600 xl:col-span-2">
            Empresas
            <x-multi-select name="empresas"
                            :options="$options['companies']"
                            :selected="is_array($filters['empresas']) ? $filters['empresas'] : ($filters['empresas'] ? array_keys($options['companies']) : [])"
                            :disabled="$options['blocked']"
                            :all-value="\App\Services\Clara\ClaraSpendSummary::ALL_COMPANIES"
                            placeholder="Selecciona empresas…"
                            all-label="Todas las empresas"
                            :unit="['empresa', 'empresas']" />
        </div>

        {{-- Rango de fechas en un solo campo (flatpickr, script al final del formulario). Envía desde / hasta. --}}
        <div class="text-xs font-medium text-gray-600">
            <label for="clara-rango">Fechas</label>
            <div class="relative mt-1">
                <input id="clara-rango" type="text" readonly data-clara-range
                       data-from="{{ $filters['desde'] }}" data-to="{{ $filters['hasta'] }}"
                       data-min="{{ $options['from'] }}" data-max="{{ $today }}"
                       placeholder="Todas las fechas"
                       class="w-full cursor-pointer rounded-md border-gray-300 pr-8 text-sm focus:border-brand focus:ring-brand">
                <input type="hidden" name="desde" value="{{ $filters['desde'] }}">
                <input type="hidden" name="hasta" value="{{ $filters['hasta'] }}">
                @if($filters['desde'] || $filters['hasta'])
                    <button type="button" data-clara-range-clear title="Quitar fechas (todas)"
                            class="absolute inset-y-0 right-0 flex w-8 items-center justify-center text-gray-400 hover:text-gray-700">&times;</button>
                @endif
            </div>
        </div>

        {{-- Corte de la tarjeta. Filtra por la fecha de inicio del periodo y limpia el rango de fechas. --}}
        <label class="text-xs font-medium text-gray-600">
            Periodo de facturación
            <select name="periodo" class="mt-1 w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand"
                    onchange="if (this.value) { this.form.desde.value = ''; this.form.hasta.value = ''; } this.form.submit()">
                <option value="">Todos</option>
                @foreach($options['periods'] ?? [] as $start => $label)
                    <option value="{{ $start }}" @selected(($filters['periodo'] ?? null) === $start)>{{ $label }}</option>
                @endforeach
            </select>
        </label>

        <label class="text-xs font-medium text-gray-600">
            Categoría
            <select name="categoria" onchange="this.form.submit()" class="mt-1 w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
                <option value="">Todas</option>
                @foreach($options['categories'] as $category)
                    <option value="{{ $category }}" @selected($filters['categoria'] === $category)>{{ $category }}</option>
                @endforeach
            </select>
        </label>

        <label class="text-xs font-medium text-gray-600">
            Información fiscal
            <select name="fiscal" onchange="this.form.submit()" class="mt-1 w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
                <option value="">Todas</option>
                <option value="con" @selected($filters['fiscal'] === 'con')>Con factura</option>
                <option value="sin" @selected($filters['fiscal'] === 'sin')>Sin factura</option>
            </select>
        </label>

        <label class="text-xs font-medium text-gray-600">
            Estado
            <select name="estado" onchange="this.form.submit()" class="mt-1 w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
                <option value="">Todos</option>
                @foreach($statuses as $key => $label)
                    <option value="{{ $key }}" @selected($filters['estado'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>

        <label class="text-xs font-medium text-gray-600">
            Titular o comercio
            <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="Buscar y Enter"
                   class="mt-1 w-full rounded-md border-gray-300 text-sm focus:border-brand focus:ring-brand">
        </label>

        @if($hasFilters)
            <div class="sm:col-span-2 lg:col-span-4 xl:col-span-8 flex items-center justify-between text-sm">
                <span class="text-gray-500">{{ number_format($k['all_count']) }} transacciones con estos filtros</span>
                <a href="{{ route('coming-soon', ['section' => 'tarjeta-clara', 'empresas' => $filters['empresas']]) }}" class="font-semibold text-brand hover:underline">Limpiar filtros</a>
            </div>
        @endif
    </form>

    {{-- Selector de rango de fechas (flatpickr por CDN, como Chart.js en esta pantalla). --}}
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
    <style>
        .flatpickr-day.selected, .flatpickr-day.startRange, .flatpickr-day.endRange,
        .flatpickr-day.selected:hover, .flatpickr-day.startRange:hover, .flatpickr-day.endRange:hover { background: #5B1690; border-color: #5B1690; }
        .flatpickr-day.inRange { background: #F3E8FF; border-color: #F3E8FF; box-shadow: -5px 0 0 #F3E8FF, 5px 0 0 #F3E8FF; }
    </style>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/es.js"></script>
    <script>
        (function () {
            const input = document.querySelector('[data-clara-range]');
            if (!input || !window.flatpickr) return;
            const form = input.closest('form');
            const ymd = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            const submitRange = (from, to) => {
                form.desde.value = from;
                form.hasta.value = to;
                if (form.periodo) form.periodo.value = ''; // rango y periodo no se combinan
                form.requestSubmit();
            };

            flatpickr(input, {
                mode: 'range',
                locale: 'es',
                dateFormat: 'Y-m-d',
                altInput: true,
                altFormat: 'j M Y',
                altInputClass: input.className,
                minDate: input.dataset.min || null,
                maxDate: input.dataset.max || null,
                defaultDate: [input.dataset.from, input.dataset.to].filter(Boolean),
                // Se aplica al elegir el segundo día del rango.
                onChange: dates => { if (dates.length === 2) submitRange(ymd(dates[0]), ymd(dates[1])); },
            });

            const clear = form.querySelector('[data-clara-range-clear]');
            if (clear) clear.addEventListener('click', () => submitRange('', ''));
        })();
    </script>

    @if($needsSelection)
        {{-- Al entrar no se consulta nada: cada empresa se actualiza con Clara solo cuando alguien la elige. --}}
        <div class="mt-6 rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-14 text-center">
            <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-50 text-brand">
                <x-icon :name="$section['icon']" class="h-6 w-6" />
            </div>
            <h2 class="text-lg font-semibold text-gray-900">Selecciona las empresas que deseas consultar</h2>
            <p class="mx-auto mt-2 max-w-md text-sm text-gray-600">
                Marca una o varias en el filtro "Empresas" de arriba y da Aplicar. Las que no se han actualizado hoy se traen de Clara en ese momento.
            </p>
        </div>
    @else

    {{-- INDICADORES --}}
    <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach([
            ['label' => 'Gasto total', 'value' => $money($k['total']), 'sub' => number_format($k['count']) . ' transacciones'],
            ['label' => 'Ticket promedio', 'value' => $money($k['average']), 'sub' => 'por transacción'],
            ['label' => 'Personal con gasto', 'value' => number_format($k['people']), 'sub' => 'titulares de tarjeta'],
            ['label' => 'Con información fiscal', 'value' => $pct($k['fiscal_pct']), 'sub' => $money($k['fiscal_amount']) . ' del gasto',
             'tone' => $k['fiscal_pct'] === null ? null : ($k['fiscal_pct'] >= 80 ? 'good' : 'warn')],
            ['label' => 'Sin información fiscal', 'value' => $money($k['unverified_amount']), 'sub' => 'gasto por comprobar', 'tone' => 'bad'],
        ] as $card)
            <div class="rounded-2xl border border-gray-200 bg-white p-5">
                <div class="text-sm font-medium text-gray-500">{{ $card['label'] }}</div>
                <div @class([
                    'mt-2 text-3xl font-extrabold tracking-tight',
                    'text-brand-ink' => empty($card['tone']),
                    'text-green-600' => ($card['tone'] ?? null) === 'good',
                    'text-amber-600' => ($card['tone'] ?? null) === 'warn',
                    'text-red-600'   => ($card['tone'] ?? null) === 'bad',
                ])>{{ $card['value'] }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ $card['sub'] }}</div>
            </div>
        @endforeach
    </div>

    @if($k['all_count'] === 0)
        <div class="mt-6 rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center text-gray-500">
            No hay transacciones con estos filtros.
        </div>
    @else
        {{-- GRÁFICAS --}}
        <div class="mt-6 grid grid-cols-1 gap-6 xl:grid-cols-3">
            <section class="rounded-2xl border border-gray-200 bg-white p-5 xl:col-span-2">
                <h2 class="text-lg font-semibold text-gray-900">Evolución mensual del gasto</h2>
                <p class="text-xs text-gray-500">Monto en MXN por mes de transacción</p>
                <div class="mt-4 h-72"><canvas id="claraChartMonth"></canvas></div>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Información fiscal</h2>
                <p class="text-xs text-gray-500">Proporción del gasto con y sin factura</p>
                <div class="relative mx-auto mt-4" style="max-width: 220px">
                    <canvas id="claraChartFiscal"></canvas>
                    <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-3xl font-bold text-gray-800">{{ $pct($k['fiscal_pct']) }}</span>
                        <span class="text-xs text-gray-500">con factura</span>
                    </div>
                </div>
                <div class="mt-4 space-y-1 text-sm text-gray-600">
                    <div class="flex items-center justify-between"><span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-sm bg-[#22C55E]"></span>Con factura</span><span class="font-semibold">{{ $money($k['fiscal_amount']) }}</span></div>
                    <div class="flex items-center justify-between"><span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-sm bg-[#DB0000]"></span>Sin factura</span><span class="font-semibold">{{ $money($k['unverified_amount']) }}</span></div>
                </div>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Gasto por empresa</h2>
                <p class="text-xs text-gray-500">Monto total en MXN</p>
                <div class="mt-4" style="height: {{ max(220, count($report['by_company']) * 30) }}px"><canvas id="claraChartCompany"></canvas></div>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Gasto por categoría</h2>
                <p class="text-xs text-gray-500">Categorías con mayor monto</p>
                <div class="mt-4 h-72"><canvas id="claraChartCategory"></canvas></div>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Gasto por grupo / puesto</h2>
                <p class="text-xs text-gray-500">Top 10 grupos por monto</p>
                <div class="mt-4 h-72"><canvas id="claraChartGroup"></canvas></div>
            </section>
        </div>

        {{-- TABLAS --}}
        <section x-data="{ tab: 'personas' }" class="mt-6 rounded-2xl border border-gray-200 bg-white">
            <div class="flex gap-6 border-b border-gray-200 px-5 pt-4">
                @foreach(['personas' => 'Top 15 personas', 'sin-factura' => 'Gasto sin factura', 'recientes' => 'Transacciones recientes'] as $key => $label)
                    <button type="button" @click="tab = '{{ $key }}'"
                            :class="tab === '{{ $key }}' ? 'border-brand text-brand' : 'border-transparent text-gray-500 hover:text-gray-700'"
                            class="-mb-px border-b-2 pb-3 text-sm font-semibold">{{ $label }}</button>
                @endforeach
            </div>

            {{-- Top personas --}}
            <div x-show="tab === 'personas'" class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200 bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                        <tr>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Titular{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Empresa{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Grupo{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-right {{ $sortTh }}">Monto{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-right {{ $sortTh }}">Prom. mensual{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-right {{ $sortTh }}"># Trans.{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-right {{ $sortTh }}">Con factura{!! $sortIcon !!}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @php $maxPerson = max(1, $report['top_people'][0]['total'] ?? 1); @endphp
                        @foreach($report['top_people'] as $person)
                            <tr class="hover:bg-gray-50">
                                <td class="px-5 py-3">
                                    <div class="font-medium text-gray-900">{{ $person['name'] }}</div>
                                    <div class="mt-1 h-1.5 w-full max-w-[180px] rounded-full bg-gray-100">
                                        <div class="h-1.5 rounded-full bg-brand" style="width: {{ round($person['total'] * 100 / $maxPerson) }}%"></div>
                                    </div>
                                </td>
                                <td class="px-5 py-3 text-gray-600">{{ $person['company'] }}</td>
                                <td class="px-5 py-3 text-gray-600">{{ $person['group'] }}</td>
                                <td data-sort-value="{{ $person['total'] }}" class="px-5 py-3 text-right font-semibold text-gray-900">{{ $money($person['total']) }}</td>
                                <td data-sort-value="{{ $person['monthly'] }}" class="px-5 py-3 text-right text-gray-600">{{ $money($person['monthly']) }}</td>
                                <td data-sort-value="{{ $person['count'] }}" class="px-5 py-3 text-right text-gray-600">{{ number_format($person['count']) }}</td>
                                <td data-sort-value="{{ $person['fiscal_pct'] ?? -1 }}" class="px-5 py-3 text-right">
                                    <span @class([
                                        'rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                        'bg-green-50 text-green-700' => $person['fiscal_pct'] >= 80,
                                        'bg-amber-50 text-amber-800' => $person['fiscal_pct'] < 80 && $person['fiscal_pct'] >= 50,
                                        'bg-red-50 text-red-700'     => $person['fiscal_pct'] < 50,
                                    ])>{{ $pct($person['fiscal_pct']) }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Gasto sin factura --}}
            <div x-show="tab === 'sin-factura'" x-cloak class="overflow-x-auto">
                <p class="px-5 pt-4 text-xs text-gray-500">
                    Transacciones autorizadas sin factura en Clara, de mayor a menor monto (máximo 50).
                    @if($canFetchFolio)
                        Las compras desde el {{ $date($folioCutoff) }} buscan su folio solas con la lista de facturas;
                        las anteriores muestran "Buscar folio" (1 llamada por compra).
                    @endif
                </p>
                <table class="mt-2 w-full text-sm">
                    <thead class="border-b border-gray-200 bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                        <tr>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Fecha{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Titular{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Empresa{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Comercio{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Categoría{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-right {{ $sortTh }}">Monto{!! $sortIcon !!}</th>
                            @if($canFetchFolio)
                                <th class="px-5 py-3"><span class="sr-only">Buscar folio</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($report['unverified'] as $row)
                            <tr class="hover:bg-gray-50">
                                <td data-sort-value="{{ $row['operation_date'] }}" class="whitespace-nowrap px-5 py-3 text-gray-600">{{ $date($row['operation_date']) }}</td>
                                <td class="px-5 py-3 font-medium text-gray-900">{{ $row['holder_name'] }}</td>
                                <td class="px-5 py-3 text-gray-600">{{ $row['company'] }}</td>
                                <td class="px-5 py-3 text-gray-600">{{ $row['merchant'] }}</td>
                                <td class="px-5 py-3 text-gray-600">{{ $row['category'] }}</td>
                                <td data-sort-value="{{ $row['amount_mxn'] }}" class="px-5 py-3 text-right font-semibold text-gray-900">{{ $moneyFull($row['amount_mxn']) }}</td>
                                @if($canFetchFolio)
                                    <td class="whitespace-nowrap px-5 py-3 text-right">
                                        @if($folioButton($row))
                                            <x-clara-folio-button :uuid="$row['uuid']" :description="$row['merchant'] . ' del ' . $date($row['operation_date'])" />
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canFetchFolio ? 7 : 6 }}" class="px-5 py-8 text-center text-gray-500">Todo el gasto de este filtro tiene factura.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Recientes --}}
            <div x-show="tab === 'recientes'" x-cloak class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200 bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                        <tr>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Fecha{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Titular{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Empresa{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Comercio{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Tarjeta{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-right {{ $sortTh }}">Monto{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Estado{!! $sortIcon !!}</th>
                            <th data-sort="text" class="px-5 py-3 {{ $sortTh }}">Aprobación{!! $sortIcon !!}</th>
                            <th data-sort="number" class="px-5 py-3 text-center {{ $sortTh }}">Factura{!! $sortIcon !!}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($report['latest'] as $row)
                            <tr class="hover:bg-gray-50">
                                <td data-sort-value="{{ $row['operation_date'] }}" class="whitespace-nowrap px-5 py-3 text-gray-600">{{ $date($row['operation_date']) }}</td>
                                <td class="px-5 py-3 font-medium text-gray-900">{{ $row['holder_name'] }}</td>
                                <td class="px-5 py-3 text-gray-600">{{ $row['company'] }}</td>
                                <td data-sort-value="{{ $row['merchant'] }}" class="px-5 py-3">
                                    <div class="text-gray-800">{{ $row['merchant'] }}</div>
                                    <div class="text-xs text-gray-500">{{ $row['category'] }}</div>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3 text-gray-600">•••• {{ $row['card_last4'] }}</td>
                                <td data-sort-value="{{ $row['amount_mxn'] }}" class="whitespace-nowrap px-5 py-3 text-right">
                                    <div @class(['font-semibold', 'text-gray-900' => $row['amount_mxn'] >= 0, 'text-green-700' => $row['amount_mxn'] < 0])>{{ $moneyFull($row['amount_mxn']) }}</div>
                                    @if($row['original_currency'] !== 'MXN')
                                        <div class="text-xs text-gray-500">{{ number_format($row['original_amount'], 2) }} {{ $row['original_currency'] }}</div>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusPill[$row['status']] ?? $grayPill }}">{{ $statuses[$row['status']] ?? $row['status'] }}</span>
                                </td>
                                <td class="px-5 py-3">
                                    @if($row['approval_status'])
                                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $approvalPill[$row['approval_status']] ?? $grayPill }}">{{ $approvals[$row['approval_status']] ?? $row['approval_status'] }}</span>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                                <td data-sort-value="{{ $row['has_invoice'] ? (($row['invoice_uuid'] ?? null) ? 2 : 1) : 0 }}" class="px-5 py-3 text-center">
                                    @if($row['has_invoice'])
                                        <x-icon name="check" class="mx-auto h-4 w-4 text-green-600" />
                                        @if($row['invoice_uuid'] ?? null)
                                            {{-- Folio fiscal (SAT): se ve corto; completo al pasar el cursor o al copiarlo. --}}
                                            <span class="mt-0.5 block cursor-help select-all font-mono text-[11px] text-gray-500"
                                                  title="Folio fiscal: {{ $row['invoice_uuid'] }}">{{ \Illuminate\Support\Str::limit($row['invoice_uuid'], 8, '…') }}</span>
                                        @else
                                            <span class="mt-0.5 block text-[11px] text-gray-400" title="Clara marca factura; el folio llega en la siguiente actualización">sin folio aún</span>
                                            @if($folioButton($row))
                                                <x-clara-folio-button :uuid="$row['uuid']" :description="$row['merchant'] . ' del ' . $date($row['operation_date'])" />
                                            @endif
                                        @endif
                                    @else
                                        <span class="text-gray-300">—</span>
                                        @if($folioButton($row))
                                            <x-clara-folio-button class="block" :uuid="$row['uuid']" :description="$row['merchant'] . ' del ' . $date($row['operation_date'])" />
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="border-t border-gray-100 px-5 py-3 text-xs text-gray-500">Se muestran las 30 más recientes del filtro. Pasa el cursor sobre el folio para verlo completo.</p>
            </div>
        </section>

        <script data-clara-sort>
            // Ordenar tablas: clic en un encabezado con data-sort alterna ascendente / descendente.
            // Usa data-sort-value de la celda si lo tiene (fechas ISO, montos), si no su texto.
            document.addEventListener('click', function (event) {
                const th = event.target.closest('th[data-sort]');
                if (!th) return;
                const table = th.closest('table'), body = table.tBodies[0];
                const index = Array.from(th.parentElement.children).indexOf(th);
                const dir = th.dataset.dir === 'asc' ? 'desc' : 'asc';
                const numeric = th.dataset.sort === 'number';
                const value = row => {
                    const cell = row.children[index];
                    const raw = cell ? (cell.dataset.sortValue ?? cell.innerText.trim()) : '';
                    return numeric ? (parseFloat(raw) || 0) : raw.toLocaleLowerCase('es');
                };
                // Las filas de "sin resultados" (colspan) no se mueven.
                const rows = Array.from(body.rows).filter(row => row.children.length > 1);
                rows.sort((a, b) => {
                    const x = value(a), y = value(b);
                    const order = numeric ? x - y : x.localeCompare(y, 'es', { numeric: true });
                    return dir === 'asc' ? order : -order;
                });
                rows.forEach(row => body.appendChild(row));
                table.querySelectorAll('th[data-sort]').forEach(other => {
                    delete other.dataset.dir;
                    other.setAttribute('aria-sort', 'none');
                    const icon = other.querySelector('[data-sort-icon]');
                    if (icon) { icon.textContent = '↕'; icon.classList.replace('text-gray-600', 'text-gray-300'); }
                });
                th.dataset.dir = dir;
                th.setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending');
                const icon = th.querySelector('[data-sort-icon]');
                if (icon) { icon.textContent = dir === 'asc' ? '▲' : '▼'; icon.classList.replace('text-gray-300', 'text-gray-600'); }
            });
        </script>

        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
        <script>
            (function () {
                const report = @json($report);
                const BRAND = '#5B1690';
                const PALETTE = ['#5B1690', '#8B5CF6', '#21004B', '#C4B5FD', '#FFB529', '#22C55E', '#3E7CFA', '#E5477A', '#9CA3AF'];
                const money = n => '$' + Math.round(n).toLocaleString('es-MX');
                const compact = n => '$' + Intl.NumberFormat('es-MX', { notation: 'compact', maximumFractionDigits: 1 }).format(n);
                const tooltip = { callbacks: { label: ctx => ' ' + money(ctx.parsed.y ?? ctx.parsed.x ?? ctx.parsed) } };

                const horizontalBar = (id, rows, colors) => {
                    const el = document.getElementById(id);
                    if (!el || !rows.length) return;
                    new Chart(el, {
                        type: 'bar',
                        data: {
                            labels: rows.map(r => r.label),
                            datasets: [{ data: rows.map(r => r.total), backgroundColor: colors, borderRadius: 4, barThickness: 16 }],
                        },
                        options: {
                            indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                            scales: { x: { ticks: { callback: compact } }, y: { grid: { display: false } } },
                            plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ' ' + money(ctx.parsed.x) } } },
                        },
                    });
                };

                const month = document.getElementById('claraChartMonth');
                if (month && report.by_month.length) {
                    new Chart(month, {
                        type: 'bar',
                        data: {
                            labels: report.by_month.map(r => r.label),
                            datasets: [{ data: report.by_month.map(r => r.total), backgroundColor: BRAND, borderRadius: 4, maxBarThickness: 28 }],
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false,
                            scales: { y: { ticks: { callback: compact } }, x: { grid: { display: false } } },
                            plugins: { legend: { display: false }, tooltip },
                        },
                    });
                }

                const fiscal = document.getElementById('claraChartFiscal');
                if (fiscal && report.kpis.total > 0) {
                    new Chart(fiscal, {
                        type: 'doughnut',
                        data: {
                            labels: ['Con factura', 'Sin factura'],
                            datasets: [{
                                data: [report.kpis.fiscal_amount, report.kpis.unverified_amount],
                                backgroundColor: ['#22C55E', '#DB0000'], borderColor: '#fff', borderWidth: 2,
                            }],
                        },
                        options: {
                            cutout: '72%',
                            plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => ` ${ctx.label}: ${money(ctx.parsed)}` } } },
                        },
                    });
                }

                horizontalBar('claraChartCompany', report.by_company, BRAND);
                horizontalBar('claraChartCategory', report.by_category, PALETTE);
                horizontalBar('claraChartGroup', report.by_group, '#8B5CF6');
            })();
        </script>
    @endif

    @endif {{-- needsSelection --}}

    @endif {{-- hasAccounts --}}
</x-layouts.vigia>
