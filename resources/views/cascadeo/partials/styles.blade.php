{{-- Estilos del prototipo (cascadeo_objetivos_mdi.html), con prefijo cs- para no chocar con el resto del sistema.
     Colores propios del Cascadeo; forma de botones y selectores y pesos de letra como productivo
     (botón secundario rounded-md + borde de 1px, select rounded-md, títulos y etiquetas semibold). --}}
<style>
    .cs{--cs-purple:#270052;--cs-purple-2:#5A008A;--cs-purple-3:#F4ECFA;--cs-purple-4:#8A22D8;--cs-gold:#F6BB00;--cs-ink:#292929;--cs-text:#2F2F32;--cs-muted:#6D6D6D;--cs-muted-2:#A7A7AD;--cs-line:#E8E8EA;--cs-bg:#F8F8FA;--cs-danger:#833435;--cs-danger-bg:#F2E1E1;--cs-success:#396B4B;--cs-success-bg:#E1ECE4;--cs-gold-bg:#FEF1C7;--cs-gold-text:#7A5D00;color:var(--cs-text);}
    .cs .cs-title{font-size:24px;line-height:32px;font-weight:600;margin:0 0 4px;color:var(--cs-purple);}
    .cs .cs-subtitle{font-size:14px;color:var(--cs-muted);margin:0;}
    .cs .cs-head{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:24px;flex-wrap:wrap;}
    .cs .cs-head-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center;}
    .cs .cs-select{border-radius:6px;border:1px solid #D1D5DB;background-color:#fff;font-size:14px;font-weight:400;padding:6px 32px 6px 12px;color:var(--cs-text);}
    .cs .cs-select:focus{border-color:var(--cs-purple-2);outline:none;box-shadow:0 0 0 1px var(--cs-purple-2);}
    .cs .cs-btn{display:inline-flex;align-items:center;gap:6px;font-size:14px;font-weight:600;padding:8px 16px;border-radius:6px;background:#fff;color:var(--cs-purple-2);border:1px solid var(--cs-purple-2);}
    .cs .cs-btn:hover{background:var(--cs-purple-3);}
    .cs .cs-metrics{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:24px;}
    @media (max-width:1100px){.cs .cs-metrics{grid-template-columns:repeat(2,1fr);}}
    @media (max-width:560px){.cs .cs-metrics{grid-template-columns:1fr;}}
    .cs .cs-metric{background:#fff;border-radius:14px;border:1px solid var(--cs-line);padding:16px 18px;display:flex;flex-direction:column;gap:8px;}
    .cs .cs-metric-top{display:flex;align-items:center;justify-content:space-between;gap:10px;}
    .cs .cs-metric-label{font-size:13px;font-weight:600;color:var(--cs-muted);}
    .cs .cs-metric-num{font-size:26px;font-weight:800;letter-spacing:-.02em;color:var(--cs-purple);line-height:1;}
    .cs .cs-metric-foot{font-size:11.5px;color:var(--cs-muted);}
    .cs .cs-metric-icon{width:38px;height:38px;border-radius:11px;display:flex;align-items:center;justify-content:center;flex-shrink:0;background:var(--cs-purple-3);color:var(--cs-purple-2);}
    .cs .cs-card{background:#fff;border-radius:20px;border:1px solid var(--cs-line);padding:22px;}
    .cs .cs-section{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;gap:10px;flex-wrap:wrap;}
    .cs .cs-section-title{font-size:16px;font-weight:600;color:var(--cs-ink);}
    .cs .cs-legend{display:flex;gap:16px;flex-wrap:wrap;font-size:13px;font-weight:600;margin-bottom:14px;}
    .cs .cs-legend .dot{width:9px;height:9px;border-radius:3px;display:inline-block;margin-right:6px;vertical-align:-1px;}
    .cs .cs-notice{display:flex;gap:10px;align-items:flex-start;background:var(--cs-purple-3);color:var(--cs-purple-2);border-radius:12px;padding:12px 14px;font-size:13px;margin-bottom:14px;}
    .cs .cs-table-wrap{border:1px solid var(--cs-line);border-radius:14px;overflow:hidden;}
    .cs .cs-table-scroll{overflow-x:auto;}
    .cs .cs-table{width:100%;border-collapse:collapse;font-size:13.5px;min-width:640px;}
    .cs .cs-table thead th{text-align:left;font-size:13px;font-weight:600;padding:12px 16px;white-space:nowrap;}
    .cs .cs-kpi-table thead th{background:var(--cs-purple);color:#fff;}
    .cs .cs-sub-table thead th{background:var(--cs-bg);color:var(--cs-muted);border-bottom:1px solid var(--cs-line);}
    .cs .cs-table tbody td{padding:13px 16px;border-bottom:1px solid var(--cs-line);vertical-align:middle;}
    .cs .cs-table .num{text-align:right;font-variant-numeric:tabular-nums;}
    .cs .cs-row{cursor:pointer;transition:background .1s;}
    .cs .cs-row:hover{background:var(--cs-purple-3);}
    .cs .cs-expand{width:40px;padding-left:16px !important;padding-right:6px !important;}
    .cs .cs-expand-btn{width:24px;height:24px;border-radius:6px;border:1px solid var(--cs-purple-4);background:var(--cs-purple-3);color:var(--cs-purple-2);display:inline-flex;align-items:center;justify-content:center;}
    .cs .cs-kpi-name{display:flex;align-items:center;gap:8px;font-weight:600;color:var(--cs-ink);}
    .cs .cs-obj-tag{display:inline-block;font-size:11px;font-weight:600;color:var(--cs-purple-2);background:var(--cs-purple-3);padding:2px 8px;border-radius:100px;white-space:nowrap;}
    .cs .cs-count{display:inline-flex;align-items:center;justify-content:center;min-width:44px;height:36px;padding:0 10px;border-radius:10px;font-size:20px;font-weight:800;line-height:1;}
    .cs .cs-obj-row td{background:var(--cs-bg);border-top:2px solid var(--cs-line);padding-top:10px;padding-bottom:10px;}
    .cs .cs-obj-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
    .cs .cs-obj-head .cs-obj-tag{background:var(--cs-purple-2);color:#fff;}
    .cs .cs-obj-text{font-size:14px;font-weight:600;color:var(--cs-purple);}
    .cs .cs-obj-weight{margin-left:auto;font-size:12px;font-weight:600;color:var(--cs-muted);white-space:nowrap;}
    .cs .cs-tbd{color:var(--cs-muted-2);font-style:italic;}
    .cs .cs-src-tag{display:inline-block;font-size:11px;font-weight:600;color:var(--cs-muted);background:var(--cs-line);padding:2px 8px;border-radius:100px;white-space:nowrap;}
    .cs .cs-detail-grid{display:grid;grid-template-columns:2fr 1fr 1fr;gap:20px;margin-bottom:16px;}
    @media (max-width:780px){.cs .cs-detail-grid{grid-template-columns:1fr;}}
    .cs .cs-detail td{background:var(--cs-bg);padding:14px 20px 16px 54px;}
    .cs .cs-label-upper{display:block;font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--cs-muted-2);margin-bottom:6px;}
    /* Explicación detrás de una "i" (x-cascadeo.info): la burbuja ocupa el ancho del título */
    .cs .cs-label-info{position:relative;display:flex;align-items:center;gap:6px;}
    .cs .cs-info{display:inline-flex;}
    .cs .cs-info-btn{width:17px;height:17px;border-radius:50%;border:1.5px solid var(--cs-muted-2);color:var(--cs-muted);background:#fff;font:italic 700 11px/1 Georgia,'Times New Roman',serif;display:inline-flex;align-items:center;justify-content:center;cursor:help;}
    .cs .cs-info-btn:hover,.cs .cs-info-btn[aria-expanded="true"]{border-color:var(--cs-purple-2);color:var(--cs-purple-2);}
    .cs .cs-info-pop{position:absolute;left:0;right:0;top:calc(100% + 4px);z-index:70;background:#fff;border:1px solid var(--cs-line);border-radius:10px;box-shadow:0 10px 28px rgba(39,0,82,.16);padding:10px 12px;max-height:60vh;overflow-y:auto;font-size:12.5px;font-weight:400;line-height:1.45;letter-spacing:normal;text-transform:none;color:var(--cs-text);}
    .cs .cs-info-pop ul{margin:6px 0 0;padding-left:16px;list-style:disc;}
    .cs .cs-levers{margin:0 0 16px;padding-left:18px;list-style:disc;font-size:13.5px;line-height:1.6;}
    .cs .cs-cumpl{font-weight:700;white-space:nowrap;}
    .cs .cs-cumpl-inner{display:inline-flex;align-items:center;gap:6px;}
    .cs .cs-cumpl-label{font-size:11px;font-weight:600;opacity:.82;margin-top:2px;}
    .cs .cs-green{background:var(--cs-success-bg);color:var(--cs-success);}
    .cs .cs-gold{background:var(--cs-gold-bg);color:var(--cs-gold-text);}
    .cs .cs-red{background:var(--cs-danger-bg);color:var(--cs-danger);}
    .cs .cs-none{background:var(--cs-bg);color:var(--cs-muted);}
    .cs .cs-pill{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:600;padding:5px 11px;border-radius:100px;white-space:nowrap;align-self:flex-start;}
    .cs .cs-level-tag{display:inline-flex;font-size:12px;font-weight:600;padding:4px 10px;border-radius:100px;white-space:nowrap;background:var(--cs-purple-3);color:var(--cs-purple-2);}
    .cs .cs-initial{border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:600;flex-shrink:0;width:30px;height:30px;font-size:12px;background:var(--cs-purple-3);color:var(--cs-purple-2);}
    .cs .cs-btn-detail{display:inline-flex;padding:8px 16px;border-radius:8px;background:var(--cs-purple-3);color:var(--cs-purple-2);font-weight:600;font-size:14px;white-space:nowrap;}
    .cs .cs-btn-detail:hover{background:var(--cs-purple-2);color:#fff;}
    .cs .cs-switch{display:inline-flex;padding:4px;border-radius:12px;background:var(--cs-purple-3);border:1px solid var(--cs-line);}
    .cs .cs-switch a{padding:6px 16px;border-radius:8px;font-size:14px;font-weight:600;color:var(--cs-purple-2);}
    .cs .cs-switch a.on{background:var(--cs-purple-2);color:#fff;}
    .cs .cs-plan-ref{font-size:11px;font-weight:600;color:var(--cs-purple-2);margin-top:2px;white-space:nowrap;}
    .cs .cs-agg-note{font-size:11px;font-weight:600;color:var(--cs-muted);margin-top:2px;}
    .cs .cs-lever{background:#fff;border:1px solid var(--cs-line);border-radius:12px;padding:12px 14px;}
    .cs .cs-lever-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;}
    .cs .cs-lever-sum{display:flex;gap:14px;flex-wrap:wrap;font-size:13px;color:var(--cs-muted);margin-top:2px;}
    .cs .cs-lever-sum strong{color:var(--cs-purple-2);}
    /* Leyenda de la unidad de negocio: qué incluyen sus objetivos (vista de grupo, boleta y resumen) */
    .cs .cs-g-cov{display:inline-flex;align-items:center;gap:6px;align-self:flex-start;font-size:11.5px;font-weight:600;line-height:1.3;padding:2px 8px;border:1px solid;border-radius:100px;}
    .cs .cs-g-legend{display:flex;align-items:center;gap:8px;font-size:14px;font-weight:600;padding:10px 14px;border:1px solid;border-radius:12px;margin-bottom:16px;}
    .cs .cs-g-cov-completo{background:#EAF3EC;border-color:#BFD9C6;color:#244632;}
    .cs .cs-g-cov-propuesto{background:#FDF4DA;border-color:#F0D98A;color:#6B4F00;}
    .cs .cs-g-cov-estrategico{background:#F1EEF8;border-color:#D8D0EA;color:#4B3A75;}
    .cs .cs-g-cov-pendiente{background:#F4F4F5;border-color:#D4D4D8;border-style:dashed;color:#52525B;}
</style>
