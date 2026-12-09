<?php

namespace App\Cascadeo\Services;

use App\Cascadeo\Models\OrgNode;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Crea los usuarios del Cascadeo (rol kpi) desde el organigrama: a cada nodo medido con
 * responsable (gerente de zona, gerente regional, supervisor) le busca el correo de esa persona
 * en los archivos de origen y lo liga a su nodo (cascadeo_user_nodes).
 *
 *   gerentes de zona     CSV del organigrama (gerente, correo; el último mes)
 *   gerentes regionales  CSV del organigrama (regional, correo)
 *   supervisores         CSV de metas de contado (supervisor, correo; el último mes)
 *
 * Si el usuario ya existe (por correo) solo se liga; no se le cambia el rol ni la contraseña. Los
 * nuevos se crean activos con contraseña al azar: entran con "¿Olvidaste tu contraseña?".
 * Con $localEmails los correos pasan a <usuario>@example.com (ambientes de prueba: el 2FA no
 * manda correo real). Dirección no está en los archivos: se liga con cascadeo:ligar.
 */
class UserProvisioner
{
    public const CREATED = 'crea';
    public const LINKED  = 'liga';
    public const ALREADY = 'ya ligado';
    public const NOEMAIL = 'sin correo';

    /**
     * @return array{rows: array<int, array{node: OrgNode, person: string, email: ?string, action: string, note: ?string}>, created: int, linked: int}
     */
    public function provision(string $zonales, string $regionales, string $supervisores, bool $localEmails = false, bool $dryRun = false): array
    {
        // Cada nivel toma el correo de su propio archivo (una persona puede venir en dos, p. ej. un
        // gerente regional que antes fue gerente de zona); el supervisor, si no está en el de
        // metas, el de gerentes de zona (gerentes de zona que también llevan una ratio).
        $zoneEmails = $this->emails($zonales, ['gerente', 'correo'], 'gerente');
        $byKind     = [
            OrgNode::KIND_REGION     => $this->emails($regionales, ['regional', 'correo'], 'regional'),
            OrgNode::KIND_ZONA       => $zoneEmails,
            OrgNode::KIND_SUPERVISOR => $this->emails($supervisores, ['supervisor', 'correo'], 'supervisor') + $zoneEmails,
        ];

        $company = Company::find(config('cascadeo.company_ids')[0] ?? null);
        $roleId  = Role::where('slug', config('cascadeo.role'))->value('id');
        if (! $company || ! $roleId) {
            throw new RuntimeException('Falta la empresa del Cascadeo (CASCADEO_COMPANY_IDS) o el rol kpi (db:seed --class=CascadeoSeeder).');
        }

        $nodes = OrgNode::with('users:id,name,email')
            ->measured()
            ->where('company_id', $company->id)
            ->whereIn('kind', [OrgNode::KIND_REGION, OrgNode::KIND_ZONA, OrgNode::KIND_SUPERVISOR])
            ->whereNotNull('responsible')
            ->orderByRaw("case kind when 'region' then 1 when 'zona' then 2 else 3 end")
            ->orderBy('external_key')
            ->get();

        $rows    = [];
        $created = $linked = 0;

        $work = function () use ($nodes, $byKind, $localEmails, $dryRun, $company, $roleId, &$rows, &$created, &$linked) {
            $planned = [];   // dry-run: correos que ya se "crearon" (un gerente de zona que también es supervisor)
            foreach ($nodes as $node) {
                $email = $byKind[$node->kind][self::normalize($node->responsible)] ?? null;
                if ($email && $localEmails) {
                    $email = Str::before($email, '@') . '@example.com';
                }

                if (! $email) {
                    $rows[] = ['node' => $node, 'person' => $node->responsible, 'email' => null, 'action' => self::NOEMAIL, 'note' => 'no aparece en los archivos'];
                    continue;
                }

                $user = User::where('email', $email)->first();
                $note = $node->users->reject(fn ($u) => $u->email === $email)->isNotEmpty()
                    ? 'el nodo ya tenía a ' . $node->users->reject(fn ($u) => $u->email === $email)->pluck('name')->join(', ')
                    : null;

                if ($user && $node->users->contains('id', $user->id)) {
                    $rows[] = ['node' => $node, 'person' => $node->responsible, 'email' => $email, 'action' => self::ALREADY, 'note' => $note];
                    continue;
                }

                $isNew = ! $user && ! isset($planned[$email]);
                $planned[$email] = true;
                if ($isNew) {
                    $created++;
                    if (! $dryRun) {
                        $user = self::createUser($node->responsible, $email, $company, $roleId);
                    }
                } elseif ($user && $user->role?->slug !== config('cascadeo.role')) {
                    $note = trim(($note ? "{$note}; " : '') . "ya existe con rol {$user->role?->slug}: no se le cambia");
                }

                if (! $isNew) {
                    $linked++;
                }
                if (! $dryRun) {
                    $user->orgNodes()->syncWithoutDetaching([$node->id]);
                }
                $rows[] = ['node' => $node, 'person' => $node->responsible, 'email' => $email, 'action' => $isNew ? self::CREATED : self::LINKED, 'note' => $note];
            }
        };

        $dryRun ? $work() : DB::transaction($work);

        return ['rows' => $rows, 'created' => $created, 'linked' => $linked];
    }

    /**
     * Usuario nuevo del Cascadeo: rol kpi, solo el módulo Objetivos, activo y con contraseña al azar
     * (entra con "¿Olvidaste tu contraseña?").
     */
    public static function createUser(string $name, string $email, Company $company, int $roleId): User
    {
        return User::create([
            'name'              => $name,
            'email'             => $email,
            'password'          => Str::password(20),
            'company_id'        => $company->id,
            'group_id'          => $company->group_id,
            'scope_level'       => 'company',
            'role_id'           => $roleId,
            'module_access'     => 'cumplimiento',
            // Solo el módulo Objetivos del portal (App\Support\PortalModules), donde vive el Cascadeo
            'portal_modules'    => ['objetivos'],
            'status'            => 'active',
            'email_verified_at' => now(),
        ]);
    }

    /** @return array<string, string> nombre normalizado => correo (el último renglón de cada persona) */
    private function emails(string $path, array $required, string $nameColumn): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el archivo: {$path}");
        }

        $handle  = fopen($path, 'r');
        $header  = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($handle));
        $columns = array_map(fn ($c) => Str::lower(trim($c)), str_getcsv(trim($header), ',', '"', ''));
        if ($missing = array_diff($required, $columns)) {
            fclose($handle);
            throw new RuntimeException(basename($path) . ': faltan columnas ' . implode(', ', $missing));
        }

        $rows = [];
        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row = array_combine($columns, array_pad(array_slice(array_map('strval', $values), 0, count($columns)), count($columns), ''));
            $rows[] = $row;
        }
        fclose($handle);

        // El último mes manda (si hay columna mes)
        usort($rows, fn ($a, $b) => (int) ($a['mes'] ?? 0) <=> (int) ($b['mes'] ?? 0));

        $out = [];
        foreach ($rows as $row) {
            $name  = self::normalize($row[$nameColumn]);
            $email = Str::lower(trim($row['correo']));
            if ($name !== '' && $name !== 'NULL' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[$name] = $email;
            }
        }

        return $out;
    }

    private static function normalize(?string $name): string
    {
        return preg_replace('/\s+/', ' ', Str::upper(Str::ascii(trim((string) $name))));
    }
}
