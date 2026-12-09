<?php

namespace App\Cascadeo\Console\Commands;

use App\Cascadeo\Models\OrgNode;
use App\Cascadeo\Services\NewCustomerTargets;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Calcula y guarda las metas de "Litros de crédito de nuevos clientes" con lo vendido: promedio de
 * los meses base + un incremento, y región y dirección como suma de sus zonas. Ver NewCustomerTargets.
 * Se corre después de cargar los cubos de los meses base (cascadeo:cubo).
 */
class CascadeoMetasNuevos extends Command
{
    protected $signature = 'cascadeo:metas-nuevos
                            {anio : Año (AAAA)}
                            {--meses=1-12 : Meses que reciben la meta (p. ej. 1-12, 11-12 o 11,12)}
                            {--base=2-8 : Meses cuyo real se promedia}
                            {--incremento=10 : % que se suma al promedio}
                            {--meta=* : Meta mensual fija para un nodo, por su clave: --meta=176842=20000 (se puede repetir)}
                            {--usuario= : Correo de quien corre la carga (queda en la bitácora)}
                            {--dry-run : Muestra las metas sin guardar nada}';

    protected $description = 'Calcula las metas de litros de crédito de nuevos clientes del Cascadeo';

    private const STATUS = [
        NewCustomerTargets::OK      => 'se carga',
        NewCustomerTargets::MANUAL  => 'capturada a mano (se conserva)',
        NewCustomerTargets::CERRADO => 'mes cerrado (no se toca)',
    ];

    public function handle(NewCustomerTargets $targets): int
    {
        if (! preg_match('/^\d{4}$/', $this->argument('anio'))) {
            $this->error('El año debe ser AAAA.');
            return self::FAILURE;
        }
        $year = (int) $this->argument('anio');

        try {
            $months = NewCustomerTargets::parseMonths((string) $this->option('meses'));
            $base   = NewCustomerTargets::parseMonths((string) $this->option('base'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        if (! is_numeric($this->option('incremento'))) {
            $this->error('El incremento debe ser un número (por ciento).');
            return self::FAILURE;
        }

        $fixed = [];
        foreach ((array) $this->option('meta') as $raw) {
            if (! preg_match('/^\s*([^=\s]+)\s*=\s*([\d.,]+)\s*$/', $raw, $m) || ! is_numeric($value = str_replace(',', '', $m[2]))) {
                $this->error("--meta inválida: \"{$raw}\" (usa clave=litros, p. ej. 176842=20000)");
                return self::FAILURE;
            }
            $fixed[$m[1]] = (float) $value;
        }

        $user = null;
        if ($email = $this->option('usuario')) {
            $user = User::where('email', $email)->first();
            if (! $user) {
                $this->error("No existe un usuario con el correo {$email}.");
                return self::FAILURE;
            }
        }

        try {
            $result = $targets->calculate($year, $months, $base, (float) $this->option('incremento'), $fixed, $user, (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $mes = fn (int $m) => NewCustomerTargets::range([$m]);
        $this->table(
            ['Nodo', 'Clave', 'Real de los meses base', 'Promedio', 'Meta mensual', 'Meses', 'Notas'],
            array_map(function (array $r) use ($mes) {
                $byStatus = collect($r['months'])->map(fn ($status, $m) => [$m, $status])->groupBy(1);
                $notes    = $byStatus->except(NewCustomerTargets::OK)
                    ->map(fn ($rows, $status) => self::STATUS[$status] . ': ' . $rows->pluck(0)->map($mes)->implode(', '))
                    ->values();
                if ($r['fixed']) {
                    $notes->prepend('meta fija (--meta)');
                }
                if (isset($r['sum_of'])) {
                    $notes->prepend("suma de {$r['sum_of']} zona(s)");
                }
                if (isset($r['cohort_rate'])) {
                    $notes->prepend('por camada: ' . number_format($r['cohort_rate'], 0) . ' L nuevos por mes × número de mes'
                        . (! empty($r['inherited']) ? ' (ritmo de su zona: llegó después de los meses base)' : ''));
                }

                return [
                    $r['node']->name . ' (' . $r['node']->kind . ')',
                    $r['node']->external_key,
                    $r['base'] ? collect($r['base'])->map(fn ($v, $m) => $mes($m) . ' ' . number_format($v, 0))->implode(' · ') : '—',
                    $r['average'] !== null ? number_format($r['average'], 0) : '—',
                    match (true) {
                        isset($r['cohort_rate']) && ! empty($r['by_month']) => $mes((int) array_key_first($r['by_month'])) . ' ' . number_format(reset($r['by_month']), 0)
                            . ' → ' . $mes((int) array_key_last($r['by_month'])) . ' ' . number_format(end($r['by_month']), 0),
                        isset($r['cohort_rate'])                             => 'sin meta (sin clientes nuevos en los meses base)',
                        $r['meta'] !== null                                  => number_format($r['meta'], 0),
                        default                                              => 'sin meta (no tiene real en los meses base)',
                    },
                    collect($r['months'])->filter(fn ($s) => $s === NewCustomerTargets::OK)->keys()->map($mes)->implode(', ') ?: '—',
                    $notes->implode('; '),
                ];
            }, $result['rows'])
        );

        foreach ($result['unknown'] as $key) {
            $this->warn("--meta={$key}: no hay un nodo medido con esa clave.");
        }

        if ($result['rows'] && collect($result['rows'])->contains(fn ($r) => $r['node']->kind === OrgNode::KIND_SUPERVISOR)) {
            $this->line('A los supervisores solo se les pone meta en los meses en que tenían la ratio (con litros en el cubo); los meses sin cubo cargado sí la llevan.');
        }

        $run = $result['run'];
        $this->info($run->dry_run ? 'Dry-run: no se guardó nada.' : "Carga #{$run->id}: {$result['saved']} metas guardadas.");

        return self::SUCCESS;
    }
}
