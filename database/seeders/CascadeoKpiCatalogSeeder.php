<?php

namespace Database\Seeders;

use App\Cascadeo\Models\KpiDefinition as D;
use App\Cascadeo\Models\KpiProfileKpi as P;
use App\Cascadeo\Models\OrgNode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de KPIs del Cascadeo de objetivos por perfil.
 *
 * Fuente: "Fichas Objetivos Individuales MDI.xlsx" (hojas de ficha por puesto): objetivos, KPIs,
 * ponderaciones, metas de referencia y palancas. El color de la celda del KPI define el origen:
 *   verde    → ya se tiene                    → auto
 *   amarillo → se obtiene de los cubos (falta desarrollo a ese nivel) → auto
 *   beige    → sin fuente, captura individual  → manual
 *
 * Versión final de las fichas (revisada el 25 nov 2026). Ajustes respecto al Excel:
 *   - Supervisor ATQ: accidentes e incidentes al 5 % cada uno (el Excel trae 10 % y 10 % y suma
 *     110 %; decisión del 25 nov). Es el bloque "Supervisor de ATQs y EC" del Excel.
 *   - Supervisor EC y Región Sur: se usan los pesos de las filas (suman 100 %); la fórmula TOTAL
 *     del Excel deja fuera el último renglón y dice 95 %.
 *   - Regiones: Centro, Este y Sur tienen su ficha; Administración (Monclova y Laredo, sin gerente
 *     regional) usa la de Centro por mientras (cascadeo.fichas_region).
 *   - Nuevos clientes: solo litros a crédito (la ficha dice "Litros de nuevos clientes").
 *
 * Idempotente: actualiza por (perfil, KPI) y desactiva lo que ya no esté en el catálogo.
 */
class CascadeoKpiCatalogSeeder extends Seeder
{
    /** key => [nombre, unidad, dirección] */
    private const DEFINITIONS = [
        'utilidad_neta'             => ['Utilidad neta', D::UNIT_MONEDA, D::DIRECTION_HIGHER],
        'margen_contribucion'       => ['Margen de contribución', D::UNIT_MONEDA, D::DIRECTION_HIGHER],
        'eficiencia_plan'           => ['Eficiencia dentro del plan', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'cartera_vencida_60'        => ['Cartera vencida mayor a 60 días', D::UNIT_MONEDA, D::DIRECTION_LOWER],
        'tir'                       => ['TIR', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'litros_vendidos'           => ['Litros vendidos', D::UNIT_LITROS, D::DIRECTION_HIGHER],
        'litros_nuevos_clientes'    => ['Litros de crédito de nuevos clientes', D::UNIT_LITROS, D::DIRECTION_HIGHER],
        'atq_nuevos'                => ['ATQs nuevos operando', D::UNIT_UNIDADES, D::DIRECTION_HIGHER],
        'ec_nuevas'                 => ['EC nuevas operando', D::UNIT_UNIDADES, D::DIRECTION_HIGHER],
        'gasto_operativo'           => ['Gasto operativo', D::UNIT_MONEDA, D::DIRECTION_LOWER],
        'gasto_operativo_por_litro' => ['Gasto operativo por litro', D::UNIT_MONEDA, D::DIRECTION_LOWER],
        'sla_surtido'               => ['Nivel de servicio (SLA de surtido)', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'nps'                       => ['Satisfacción (NPS)', D::UNIT_PUNTOS, D::DIRECTION_HIGHER],
        'accidentes'                => ['Número de accidentes', D::UNIT_UNIDADES, D::DIRECTION_LOWER],
        'incidentes'                => ['Número de incidentes', D::UNIT_UNIDADES, D::DIRECTION_LOWER],
        'accidentes_incidentes'     => ['Número de accidentes e incidentes', D::UNIT_UNIDADES, D::DIRECTION_LOWER],
        'contingencias_fiscales'    => ['Contingencias fiscales resueltas', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'obligaciones_fiscales'     => ['Obligaciones fiscales al día', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'cumplimiento_regulatorio'  => ['Índice de cumplimiento regulatorio global', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'cumplimiento_en_tiempo'    => ['Cumplimiento regulatorio en tiempo', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'rotacion_personal'         => ['Rotación de personal operativo', D::UNIT_PORCENTAJE, D::DIRECTION_LOWER],
        'cobertura_posiciones'      => ['Cobertura de posiciones clave', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'cumplimiento_objetivos'    => ['Cumplimiento de objetivos individuales', D::UNIT_PORCENTAJE, D::DIRECTION_HIGHER],
        'proyecto_mdi_479'          => ['Calificación del proyecto MDI-479 (Comodatos)', D::UNIT_PUNTOS, D::DIRECTION_HIGHER],
        'proyecto_mdi_470'          => ['Calificación del proyecto MDI-470 (Venta Cero)', D::UNIT_PUNTOS, D::DIRECTION_HIGHER],
        'proyecto_mdi_472'          => ['Calificación del proyecto MDI-472 (Crédito)', D::UNIT_PUNTOS, D::DIRECTION_HIGHER],
        'proyecto_mdi_508'          => ['Calificación del proyecto MDI-508 (Gasto Operativo)', D::UNIT_PUNTOS, D::DIRECTION_HIGHER],
    ];

    /**
     * Claves que cambiaron de nombre (vieja => nueva). Se renombra la definición, así sus metas y
     * resultados se conservan. Fichas finales (nov 2026): el cumplimiento regulatorio de dirección
     * pasó de "brechas cerradas / permisos vigentes" a "índice global / cumplimiento en tiempo".
     */
    private const RENAMED = [
        'brechas_regulatorias'  => 'cumplimiento_regulatorio',
        'permisos_regulatorios' => 'cumplimiento_en_tiempo',
    ];

    private const AUTO   = P::SOURCE_AUTO;
    private const MANUAL = P::SOURCE_MANUAL;

    private const SEGURIDAD_ATQ = ['Cumplimiento de checklist de salida de ATQs'];
    private const SEGURIDAD_EC  = ['Protocolo de despacho seguro', 'Uso de EPP y equipos contra incendio', 'Detección de riesgos en punto de venta'];
    private const SEGURIDAD_DIR = ['Revisar cumplimiento del programa de seguridad', 'Revisar auditorías', 'Revisar dictámenes anuales'];
    private const SLA_PALANCAS  = ['Pedidos fuera de tiempo', 'Disponibilidad de ATQs'];
    private const NPS_PALANCAS  = ['Tickets recibidos de clientes (quejas)'];
    private const NUEVOS_GERENTE = ['Número de prospectos', '% de conversión de etapas de negociación', 'Cumplimiento al volumen por cliente nuevo'];
    private const PROYECTO      = ['Cumplimiento de tareas'];
    private const SEGURIDAD_REGION = ['Cumplimiento de programa de seguridad', 'Calificación de auditorías de mantenimiento y seguridad'];

    /**
     * perfil => [objetivo => [[kpi, nombre visible, peso, origen, meta de referencia, [palancas]], ...]]
     * El orden es el de la ficha.
     */
    private function catalog(): array
    {
        return [
            OrgNode::PROFILE_DIRECCION => [
                'Garantizar el cumplimiento del resultado financiero comprometido' => [
                    ['utilidad_neta', 'Utilidad neta', 10, self::AUTO, '$194 M', ['Revisar costo financiero']],
                    ['margen_contribucion', 'Margen de contribución', 5, self::AUTO, '≥ mes anterior', ['Revisar descuentos autorizados', 'Revisar notas de crédito']],
                    ['eficiencia_plan', 'Eficiencia dentro del plan', 5, self::AUTO, '16.12%', [
                        'Revisar y ajustar la mezcla de la R en conjunto con gerente de inventarios y gerentes regionales',
                        'Revisar eficiencia en plantas arriba de la teórica',
                    ]],
                    ['cartera_vencida_60', 'Cartera vencida > 60 días', 5, self::AUTO, '< $23.2 M', [
                        'Revisar antigüedad 30-60 días', 'Revisar clientes en gestión de cobranza', 'Revisar % de crédito nuevo con buró',
                    ]],
                    ['tir', 'TIR', 5, self::MANUAL, '≥ 22%', []],
                ],
                'Crecimiento mediante mayor venta en puntos actuales y expansión de red' => [
                    ['litros_vendidos', 'Litros vendidos', 10, self::AUTO, '249 M litros', [
                        'Revisar venta cero', 'Revisar visitas a clientes top', 'Revisar visitas a clientes con mayor variación de consumo',
                        'Revisar cumplimiento de disciplina operativa comercial ATQs',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes', 5, self::AUTO, 'Por definir', ['Revisar cumplimiento de metas de venta de ejecutivos']],
                    ['atq_nuevos', 'ATQs nuevos operando', 5, self::MANUAL, '+60 ATQ', ['Revisar entrega de chasis', 'Revisar capacidad de armado', 'Revisar choferes habilitados']],
                    ['ec_nuevas', 'EC nuevas operando', 5, self::MANUAL, '+10 EC', ['Revisar terrenos viables', 'Revisar avance de permisos', 'Revisar avance de construcción']],
                ],
                'Garantizar la seguridad de la operación' => [
                    ['accidentes', 'Número de accidentes', 5, self::MANUAL, '0', self::SEGURIDAD_DIR],
                    ['incidentes', 'Número de incidentes', 5, self::MANUAL, '↓ año anterior', self::SEGURIDAD_DIR],
                ],
                'Garantizar el cumplimiento fiscal' => [
                    ['contingencias_fiscales', 'Contingencias fiscales resueltas', 5, self::MANUAL, '100%', [
                        'Revisar avance de expedientes', 'Revisar días a vencimiento (SAT)', 'Revisar % de comprobantes en regla',
                    ]],
                    ['obligaciones_fiscales', 'Obligaciones fiscales al día', 5, self::MANUAL, '100%', ['Revisar calendario fiscal', 'Revisar controles volumétricos al día']],
                ],
                'Garantizar el cumplimiento regulatorio' => [
                    ['cumplimiento_regulatorio', 'Índice de cumplimiento global (obligaciones cumplidas / aplicables)', 5, self::MANUAL, '100%', ['Revisar estatus de obligaciones aplicables']],
                    ['cumplimiento_en_tiempo', 'Cumplimiento en tiempo (cumplidas antes del vencimiento / vencidas en el periodo)', 5, self::MANUAL, '100%', ['Revisar días a vencimiento de permisos']],
                ],
                'Completar la estructura organizacional y garantizar el cumplimiento de sus objetivos' => [
                    ['rotacion_personal', 'Rotación de personal operativo', 5, self::MANUAL, '≤ meta', ['Revisar ausentismo', 'Revisar encuesta de clima laboral']],
                    ['cobertura_posiciones', 'Cobertura de posiciones clave', 5, self::MANUAL, '100%', ['Revisar tiempo de cobertura de vacantes', 'Revisar pipeline de candidatos']],
                    // Se calcula con el general de sus reportes directos (cascadeo.kpis_de_reportes_directos)
                    ['cumplimiento_objetivos', 'Cumplimiento de objetivos individuales', 5, self::AUTO, '90%', [
                        'Seguimiento a resultados de cumplimiento de objetivos individuales de reportes directos',
                    ]],
                ],
            ],

            OrgNode::PROFILE_REGION => [
                'Entregar el resultado financiero de la región' => [
                    ['utilidad_neta', 'Utilidad neta de la región', 20, self::AUTO, '$122.9 M (Región Centro)', []],
                    ['margen_contribucion', 'Margen de contribución de la región', 7, self::AUTO, '≥ mes anterior', [
                        'Descuentos (centavos/litro)', '% eficiencia', 'Mix de la región (crédito vs contado)',
                    ]],
                    ['proyecto_mdi_479', 'Calificación del proyecto MDI-479 (Comodatos)', 5, self::MANUAL, '100', self::PROYECTO],
                ],
                'Crecimiento mediante mayor venta en puntos actuales de la región' => [
                    ['litros_vendidos', 'Litros vendidos de la región', 15, self::AUTO, '117.7 M litros (Región Centro)', [
                        'Venta cero de la región', 'Visitas a clientes top', 'Visitas a clientes con mayor variación de consumo',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes de la región', 5, self::AUTO, 'Por definir', self::NUEVOS_GERENTE],
                    ['proyecto_mdi_470', 'Calificación del proyecto MDI-470 (Venta Cero)', 8, self::MANUAL, '100', self::PROYECTO],
                    ['proyecto_mdi_472', 'Calificación del proyecto MDI-472 (Crédito)', 10, self::MANUAL, '100', self::PROYECTO],
                ],
                'Operar la región con eficiencia y buen servicio' => [
                    ['gasto_operativo_por_litro', 'Gasto operativo de la región vs ppto (por litro)', 8, self::AUTO, '≤ ppto', [
                        '% cumplimiento de mantenimiento preventivo', 'Litros de autoconsumo por ATQ', 'Mantenimiento de instalaciones de EC', 'Horas extra en EC',
                    ]],
                    ['sla_surtido', 'SLA de surtido de la región', 5, self::MANUAL, 'Por definir', self::SLA_PALANCAS],
                    ['nps', 'NPS de la región', 5, self::MANUAL, '≥ meta', self::NPS_PALANCAS],
                ],
                'Sostener la operación segura en la región' => [
                    ['accidentes_incidentes', 'Número de accidentes e incidentes en la región', 12, self::MANUAL, '0', self::SEGURIDAD_REGION],
                ],
            ],

            // Mismos KPIs y palancas que Centro; cambian pesos, números y su proyecto (MDI-508)
            OrgNode::PROFILE_REGION_ESTE => [
                'Entregar el resultado financiero de la región' => [
                    ['utilidad_neta', 'Utilidad neta de la región', 20, self::AUTO, '$38.7 M (Región Este)', []],
                    ['margen_contribucion', 'Margen de contribución de la región', 10, self::AUTO, '≥ mes anterior', [
                        'Descuentos (centavos/litro)', '% eficiencia', 'Mix de la región (crédito vs contado)',
                    ]],
                ],
                'Crecimiento mediante mayor venta en puntos actuales de la región' => [
                    ['litros_vendidos', 'Litros vendidos de la región', 20, self::AUTO, '62.6 M litros (Región Este)', [
                        'Venta cero de la región', 'Visitas a clientes top', 'Visitas a clientes con mayor variación de consumo',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes de la región', 10, self::AUTO, 'Por definir', self::NUEVOS_GERENTE],
                ],
                'Operar la región con eficiencia y buen servicio' => [
                    ['gasto_operativo_por_litro', 'Gasto operativo de la región vs ppto (por litro)', 10, self::AUTO, '≤ ppto', [
                        '% cumplimiento de mantenimiento preventivo', 'Litros de autoconsumo por ATQ', 'Mantenimiento de instalaciones de EC', 'Horas extra en EC',
                    ]],
                    ['proyecto_mdi_508', 'Calificación del proyecto MDI-508 (Gasto Operativo)', 10, self::MANUAL, '100', self::PROYECTO],
                    ['sla_surtido', 'SLA de surtido de la región', 5, self::MANUAL, 'Por definir', self::SLA_PALANCAS],
                    ['nps', 'NPS de la región', 5, self::MANUAL, '≥ meta', self::NPS_PALANCAS],
                ],
                'Sostener la operación segura en la región' => [
                    ['accidentes_incidentes', 'Número de accidentes e incidentes en la región', 10, self::MANUAL, '0', self::SEGURIDAD_REGION],
                ],
            ],

            // Sin proyecto MDI-### (por confirmar en la ficha); accidentes e incidentes por separado
            OrgNode::PROFILE_REGION_SUR => [
                'Entregar el resultado financiero de la región' => [
                    ['utilidad_neta', 'Utilidad neta de la región', 30, self::AUTO, '$32.4 M (Región Sur)', []],
                    ['margen_contribucion', 'Margen de contribución de la región', 10, self::AUTO, '≥ mes anterior', [
                        'Descuentos (centavos/litro)', '% eficiencia', 'Mix de la región (crédito vs contado)',
                    ]],
                ],
                'Crecimiento mediante mayor venta en puntos actuales de la región' => [
                    ['litros_vendidos', 'Litros vendidos de la región', 20, self::AUTO, '68.7 M litros (Región Sur)', [
                        'Venta cero de la región', 'Visitas a clientes top', 'Visitas a clientes con mayor variación de consumo',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes de la región', 10, self::AUTO, 'Por definir', self::NUEVOS_GERENTE],
                ],
                'Operar la región con eficiencia y buen servicio' => [
                    ['gasto_operativo_por_litro', 'Gasto operativo de la región (por litro)', 10, self::AUTO, '≤ ppto', [
                        '% cumplimiento de mantenimiento preventivo', 'Litros de autoconsumo por ATQ', 'Cumplimiento de mantenimiento de instalaciones de EC', 'Horas extra en EC',
                    ]],
                    ['sla_surtido', 'SLA de surtido de la región', 5, self::MANUAL, 'Por definir', self::SLA_PALANCAS],
                    ['nps', 'NPS de la región', 5, self::MANUAL, '≥ meta', self::NPS_PALANCAS],
                ],
                'Sostener la operación segura en la región' => [
                    ['accidentes', 'Número de accidentes en la región', 5, self::MANUAL, '0', self::SEGURIDAD_REGION],
                    ['incidentes', 'Número de incidentes en la región', 5, self::MANUAL, 'Por definir', self::SEGURIDAD_REGION],
                ],
            ],

            OrgNode::PROFILE_ZONA => [
                'Entregar el resultado de la zona' => [
                    ['utilidad_neta', 'Utilidad neta de la zona vs ppto', 30, self::AUTO, '≥ ppto', []],
                    ['margen_contribucion', 'Margen de contribución de la zona', 10, self::AUTO, '≥ mes anterior', [
                        'Descuentos (centavos/litro)', '% eficiencia', 'Mix de la zona (crédito vs contado)',
                    ]],
                ],
                'Crecimiento mediante mayor venta en puntos actuales de la zona' => [
                    ['litros_vendidos', 'Litros vendidos de la zona', 20, self::AUTO, 'Meta de zona', [
                        'Venta cero de la región', 'Visitas a clientes top', 'Visitas a clientes con mayor variación de consumo',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes de la zona', 10, self::AUTO, 'Por definir', self::NUEVOS_GERENTE],
                ],
                'Operar la zona con eficiencia y buen servicio' => [
                    ['gasto_operativo', 'Gasto operativo de la zona', 10, self::AUTO, '≤ ppto', [
                        '% cumplimiento de mantenimiento preventivo', 'Litros de autoconsumo por ATQ',
                        'Cumplimiento de mantenimiento de instalaciones de EC', 'Horas extra en EC',
                    ]],
                    ['sla_surtido', 'SLA de surtido de la zona', 5, self::MANUAL, 'Por definir', self::SLA_PALANCAS],
                    ['nps', 'NPS de la zona', 5, self::MANUAL, '≥ meta', self::NPS_PALANCAS],
                ],
                'Sostener la operación segura en la zona' => [
                    ['accidentes', 'Accidentes en la zona', 5, self::MANUAL, '0', self::SEGURIDAD_ATQ],
                    ['incidentes', 'Incidentes en la zona', 5, self::MANUAL, 'Por definir', self::SEGURIDAD_ATQ],
                ],
            ],

            OrgNode::PROFILE_SUPERVISOR_ATQ => [
                'Entregar el resultado de su ratio' => [
                    ['utilidad_neta', 'Utilidad neta de su ratio vs ppto', 30, self::AUTO, 'Por definir', []],
                    ['margen_contribucion', 'Margen de contribución de su ratio', 10, self::AUTO, '≥ mes anterior', ['Mix de la plaza (crédito vs contado)']],
                ],
                'Maximizar la venta de su ratio' => [
                    ['litros_vendidos', 'Venta de su ratio (litros) vs meta', 20, self::AUTO, 'Por definir', [
                        'Venta diaria ATQ', 'Venta cero de la región', 'Visitas a clientes top', 'Visitas a clientes con mayor variación de consumo',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes', 10, self::AUTO, 'Por definir', ['Número de prospectos']],
                ],
                'Operar con eficiencia y buen servicio' => [
                    ['gasto_operativo', 'Gasto operativo de su ratio vs ppto', 10, self::AUTO, '≤ ppto', [
                        '% cumplimiento de mantenimiento preventivo', 'Litros de autoconsumo por ATQ',
                    ]],
                    ['sla_surtido', 'SLA de surtido de su ratio', 5, self::MANUAL, 'Por definir', self::SLA_PALANCAS],
                    ['nps', 'NPS de su ratio', 5, self::MANUAL, '≥ meta', self::NPS_PALANCAS],
                ],
                'Sostener la operación segura de su ratio' => [
                    ['accidentes', 'Accidentes de su ratio', 5, self::MANUAL, '0', self::SEGURIDAD_ATQ],
                    ['incidentes', 'Incidentes de su ratio', 5, self::MANUAL, '0', self::SEGURIDAD_ATQ],
                ],
            ],

            OrgNode::PROFILE_SUPERVISOR_EC => [
                'Entregar el resultado de su ratio' => [
                    ['utilidad_neta', 'Utilidad neta de su ratio vs ppto', 30, self::AUTO, 'Por definir', []],
                    ['margen_contribucion', 'Margen de contribución de su ratio', 10, self::AUTO, '≥ mes anterior', ['Mix de la plaza (crédito vs contado)']],
                ],
                'Maximizar la venta de su ratio' => [
                    ['litros_vendidos', 'Venta de su ratio (litros) vs meta', 20, self::AUTO, 'Por definir', [
                        'Venta diaria EC', 'Apego a apertura y cierre de EC (disponibilidad de la EC)',
                    ]],
                    ['litros_nuevos_clientes', 'Litros de crédito de nuevos clientes', 10, self::AUTO, 'Por definir', ['Número de prospectos']],
                ],
                'Operar con eficiencia y buen servicio' => [
                    // Era captura manual (beige); sale del reporte MARGEN CON GASTOS por estación (oct 2026).
                    ['gasto_operativo', 'Gasto operativo de su ratio vs ppto', 10, self::AUTO, '≤ ppto', [
                        'Mantenimiento de instalaciones de EC', 'Horas extra en EC',
                    ]],
                    ['nps', 'NPS de su ratio', 10, self::MANUAL, '≥ meta', self::NPS_PALANCAS],
                ],
                'Sostener la operación segura de su ratio' => [
                    ['accidentes', 'Accidentes de su ratio', 5, self::MANUAL, '0', self::SEGURIDAD_EC],
                    ['incidentes', 'Incidentes de su ratio', 5, self::MANUAL, '0', self::SEGURIDAD_EC],
                ],
            ],
        ];
    }

    public function run(): void
    {
        DB::transaction(function () {
            $definitionIds = [];

            foreach (self::RENAMED as $old => $new) {
                if (! D::where('key', $new)->exists()) {
                    D::where('key', $old)->update(['key' => $new]);
                }
            }

            foreach (self::DEFINITIONS as $key => [$name, $unit, $direction]) {
                $definitionIds[$key] = D::updateOrCreate(
                    ['key' => $key],
                    ['name' => $name, 'unit' => $unit, 'direction' => $direction, 'is_active' => true]
                )->id;
            }

            foreach ($this->catalog() as $profile => $objectives) {
                $keptIds = [];
                $order   = 0;

                foreach ($objectives as $objective => $rows) {
                    foreach ($rows as [$key, $displayName, $weight, $source, $targetNote, $levers]) {
                        $keptIds[] = P::updateOrCreate(
                            ['profile' => $profile, 'kpi_definition_id' => $definitionIds[$key]],
                            [
                                'display_name' => $displayName,
                                'objective'    => $objective,
                                'weight'       => $weight,
                                'source'       => $source,
                                'target_note'  => $targetNote,
                                'levers'       => $levers,
                                'sort_order'   => ++$order,
                                'is_active'    => true,
                            ]
                        )->id;
                    }
                }

                P::where('profile', $profile)
                    ->whereNotIn('id', $keptIds)
                    ->update(['is_active' => false]);
            }
        });
    }
}
