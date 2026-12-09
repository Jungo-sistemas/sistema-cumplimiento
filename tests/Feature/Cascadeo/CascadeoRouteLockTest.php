<?php

namespace Tests\Feature\Cascadeo;

use App\Cascadeo\Models\KpiCapturePermission;
use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CascadeoKpiCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Con CASCADEO_ADMINS, nadie fuera de la lista entra a ninguna ruta del Cascadeo, ni escribiendo la
 * URL: se prueban todas las rutas cascadeo.* (GET y POST) con cada tipo de usuario que no debe entrar.
 */
class CascadeoRouteLockTest extends TestCase
{
    use RefreshDatabase;

    private Company $mdi;
    private Company $other;
    private OrgNode $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $group       = Group::create(['name' => 'Test', 'slug' => 'test', 'is_active' => true]);
        $this->mdi   = Company::create(['name' => 'MERCANTIL DISTRIBUIDORA', 'group_id' => $group->id]);
        $this->other = Company::create(['name' => 'Otra', 'group_id' => $group->id]);
        foreach (['superadmin', 'admin', 'operative', 'readonly', 'auditor', 'kpi'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }
        $this->seed(CascadeoKpiCatalogSeeder::class);

        $this->dir = OrgNode::create(['company_id' => $this->mdi->id, 'kind' => OrgNode::KIND_DIRECCION, 'name' => 'Dirección', 'external_key' => '06', 'is_measured' => true]);
        OrgNode::create(['company_id' => $this->mdi->id, 'parent_id' => $this->dir->id, 'kind' => OrgNode::KIND_ZONA, 'name' => 'Zona 01', 'external_key' => '06-01', 'is_measured' => true]);

        config(['cascadeo.company_ids' => [$this->mdi->id], 'cascadeo.admins' => ['uno@example.com', 'dos@example.com']]);
    }

    private function user(string $role, ?Company $company, string $scope = 'company', ?string $email = null, array $extra = []): User
    {
        return User::factory()->create(array_filter([
            'role_id' => Role::where('slug', $role)->value('id'), 'company_id' => $company?->id, 'group_id' => $company?->group_id ?? $this->mdi->group_id,
            'scope_level' => $scope, 'module_access' => 'cumplimiento', 'status' => 'active', 'email' => $email,
        ]) + $extra);
    }

    /** @return array<int, array{0: string, 1: string}> [método, url] de cada ruta del Cascadeo */
    private function cascadeoRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'cascadeo.')) {
                continue;
            }
            $url = url(str_replace('{orgNode}', (string) $this->dir->id, $route->uri()));
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = [$method, $url];
            }
        }

        return $out;
    }

    private function assertLockedOut(User $user, string $who): void
    {
        foreach ($this->cascadeoRoutes() as [$method, $url]) {
            $response = $this->actingAs($user)->call($method, $url, ['periodo' => '2026-10', 'kpi_definition_id' => 1, 'org_node_id' => $this->dir->id]);
            $status   = $response->getStatusCode();
            $this->assertTrue(
                $status === 403 || ($status === 302 && ! str_contains((string) $response->headers->get('Location'), '/cascadeo')),
                "{$who}: {$method} {$url} respondió {$status}" . ($status === 302 ? ' → ' . $response->headers->get('Location') : '')
            );
        }
    }

    public function test_every_cascadeo_route_is_closed_to_everyone_outside_the_admin_list(): void
    {
        $this->assertGreaterThanOrEqual(15, count($this->cascadeoRoutes()), 'se prueban todas las rutas del módulo');

        $cases = [
            'admin de MDI fuera de la lista'                => $this->user('admin', $this->mdi),
            'admin de grupo fuera de la lista'               => $this->user('admin', $this->mdi, 'group'),
            'admin de otra empresa'                          => $this->user('admin', $this->other),
            'admin de otra empresa con correo de la lista'   => $this->user('admin', $this->other, 'company', 'dos@example.com'),
            'admin de la lista sin Objetivos'                => $this->user('admin', $this->mdi, 'company', 'uno@example.com', ['portal_modules' => ['regulatorio']]),
            'operativo de MDI'                               => $this->user('operative', $this->mdi),
            'solo vista de MDI'                              => $this->user('readonly', $this->mdi),
            'auditor de MDI'                                 => $this->user('auditor', $this->mdi),
        ];

        // Aunque tenga un nodo de dirección o permisos de captura y validación ligados
        $linked = $this->user('operative', $this->mdi);
        $linked->orgNodes()->attach($this->dir->id);
        foreach ([KpiCapturePermission::ROLE_CAPTURE, KpiCapturePermission::ROLE_VALIDATE] as $role) {
            KpiCapturePermission::create(['user_id' => $linked->id, 'role' => $role]);
        }
        $cases['operativo con nodo de dirección y permisos'] = $linked;

        foreach ($cases as $who => $user) {
            $this->assertFalse($user->canAccessCascadeo(), $who);
            $this->assertLockedOut($user, $who);
        }
    }

    public function test_the_access_command_says_which_lock_fails(): void
    {
        // Admin de la lista, pero de otra empresa: el candado que falla es el alcance
        $this->user('admin', $this->other, 'company', 'uno@example.com');
        $this->artisan('cascadeo:acceso', ['correo' => 'uno@example.com'])
            ->expectsOutputToContain('Alcanza a MERCANTIL DISTRIBUIDORA')
            ->expectsOutputToContain('Ve el Cascadeo: NO')
            ->assertSuccessful();

        // Con alcance de grupo (el de MDI) ya entra
        User::where('email', 'uno@example.com')->update(['scope_level' => 'group']);
        $this->artisan('cascadeo:acceso', ['correo' => 'uno@example.com'])
            ->expectsOutputToContain('Ve el Cascadeo: sí')
            ->expectsOutputToContain('Árbol que ve: Dirección')
            ->assertSuccessful();

        $this->artisan('cascadeo:acceso', ['correo' => 'nadie@example.com'])->assertFailed();
    }

    public function test_the_two_listed_admins_get_in(): void
    {
        foreach (['uno@example.com', 'dos@example.com'] as $email) {
            $admin = $this->user('admin', $this->mdi, 'company', $email);
            foreach (['cascadeo.index', 'cascadeo.summary', 'cascadeo.capture.index', 'cascadeo.imports.index', 'cascadeo.validations.index'] as $name) {
                $this->actingAs($admin)->get(route($name))->assertOk();
            }
        }
    }
}
