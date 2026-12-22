@use('App\Cascadeo\Services\Scorecard')
@use('App\Cascadeo\Services\Summary')

@php
    // Parámetros que se conservan al navegar (periodo y vista mensual / anual)
    $q = array_filter(['periodo' => $period, 'vista' => $vista]);
    $mes = fn (int $m) => ucfirst(rtrim(\Carbon\Carbon::create(2000, $m, 1)->locale('es')->translatedFormat('M'), '.'));
    $selectedMonth = (int) substr($period, 5, 2);
    $span = $selectedMonth > 1 ? "{$mes(1)}–{$mes($selectedMonth)}" : $mes(1);
    $legend = [
        'red'     => 'Fuera de meta',
        'gold'    => 'Requiere atención',
        'green'   => 'En meta',
        'green-2' => '120 % o más',
        'green-3' => '150 % o más',
        'none'    => 'Sin medir',
    ];
@endphp

<x-layouts.vigia title="Resumen del Cascadeo">
    <x-slot name="breadcrumb">
        <a href="{{ route('cascadeo.index', $q) }}" class="text-gray-600 hover:underline">Cascadeo de objetivos</a>
        <span class="text-gray-400">›</span>
        <span class="text-gray-700 font-medium">Resumen</span>
    </x-slot>

    @include('cascadeo.partials.styles')

    <style>
        /* Tonos del resumen: arriba de 100 % la barra ya no crece, el verde se intensifica */
        .cs{--cs-heat-red:#833435;--cs-heat-gold:#F6BB00;--cs-heat-green:#396B4B;--cs-heat-green-2:#244632;--cs-heat-green-3:#11261A;--cs-heat-none:#D4D4D8;}
        .cs .cs-green-2{background:#C5D9CB;color:#11261A;}
        .cs .cs-green-3{background:#244632;color:#fff;}

        /* Árbol (organigrama con conectores en CSS) */
        .cs .cs-tree{overflow-x:auto;padding:4px 0 8px;}
        .cs .cs-tree ul{display:flex;justify-content:center;padding:20px 0 0;margin:0;position:relative;}
        .cs .cs-tree > ul{padding-top:0;min-width:max-content;margin:0 auto;}
        .cs .cs-tree li{list-style:none;position:relative;padding:20px 5px 0;display:flex;flex-direction:column;align-items:center;}
        .cs .cs-tree li::before,.cs .cs-tree li::after{content:'';position:absolute;top:0;right:50%;width:50%;height:20px;border-top:2px solid var(--cs-tree-line,var(--cs-line));}
        .cs .cs-tree li::after{right:auto;left:50%;border-left:2px solid var(--cs-tree-line,var(--cs-line));}
        .cs .cs-tree li:only-child::before,.cs .cs-tree li:only-child::after{display:none;}
        .cs .cs-tree li:only-child{padding-top:0;}
        .cs .cs-tree li:first-child::before,.cs .cs-tree li:last-child::after{border:0;}
        .cs .cs-tree li:last-child::before{border-right:2px solid var(--cs-tree-line,var(--cs-line));border-radius:0 6px 0 0;}
        .cs .cs-tree li:first-child::after{border-radius:6px 0 0 0;}
        .cs .cs-tree ul ul::before{content:'';position:absolute;top:0;left:50%;height:20px;border-left:2px solid var(--cs-tree-line,var(--cs-line));}
        .cs .cs-tree > ul > li{padding-top:0;}
        .cs .cs-tree > ul > li::before,.cs .cs-tree > ul > li::after{display:none;}

        .cs .cs-node{display:flex;flex-direction:column;gap:6px;width:182px;background:#fff;border:1px solid var(--cs-line);border-top:4px solid var(--cs-heat-none);border-radius:14px;padding:12px 14px;text-align:left;transition:box-shadow .15s,transform .15s;}
        .cs .cs-node:hover{box-shadow:0 6px 18px rgba(39,0,82,.12);transform:translateY(-1px);}
        /* Misma escala que la boleta: etiqueta como .cs-metric-label, nombre como en sus tablas,
           % como .cs-metric-num y pie como .cs-metric-foot */
        .cs .cs-node-level{font-size:12px;font-weight:600;color:var(--cs-muted);line-height:1.3;}
        .cs .cs-node-name{font-size:14px;font-weight:600;color:var(--cs-ink);line-height:1.3;min-height:35px;}
        .cs .cs-node-pct{font-size:26px;font-weight:800;letter-spacing:-.02em;line-height:1;}
        .cs .cs-bar{display:block;height:7px;border-radius:100px;background:var(--cs-bg);overflow:hidden;}
        .cs .cs-bar > span{display:block;height:100%;border-radius:100px;background:var(--cs-heat-none);}
        .cs .cs-node-foot{display:flex;justify-content:space-between;gap:6px;font-size:11.5px;color:var(--cs-muted);white-space:nowrap;}
        .cs .cs-trend{font-weight:600;}
        .cs .cs-trend.up{color:var(--cs-success);}
        .cs .cs-trend.down{color:var(--cs-danger);}
        @foreach(['red', 'gold', 'green', 'green-2', 'green-3'] as $tone)
            .cs .cs-node-{{ $tone }}{border-top-color:var(--cs-heat-{{ $tone }});}
            .cs .cs-node-{{ $tone }} .cs-bar > span{background:var(--cs-heat-{{ $tone }});}
        @endforeach
        .cs .cs-node-red .cs-node-pct{color:var(--cs-danger);}
        .cs .cs-node-gold .cs-node-pct{color:var(--cs-gold-text);}
        .cs .cs-node-green .cs-node-pct{color:var(--cs-success);}
        .cs .cs-node-green-2 .cs-node-pct,.cs .cs-node-green-3 .cs-node-pct{color:var(--cs-heat-green-3);}
        .cs .cs-node-none .cs-node-pct{color:var(--cs-muted-2);font-size:18px;}
        .cs .cs-node-out{width:150px;gap:4px;padding:9px 11px;background:var(--cs-bg);border-top-color:var(--cs-line);cursor:default;}
        .cs .cs-node-out:hover{box-shadow:none;transform:none;}
        .cs .cs-node-out .cs-node-level{font-size:11.5px;}
        .cs .cs-node-out .cs-node-name{color:var(--cs-muted);font-size:12.5px;min-height:0;}
        .cs .cs-node-out .cs-src-tag{align-self:flex-start;}

        /* Fondo del árbol: degradado de plata a lavanda (elegido el 10 nov) */
        .cs .cs-tree-bg{--cs-tree-line:#D3D0DE;}
        .cs .cs-tree-bg .cs-tree{border-radius:12px;padding:20px 12px 16px;background:linear-gradient(180deg,#F1F2F6 0%,#F3EDFA 100%);}
        .cs .cs-tree-bg .cs-node{box-shadow:0 1px 3px rgba(39,0,82,.08);}
        .cs .cs-tree-bg .cs-node:hover{box-shadow:0 6px 18px rgba(39,0,82,.16);}
        .cs .cs-tree-bg .cs-node-out{background:rgba(255,255,255,.6);border-style:dashed;border-top-style:solid;box-shadow:none;}
        .cs .cs-tree-bg .cs-node-toggle{background:#fff;}
        .cs .cs-tree-bg .cs-node.is-selected{box-shadow:0 0 0 3px var(--cs-purple-4);}

        /* Árbol en pantalla completa */
        .cs .cs-tree-full{position:fixed;inset:0;z-index:50;border-radius:0;overflow:auto;display:flex;flex-direction:column;}
        .cs .cs-tree-full .cs-tree{flex:1;}

        /* Mapa de calor: encabezado y celdas como la tabla de KPI de la boleta */
        .cs .cs-heatmap{min-width:0;}
        .cs .cs-heatmap thead th{white-space:normal;vertical-align:bottom;min-width:96px;padding:12px 10px;text-align:center;}
        .cs .cs-heatmap thead th:first-child{min-width:250px;text-align:left;padding-left:16px;}
        .cs .cs-heatmap tbody td{padding:10px;text-align:center;font-weight:700;font-variant-numeric:tabular-nums;}
        .cs .cs-heatmap tbody td:first-child{text-align:left;font-weight:400;position:sticky;left:0;background:#fff;}
        .cs .cs-heatmap .cs-hm-name{display:block;font-weight:600;color:var(--cs-ink);}
        .cs .cs-heatmap .cs-hm-level{display:block;font-size:12px;color:var(--cs-muted);}
        .cs .cs-heatmap .cs-hm-na{background:#fff;color:var(--cs-muted-2);}
        .cs .cs-heatmap .cs-hm-none{font-size:12px;font-weight:600;}
        .cs .cs-heatmap .cs-hm-total{border-right:2px solid var(--cs-line);}
        .cs .cs-heatmap .cs-hm-who{display:flex;gap:6px;align-items:flex-start;}
        .cs .cs-hm-toggle{flex:none;width:20px;height:20px;margin-top:1px;border:1px solid var(--cs-line);border-radius:6px;font-size:14px;font-weight:700;line-height:1;color:var(--cs-purple-2);background:var(--cs-purple-3);}
        .cs .cs-hm-toggle:hover{border-color:var(--cs-purple-4);}
        .cs .cs-hm-spacer{flex:none;width:20px;}
        .cs .cs-hm-count{font-weight:400;color:var(--cs-muted);}
        .cs .cs-foot-note{font-size:13px;color:var(--cs-muted);margin-top:12px;}

        /* Mapa de calor en pantalla completa: la tabla ocupa el resto de la pantalla y se desplaza
           dentro, con el encabezado y la columna de personas fijos */
        .cs .cs-hm-full{position:fixed;inset:0;z-index:50;border-radius:0;display:flex;flex-direction:column;overflow:hidden;}
        .cs .cs-hm-full .cs-table-wrap{flex:1;min-height:0;display:flex;flex-direction:column;}
        .cs .cs-hm-full .cs-table-scroll{flex:1;min-height:0;overflow:auto;}
        .cs .cs-hm-full .cs-heatmap thead th{position:sticky;top:0;z-index:2;}
        .cs .cs-hm-full .cs-heatmap thead th:first-child{left:0;z-index:3;}

        /* Árbol colapsable y nodo seleccionado */
        .cs .cs-node.is-selected{box-shadow:0 0 0 3px var(--cs-purple-4);}
        .cs .cs-node-toggle{margin-top:6px;font-size:12px;font-weight:600;color:var(--cs-purple-2);background:var(--cs-purple-3);border:1px solid var(--cs-line);border-radius:100px;padding:1px 10px;position:relative;z-index:1;}
        .cs .cs-node-toggle:hover{border-color:var(--cs-purple-4);}
        .cs .cs-tree-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;}
        .cs .cs-zoom{display:inline-flex;align-items:stretch;border:1px solid var(--cs-purple-2);border-radius:6px;overflow:hidden;background:#fff;}
        .cs .cs-zoom button{min-width:32px;padding:6px 8px;font-size:15px;font-weight:600;line-height:1;color:var(--cs-purple-2);}
        .cs .cs-zoom button:hover:not(:disabled){background:var(--cs-purple-3);}
        .cs .cs-zoom button:disabled{color:var(--cs-muted-2);cursor:default;}
        .cs .cs-zoom .cs-zoom-pct{min-width:52px;font-size:13px;border-left:1px solid var(--cs-line);border-right:1px solid var(--cs-line);font-variant-numeric:tabular-nums;}
        .cs .cs-link-btn{font-size:14px;font-weight:600;color:var(--cs-purple-2);}
        .cs .cs-link-btn:hover{text-decoration:underline;}

        /* Panel de detalle: título y % con la escala del encabezado y las métricas de la boleta */
        .cs .cs-panel-backdrop{position:fixed;inset:0;background:rgba(17,17,26,.28);z-index:55;}
        .cs .cs-panel{position:fixed;top:0;right:0;height:100vh;width:min(440px,100vw);background:#fff;box-shadow:-12px 0 32px rgba(39,0,82,.18);z-index:60;overflow-y:auto;padding:22px;}
        .cs .cs-panel-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;margin-bottom:12px;}
        .cs .cs-panel-title{font-size:20px;font-weight:600;color:var(--cs-purple);line-height:1.2;margin-top:2px;}
        .cs .cs-panel-close{font-size:26px;line-height:1;color:var(--cs-muted);padding:0 4px;}
        .cs .cs-panel-close:hover{color:var(--cs-ink);}
        .cs .cs-panel-total{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;border:0;margin-bottom:18px;}
        .cs .cs-panel-total .cs-node-pct{font-size:28px;}
        .cs .cs-stack{display:flex;height:16px;border-radius:6px;overflow:hidden;gap:2px;background:#fff;}
        .cs .cs-stack-seg{display:block;height:100%;background:var(--cs-heat-none);}
        @foreach(['red', 'gold', 'green', 'green-2', 'green-3'] as $tone)
            .cs .cs-seg-{{ $tone }}{background:var(--cs-heat-{{ $tone }});}
        @endforeach
        .cs .cs-contrib{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:12px;}
        .cs .cs-contrib-top{display:flex;justify-content:space-between;gap:10px;font-size:14px;font-weight:600;color:var(--cs-ink);}
        .cs .cs-contrib-pts{font-weight:700;font-variant-numeric:tabular-nums;color:var(--cs-purple-2);white-space:nowrap;}
        .cs .cs-contrib-meta{display:flex;gap:8px;align-items:center;font-size:12px;color:var(--cs-muted);margin:3px 0 5px;min-width:0;}
        .cs .cs-chip{font-size:12px;font-weight:600;padding:1px 8px;border-radius:100px;white-space:nowrap;}
        .cs .cs-contrib .cs-bar{border:0;}
        /* Aporte del equipo: la barra es la parte del total, no un cumplimiento (color neutro) */
        .cs .cs-team{border:1px solid var(--cs-line);border-radius:10px;padding:8px 12px;margin-bottom:8px;}
        .cs .cs-team > summary{display:flex;justify-content:space-between;gap:10px;cursor:pointer;font-size:14px;font-weight:600;color:var(--cs-ink);list-style:none;}
        .cs .cs-team > summary::-webkit-details-marker{display:none;}
        .cs .cs-team > summary::before{content:'+';width:12px;color:var(--cs-muted);}
        .cs .cs-team[open] > summary::before{content:'−';}
        .cs .cs-team-name{flex:1;min-width:0;}
        .cs .cs-team-total{font-variant-numeric:tabular-nums;white-space:nowrap;}
        .cs .cs-team ul{list-style:none;margin:10px 0 2px;padding:0;display:flex;flex-direction:column;gap:9px;}
        .cs .cs-team li .cs-contrib-top{font-weight:600;font-size:13px;}
        .cs .cs-team-value{font-variant-numeric:tabular-nums;white-space:nowrap;}
        .cs .cs-team-share{display:inline-block;min-width:48px;text-align:right;font-weight:700;color:var(--cs-purple-2);}
        .cs .cs-team .cs-bar{margin-top:4px;height:5px;}
        .cs .cs-team .cs-bar > span{background:var(--cs-purple-2);}
        .cs .cs-team-rest .cs-contrib-top{color:var(--cs-muted);font-style:italic;}
        .cs .cs-team-rest .cs-bar > span{background:var(--cs-muted-2);}
        .cs .cs-trend-chart{position:relative;height:190px;}

        /* Filtro de zonas */
        .cs .cs-zone-filter{position:relative;}
        .cs .cs-zone-filter > summary{list-style:none;cursor:pointer;}
        .cs .cs-zone-filter > summary::-webkit-details-marker{display:none;}
        .cs .cs-zone-panel{position:absolute;right:0;top:calc(100% + 6px);z-index:40;width:320px;max-height:60vh;overflow:auto;background:#fff;border:1px solid var(--cs-line);border-radius:12px;box-shadow:0 10px 30px rgba(39,0,82,.15);padding:12px 14px;}
        .cs .cs-zone-panel fieldset{margin:0 0 10px;padding:0;border:0;}
        .cs .cs-zone-panel legend{display:flex;justify-content:space-between;width:100%;font-size:12px;font-weight:600;color:var(--cs-muted);text-transform:uppercase;letter-spacing:.03em;margin-bottom:4px;}
        .cs .cs-zone-panel label{display:flex;align-items:center;gap:8px;font-size:14px;padding:3px 0;color:var(--cs-ink);}
        .cs .cs-zone-actions{position:sticky;bottom:-12px;display:flex;justify-content:space-between;align-items:center;background:#fff;padding:8px 0 2px;border-top:1px solid var(--cs-line);}

        /* Menú de descarga del árbol */
        .cs .cs-export-menu{width:300px;padding:6px;}
        .cs .cs-export-menu button{display:flex;flex-direction:column;gap:2px;width:100%;text-align:left;padding:9px 10px;border-radius:8px;}
        .cs .cs-export-menu button:hover:not(:disabled){background:var(--cs-purple-3);}
        .cs .cs-export-menu button:disabled{opacity:.5;cursor:wait;}
        .cs .cs-export-menu strong{font-size:14px;color:var(--cs-purple-2);}
        .cs .cs-export-menu span{font-size:12px;color:var(--cs-muted);line-height:1.35;}
        .cs .cs-export-menu p{padding:4px 10px 6px;}
    </style>

    <div class="cs mx-auto max-w-[1200px] py-6" x-data="csSummary" @cs-select.window="select($event.detail)" @keydown.escape.window="selected !== null ? selected = null : (full ? toggleFull() : (hmFull && toggleHmFull()))">

        {{-- Encabezado --}}
        <div class="cs-head">
            <div class="min-w-[220px] flex-1">
                <h1 class="cs-title">Resumen del Cascadeo</h1>
                <p class="cs-subtitle">
                    Cómo va cada nivel y cada persona ·
                    @if($annual)
                        <strong>Vista anual</strong>: acumulado {{ $span }} {{ substr($period, 0, 4) }}
                    @else
                        Periodo evaluado: {{ $periodLabel }}
                    @endif
                </p>
            </div>
            <div class="cs-head-actions">
                <a href="{{ route('cascadeo.index', $q) }}" class="cs-btn">
                    <x-cascadeo.icon name="arrow-left" />Volver a mi panel
                </a>
                @include('cascadeo.partials.zone-filter')
                @include('cascadeo.partials.period')
            </div>
        </div>

        {{-- Dirección y perfiles tipo admin: qué incluyen los objetivos de la unidad de negocio --}}
        @include('cascadeo.partials.unit-legend')

        @if($zoneIds)
            <div class="cs-notice mb-4">
                <x-cascadeo.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                    Solo {{ count($zoneIds) === 1 ? 'la zona' : 'las zonas' }}
                    {{ $zoneOptions->flatten()->whereIn('id', $zoneIds)->map(fn ($z) => Scorecard::placeLabel($z))->join(', ', ' y ') }},
                    con los niveles de arriba que las contienen (su % es el de todo su equipo).
                    <a href="{{ route('cascadeo.summary', $q) }}" class="font-semibold underline">Ver todas</a>
                </span>
            </div>
        @endif

        <div class="cs-legend">
            @foreach($legend as $tone => $label)
                <span><span class="dot" style="background: var(--cs-heat-{{ $tone }})"></span>{{ $label }}</span>
            @endforeach
        </div>

        {{-- Árbol de cumplimiento --}}
        <div class="cs-card mb-6 cs-tree-bg" :class="full ? 'cs-tree-full' : ''">
            <div class="cs-section">
                <span class="cs-section-title">Árbol de cumplimiento</span>
                <div class="cs-tree-actions">
                    <span class="text-sm" style="color:var(--cs-muted)">Clic en una tarjeta para ver de dónde salen sus puntos ·</span>
                    <button type="button" class="cs-link-btn" @click="$dispatch('cs-tree', { open: true }); recenter()">Abrir todo</button>
                    <button type="button" class="cs-link-btn" @click="$dispatch('cs-tree', { open: false }); recenter()">Cerrar todo</button>
                    <div class="cs-zoom" role="group" aria-label="Zoom del árbol">
                        <button type="button" @click="setZoom(zoom - 0.1)" :disabled="zoom <= 0.5" title="Alejar" aria-label="Alejar">−</button>
                        <button type="button" class="cs-zoom-pct" @click="setZoom(1)" title="Tamaño normal" x-text="Math.round(zoom * 100) + '%'">100%</button>
                        <button type="button" @click="setZoom(zoom + 0.1)" :disabled="zoom >= 1.5" title="Acercar" aria-label="Acercar">+</button>
                    </div>
                    <button type="button" class="cs-btn" @click="toggleFull()" x-text="full ? 'Salir de pantalla completa' : 'Pantalla completa'">Pantalla completa</button>
                    {{-- Foto del árbol (partials/tree-export) --}}
                    <details class="cs-zone-filter" x-ref="exportMenu" @click.outside="$el.open = false">
                        <summary class="cs-btn" :aria-busy="exporting !== null">
                            <span x-text="exporting ?? 'Descargar'">Descargar</span>
                        </summary>
                        <div class="cs-zone-panel cs-export-menu">
                            <button type="button" @click="exportTree('png')" :disabled="exporting !== null">
                                <strong>Imagen (PNG)</strong>
                                <span>El árbol como se ve ahora: ramas abiertas y cerradas.</span>
                            </button>
                            <button type="button" @click="exportTree('pdf')" :disabled="exporting !== null">
                                <strong>PDF por ramas</strong>
                                <span>Todo el árbol abierto, en páginas carta. Si una rama no cabe, va su nivel inmediato y cada equipo en su página.</span>
                            </button>
                            <p x-show="exportError" x-text="exportError" class="text-xs" style="display:none;color:var(--cs-danger)"></p>
                        </div>
                    </details>
                </div>
            </div>
            <div class="cs-tree" x-ref="tree" @wheel="wheelZoom($event)">
                <ul :style="zoom !== 1 ? 'zoom:' + zoom : ''">
                    @foreach($summary['tree'] as $entry)
                        @include('cascadeo.partials.summary-node', ['entry' => $entry])
                    @endforeach
                </ul>
            </div>
            <p class="cs-foot-note">
                La barra llega hasta 100 %; arriba de eso el número es el real y el verde se intensifica.
                Cada nivel se mide con sus propios datos: el % de un nodo no es la suma del de sus hijos.
            </p>
        </div>

        {{-- Mapa de calor --}}
        <div class="cs-card" :class="hmFull ? 'cs-hm-full' : ''">
            <div class="cs-section">
                <span class="cs-section-title">Mapa de calor: personas × indicadores</span>
                @php
                    // Filas en orden del árbol: de cada una, sus ancestros (para ocultarla si se cierra
                    // alguno) y cuántas personas tiene debajo (las que se pliegan con su botón)
                    $hmRows = [];
                    $stack  = [];
                    foreach ($summary['rows']->values() as $row) {
                        while ($stack && end($stack)['depth'] >= $row['depth']) {
                            array_pop($stack);
                        }
                        foreach ($stack as $ancestor) {
                            $hmRows[$ancestor['i']]['below']++;
                        }
                        $stack[]  = ['i' => count($hmRows), 'id' => $row['node']->id, 'depth' => $row['depth']];
                        $hmRows[] = ['row' => $row, 'ancestors' => array_column(array_slice($stack, 0, -1), 'id'), 'below' => 0];
                    }
                    // "Solo regiones": se cierran todos los que tienen equipo, menos los de hasta arriba
                    $minDepth = collect($hmRows)->min(fn ($r) => $r['row']['depth']) ?? 0;
                    $hmClosable = collect($hmRows)
                        ->filter(fn ($r) => $r['below'] > 0 && $r['row']['depth'] > $minDepth)
                        ->map(fn ($r) => $r['row']['node']->id)
                        ->values();
                @endphp
                <div class="cs-tree-actions">
                    @if($hmClosable->isNotEmpty())
                        <button type="button" class="cs-link-btn" @click="hmClosed = []">Abrir todo</button>
                        <button type="button" class="cs-link-btn" @click="hmClosed = @js($hmClosable)" title="Deja ver solo el primer nivel debajo (en dirección: las regiones)">Cerrar todo</button>
                    @endif
                    @unless(empty($summary['columns']))
                        <button type="button" class="cs-btn" @click="toggleHmFull()" x-text="hmFull ? 'Salir de pantalla completa' : 'Pantalla completa'">Pantalla completa</button>
                    @endunless
                </div>
            </div>
            @if(empty($summary['columns']))
                <div class="cs-notice">
                    <x-cascadeo.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>Aún no hay indicadores con meta y resultado para {{ $periodLabel }}.</span>
                </div>
            @else
                <div class="cs-table-wrap"><div class="cs-table-scroll">
                    <table class="cs-table cs-kpi-table cs-heatmap">
                        <thead>
                            <tr>
                                <th>Persona / nivel</th>
                                <th class="cs-hm-total">General</th>
                                @foreach($summary['columns'] as $name)
                                    <th>{{ $name }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($hmRows as ['row' => $row, 'ancestors' => $ancestors, 'below' => $below])
                                @php $card = $row['card']; $nodeId = $row['node']->id; @endphp
                                <tr @if($ancestors) x-show="! hmHidden(@js($ancestors))" @endif>
                                    <td style="padding-left: {{ 12 + ($row['depth'] - $minDepth) * 18 }}px">
                                        <div class="cs-hm-who">
                                            @if($below > 0)
                                                <button type="button" class="cs-hm-toggle"
                                                        @click="hmToggle({{ $nodeId }})"
                                                        :aria-expanded="! hmClosed.includes({{ $nodeId }})"
                                                        :title="(hmClosed.includes({{ $nodeId }}) ? 'Mostrar' : 'Ocultar') + ' a su equipo ({{ $below }})'"
                                                        x-text="hmClosed.includes({{ $nodeId }}) ? '+' : '−'">−</button>
                                            @else
                                                <span class="cs-hm-spacer"></span>
                                            @endif
                                            <div class="min-w-0">
                                                <a href="{{ route('cascadeo.show', [$row['node']] + $q) }}" class="hover:underline">
                                                    <span class="cs-hm-name">{{ Scorecard::responsibleName($row['node']) }}</span>
                                                </a>
                                                <span class="cs-hm-level">
                                                    {{ Scorecard::levelWithPlace($row['node']) }}
                                                    @if($below > 0)
                                                        <span class="cs-hm-count" x-show="hmClosed.includes({{ $nodeId }})" style="display:none">· {{ $below }} debajo</span>
                                                    @endif
                                                </span>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="cs-hm-total cs-{{ Summary::heat($card['total']) }}">
                                        {{ $card['total'] !== null ? number_format($card['total'], 0) . '%' : 'Sin medir' }}
                                    </td>
                                    @foreach(array_keys($summary['columns']) as $key)
                                        @php $item = $card['items']->firstWhere('key', $key); @endphp
                                        @if(! $item)
                                            <td class="cs-hm-na" title="No está en la ficha de este nivel">·</td>
                                        @elseif($item['pct'] === null)
                                            <td class="cs-none cs-hm-none" title="{{ $item['name'] }}: sin meta o sin resultado">Sin medir</td>
                                        @else
                                            <td class="cs-{{ Summary::heat($item['pct']) }}"
                                                title="{{ $item['name'] }} · Real: {{ Scorecard::format($item['result'], $item['unit']) }} · Meta: {{ Scorecard::format($item['target_cut'], $item['unit']) }}{{ ($note = Scorecard::boundedNote($item)) ? " · {$note}" : '' }}">
                                                {{ number_format($item['pct'], 0) }}%
                                            </td>
                                        @endif
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div></div>
            @endif
            <p class="cs-foot-note">
                Pasa el mouse sobre una celda para ver real y meta. "·" = el indicador no está en la ficha de ese nivel.
                @if($summary['hidden_columns'] > 0)
                    No se muestran {{ $summary['hidden_columns'] }} indicadores que aún no tienen datos en ningún nivel (capturas manuales pendientes).
                @endif
            </p>
        </div>

        {{-- Panel de detalle del nodo elegido en el árbol --}}
        <div x-show="selected !== null" style="display:none" class="cs-panel-backdrop" @click="selected = null"></div>
        <aside x-show="selected !== null" style="display:none" class="cs-panel" aria-label="Detalle del nodo">
            @foreach($summary['rows'] as $row)
                @include('cascadeo.partials.summary-panel', ['row' => $row, 'mes' => $mes])
            @endforeach
        </aside>
    </div>

    @include('cascadeo.partials.tree-export', [
        'exportInfo' => [
            'title'  => 'Resumen del Cascadeo · Árbol de cumplimiento',
            'period' => $annual ? "Vista anual: acumulado {$span} " . substr($period, 0, 4) : "Periodo evaluado: {$periodLabel}",
            'zones'  => $zoneIds
                ? (count($zoneIds) === 1 ? 'Zona ' : 'Zonas ') . $zoneOptions->flatten()->whereIn('id', $zoneIds)->map(fn ($z) => Scorecard::placeLabel($z))->join(', ', ' y ')
                : null,
            'file'   => 'arbol-cascadeo-' . $period . ($annual ? '-anual' : '') . ($zoneIds ? '-zonas' : ''),
        ],
    ])
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <script>
        // Resumen del Cascadeo: nodo seleccionado en el árbol y gráfica de tendencia de su panel
        document.addEventListener('alpine:init', () => {
            window.Alpine.data('csSummary', () => ({
                selected: null,
                charts: {},
                full: false,
                zoom: 1,
                // Foto del árbol: texto del avance mientras se genera (null = libre)
                exporting: null,
                exportError: null,

                async exportTree(kind) {
                    this.exportError = null;
                    const ul = this.$refs.tree.querySelector(':scope > ul');
                    try {
                        await window.csTreeExport[kind](ul, (text) => this.exporting = text);
                        this.$refs.exportMenu.open = false;
                    } catch (error) {
                        console.error(error);
                        this.exportError = error.message || 'No se pudo generar el archivo.';
                    } finally {
                        this.exporting = null;
                    }
                },
                // Mapa de calor: ids de las filas cerradas (su equipo no se muestra)
                hmClosed: [],

                hmToggle(id) {
                    this.hmClosed = this.hmClosed.includes(id)
                        ? this.hmClosed.filter((x) => x !== id)
                        : [...this.hmClosed, id];
                },

                hmHidden(ancestors) {
                    return ancestors.some((id) => this.hmClosed.includes(id));
                },

                init() {
                    this.recenter();
                },

                // Zoom solo del árbol (50 % a 150 %); el resto de la página no cambia. Ctrl + rueda también.
                setZoom(value) {
                    this.zoom = Math.min(1.5, Math.max(0.5, Math.round(value * 10) / 10));
                    this.recenter();
                },

                // Solo con Ctrl: sin Ctrl la rueda sigue desplazando la página como siempre
                wheelZoom(event) {
                    if (! event.ctrlKey) {
                        return;
                    }
                    event.preventDefault();
                    this.setZoom(this.zoom + (event.deltaY < 0 ? 0.1 : -0.1));
                },

                // El árbol suele ser más ancho que la pantalla: se centra en la rama del piloto
                // (la primera zona medida) o, si no hay, en la raíz.
                recenter() {
                    this.$nextTick(() => {
                        const tree  = this.$refs.tree;
                        const focus = tree?.querySelector('[data-cs-focus]') ?? tree?.querySelector('.cs-node');
                        if (! tree || ! focus) {
                            return;
                        }
                        const left = focus.getBoundingClientRect().left - tree.getBoundingClientRect().left + tree.scrollLeft;
                        tree.scrollLeft = Math.max(0, left - (tree.clientWidth - focus.getBoundingClientRect().width) / 2);
                    });
                },

                // Cierra todas las ramas debajo de un nodo del árbol (su <li>)
                collapseBelow(li) {
                    li.querySelectorAll(':scope > ul li').forEach((child) => {
                        window.Alpine.$data(child).open = false;
                    });
                },

                toggleFull() {
                    this.full = ! this.full;
                    document.body.style.overflow = this.full ? 'hidden' : '';
                    this.recenter();
                },

                // Mapa de calor en pantalla completa (Esc también sale)
                hmFull: false,

                toggleHmFull() {
                    this.hmFull = ! this.hmFull;
                    document.body.style.overflow = this.hmFull ? 'hidden' : '';
                },

                select(id) {
                    this.selected = id;
                    this.$nextTick(() => this.drawTrend(id));
                },

                drawTrend(id) {
                    const canvas = document.getElementById('cs-trend-' + id);
                    if (! canvas || this.charts[id] || ! window.Chart) {
                        return;
                    }
                    const data = JSON.parse(canvas.dataset.series);
                    this.charts[id] = new window.Chart(canvas, {
                        type: 'line',
                        data: {
                            labels: data.labels,
                            datasets: [
                                { label: 'Cumplimiento general', data: data.values, borderColor: '#5A008A', backgroundColor: 'rgba(90,0,138,.08)', fill: true, tension: .3, spanGaps: true, pointRadius: 3 },
                                { label: 'Meta', data: data.labels.map(() => 100), borderColor: '#22c55e', borderDash: [6, 4], pointRadius: 0, fill: false },
                            ],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: false,
                            plugins: {
                                legend: { display: false },
                                tooltip: { callbacks: { label: (ctx) => ctx.parsed.y === null ? 'Sin datos' : ctx.dataset.label + ': ' + ctx.parsed.y.toFixed(1) + ' %' } },
                            },
                            scales: { y: { ticks: { callback: (v) => v + ' %' } } },
                        },
                    });
                },
            }));
        });
    </script>
</x-layouts.vigia>
