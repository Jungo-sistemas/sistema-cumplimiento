<?php

namespace Tests\Feature\Cascadeo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * cascadeo:cierre corre las cargas del mes en orden y salta lo que depende de un paso que falló.
 * Aquí sin fuentes reales: sin cubo en la carpeta, el cubo falla y Finanzas no corre.
 */
class CascadeoCierreTest extends TestCase
{
    use RefreshDatabase;

    public function test_validates_period_and_files(): void
    {
        $this->artisan('cascadeo:cierre', ['periodo' => '2026-13'])->assertFailed();
        $this->artisan('cascadeo:cierre', ['periodo' => '2026-11', '--captura' => 'no-existe.xlsx'])
            ->expectsOutputToContain('No se puede leer el archivo de --captura')
            ->assertFailed();
        $this->artisan('cascadeo:cierre', ['periodo' => '2026-11', '--choferes' => __FILE__])
            ->expectsOutputToContain('--choferes va junto con --contado')
            ->assertFailed();
    }

    public function test_a_failed_step_skips_what_depends_on_it(): void
    {
        $empty = sys_get_temp_dir() . '/cascadeo-cierre-' . uniqid();
        mkdir($empty);
        config(['cascadeo.cubos_path' => $empty, 'cascadeo.finanzas_path' => $empty]);

        $this->artisan('cascadeo:cierre', ['periodo' => '2026-11', '--sin-kpi' => true])
            ->expectsOutputToContain('Falló: Cubo de ventas')   // Finanzas depende del cubo
            ->expectsOutputToContain('Hubo pasos con error')
            ->assertFailed();

        rmdir($empty);
    }

    public function test_weekly_cut_only_runs_cube_and_kpi_platform(): void
    {
        $empty = sys_get_temp_dir() . '/cascadeo-cierre-' . uniqid();
        mkdir($empty);
        config(['cascadeo.cubos_path' => $empty]);

        $this->artisan('cascadeo:cierre', ['periodo' => '2026-11', '--solo-semanal' => true, '--sin-kpi' => true, '--captura' => __FILE__])
            ->expectsOutputToContain('Corte semanal')
            ->doesntExpectOutputToContain('Excel de captura (cascadeo:captura)')
            ->assertFailed();   // el cubo no existe en la carpeta vacía

        rmdir($empty);
    }
}
