<?php

namespace App\Services\Clara;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Transacciones de EJEMPLO para la vista previa de Tarjeta Clara (no son datos reales).
 *
 * Imitan la forma de lo que bajaremos de la API de Clara (/api/v3/transactions) para poder revisar
 * el diseño antes de la sincronización. Siempre salen iguales (semilla fija) para que las
 * pantallas no cambien entre recargas. Se borra cuando exista clara_transactions.
 */
final class ClaraDemoDataset
{
    /** Empresas con credenciales de Clara (una key por empresa) y su peso en el volumen de ejemplo. */
    private const COMPANIES = [
        'Mercantil Distribuidora'             => 40,
        'IBPME'                               => 8,
        'Propane'                             => 6,
        'Videnci'                             => 5,
        'Transportes Migar'                   => 3,
        'Veritas Energía'                     => 5,
        'Combustibles Termogas'               => 4,
        'Distribuidora GVR'                   => 4,
        'Gasolinera Ebano'                    => 3,
        'Soluciones para el Transporte'       => 4,
        'Terminal Almacén Logística'          => 3,
        'SUPER SERVICIO 54'                   => 2,
        'Servicios Organizacionales Monclova' => 2,
        'Servicios Ramírez Tepatitlán'        => 2,
        'Somos Pacto'                         => 2,
        'Asesorías DAVAL'                     => 1,
        'Inmobiliaria Jovimi'                 => 1,
        'Terrenos Vigía'                      => 1,
    ];

    /** Categoría => [comercios, monto mínimo, monto máximo, % con factura]. */
    private const CATEGORIES = [
        'Alimentos'             => [['RESTAURANTE LA PARROQUIA', 'TACOS EL GÜERO', 'CAFETERIA CENTRAL', 'COCINA ECONOMICA DOÑA LUPE', 'STARBUCKS'], 80, 650, 62],
        'Transporte'            => [['CASETA AUTOPISTA MTY-SALTILLO', 'UBER', 'DIDI', 'CASETA PERIFERICO MTY', 'ESTACIONAMIENTO CENTRO'], 40, 900, 70],
        'Venta Minorista'       => [['HOME DEPOT', 'OFFICE DEPOT', 'WALMART', 'FERRETERIA EL MARTILLO', 'COSTCO'], 120, 3500, 80],
        'Combustibles'          => [['GASOLINERA DEL NORTE', 'GASOL TAMATAN', 'SERVICIO LAS PALMAS', 'ENERGETICOS POTOSINOS'], 350, 2600, 88],
        'Viajes'                => [['VOLARIS', 'VIVA AEROBUS', 'HOTEL CITY EXPRESS', 'HOTEL FIESTA INN', 'AEROMEXICO'], 900, 9500, 85],
        'Pagos Gubernamentales' => [['SAT PAGO DE DERECHOS', 'TESORERIA MUNICIPAL', 'SECRETARIA DE MOVILIDAD'], 250, 15000, 55],
        'Salud'                 => [['FARMACIA SAN PABLO', 'FARMACIAS GUADALAJARA', 'LABORATORIO CLINICO'], 150, 2200, 72],
        'Comunicaciones'        => [['TELCEL', 'AT&T', 'TOTALPLAY'], 120, 1300, 90],
        'Comercio Digital'      => [['AMAZON MX', 'MERCADO LIBRE', 'GOOGLE WORKSPACE'], 150, 4000, 68],
        'Otros'                 => [['SERVICIOS VARIOS', 'PAPELERIA LA ESCOLAR', 'TINTORERIA EXPRESS'], 100, 5000, 50],
    ];

    /** Peso de cada categoría en el número de transacciones. */
    private const CATEGORY_WEIGHTS = [
        'Alimentos' => 32, 'Transporte' => 23, 'Venta Minorista' => 17, 'Combustibles' => 11, 'Viajes' => 9,
        'Pagos Gubernamentales' => 2, 'Salud' => 2, 'Comunicaciones' => 1, 'Comercio Digital' => 1, 'Otros' => 2,
    ];

    private const GROUPS = [
        'Inventarios', 'Auditores', 'Supervisor ATQ', 'Operaciones', 'Reposiciones', 'Gerente de zona',
        'Gerente regional', 'Mantenimiento', 'Técnico', 'Administración', 'Proyectos', 'RH',
    ];

    private const ZONES = ['Monterrey', 'San Nicolás', 'Tamaulipas', 'Nuevo León', 'San Luis Potosí', 'Coahuila', 'Veracruz', 'CDMX'];

    private const FIRST_NAMES = [
        'Ana', 'Luis', 'María', 'Jorge', 'Laura', 'Carlos', 'Sofía', 'Miguel', 'Daniela', 'José', 'Fernanda', 'Ricardo',
        'Paola', 'Alejandro', 'Gabriela', 'Héctor', 'Valeria', 'Roberto', 'Mariana', 'Eduardo', 'Claudia', 'Raúl',
    ];

    private const LAST_NAMES = [
        'García', 'Martínez', 'López', 'Hernández', 'González', 'Pérez', 'Rodríguez', 'Sánchez', 'Ramírez', 'Torres',
        'Flores', 'Rivera', 'Gómez', 'Díaz', 'Cruz', 'Morales', 'Reyes', 'Ortiz', 'Gutiérrez', 'Castillo',
    ];

    private const TRANSACTIONS = 2400;

    private static ?Collection $rows = null;

    /** @return Collection<int, array> */
    public static function rows(): Collection
    {
        return self::$rows ??= self::generate();
    }

    private static function generate(): Collection
    {
        mt_srand(20261126);

        $people = self::people(140);
        $start = CarbonImmutable::parse('2024-08-01')->timestamp;
        $end = CarbonImmutable::parse('2026-11-15')->timestamp;
        $rows = [];

        for ($i = 0; $i < self::TRANSACTIONS; $i++) {
            $person = $people[array_rand($people)];
            $category = self::weighted(self::CATEGORY_WEIGHTS);
            [$merchants, $min, $max, $invoicePct] = self::CATEGORIES[$category];

            // Más movimiento en los meses recientes, como en el reporte real.
            $date = CarbonImmutable::createFromTimestamp((int) ($start + ($end - $start) * sqrt(mt_rand() / mt_getrandmax())));

            $amount = round($min + ($max - $min) * (mt_rand() / mt_getrandmax()) ** 2.2, 2);
            $isUsd = $category === 'Viajes' || $category === 'Comercio Digital' ? mt_rand(1, 100) <= 12 : false;
            $status = mt_rand(1, 100) <= 7 ? 'rejected' : 'authorized';
            $isRefund = $status === 'authorized' && mt_rand(1, 1000) <= 6;

            $rows[] = [
                'uuid'              => sprintf('demo-%05d', $i + 1),
                'company'           => $person['company'],
                'operation_date'    => $date->toDateString(),
                'holder_name'       => $person['name'],
                'group'             => $person['group'],
                'zone'              => $person['zone'],
                'card_last4'        => $person['card'],
                'category'          => $category,
                'merchant'          => $merchants[array_rand($merchants)],
                'amount_mxn'        => $isRefund ? -$amount : $amount,
                'original_amount'   => $isUsd ? round($amount / 17.6, 2) : ($isRefund ? -$amount : $amount),
                'original_currency' => $isUsd ? 'USD' : 'MXN',
                'status'            => $status,
                'approval_status'   => $status === 'rejected' ? null : self::weighted(['approved' => 82, 'needs_approval' => 15, 'rejected' => 3]),
                'has_invoice'       => $status === 'authorized' && mt_rand(1, 100) <= $invoicePct,
                'has_attachments'   => mt_rand(1, 100) <= 35,
            ];
        }

        mt_srand();

        return collect($rows)->sortByDesc('operation_date')->values();
    }

    private static function people(int $count): array
    {
        $people = [];
        for ($i = 0; $i < $count; $i++) {
            $people[] = [
                'name'    => self::FIRST_NAMES[array_rand(self::FIRST_NAMES)] . ' '
                    . self::LAST_NAMES[array_rand(self::LAST_NAMES)] . ' '
                    . self::LAST_NAMES[array_rand(self::LAST_NAMES)],
                'company' => self::weighted(self::COMPANIES),
                'group'   => self::GROUPS[array_rand(self::GROUPS)],
                'zone'    => self::ZONES[array_rand(self::ZONES)],
                'card'    => str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT),
            ];
        }

        return $people;
    }

    /** Elige una llave según su peso. */
    private static function weighted(array $weights): string
    {
        $pick = mt_rand(1, array_sum($weights));
        foreach ($weights as $key => $weight) {
            if (($pick -= $weight) <= 0) {
                return $key;
            }
        }

        return array_key_first($weights);
    }
}
