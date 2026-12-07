<?php

namespace App\Console\Commands;

use App\Mail\UserInvitationMail;
use App\Models\Company;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use App\Support\PortalModules;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Alta masiva de usuarios desde el CSV que manda el cliente (dic 2026). Cada uno queda igual que
 * en el alta de Usuarios: "invitado", con su correo para crear la contraseña (vence en 3 días).
 *
 * Columnas del CSV:
 *   Nombre completo, Correo de la empresa
 *   Empresa    una del grupo (por defecto, el de VIDENCI); vacía = todo el grupo. Se busca por su
 *              nombre o por su nombre en Procesos (SAVSA → VIDENCI); si no, por parecido, y solo si
 *              coincide con una sola. --alias="Migar=MIGAR CAPITAL" fija la que no se encuentre.
 *   Qué hará   Consultar → Solo Vista, Capturar → Operativo. Los administradores se dan de alta a
 *              mano en Usuarios, porque ahí eligen sus avisos.
 *   Áreas      Cumplimiento Fiscal y/o Regulatorio; vacía o "Ambas" = las dos.
 *
 * No crea empresas, roles ni grupos, y no toca a quien ya tiene cuenta (se salta). Si alguna fila
 * trae un error, no guarda nada. Las invitaciones salen por la cola, espaciadas (--por-minuto),
 * porque Microsoft 365 rechaza los correos si se mandan demasiados por minuto.
 */
class ImportUsers extends Command
{
    protected $signature = 'users:import
                            {archivo : Ruta del CSV (Nombre completo, Correo de la empresa, Empresa, Qué hará, Áreas)}
                            {--group= : Grupo de las empresas (por defecto, el de la empresa VIDENCI)}
                            {--alias=* : "Empresa en el CSV=Nombre de la empresa en la plataforma", para la que no se encuentre sola. Se puede repetir}
                            {--por-minuto=20 : Invitaciones que salen por minuto (Microsoft 365 acepta unas 30)}
                            {--dry-run : Revisa el archivo y muestra qué haría, sin guardar ni enviar nada}';

    protected $description = 'Da de alta usuarios desde un CSV y les envía su invitación por la cola';

    /** Encabezado del CSV (en mayúsculas sin acentos, "empieza con") => campo. */
    private const COLUMNS = [
        'NOMBRE'   => 'name',
        'CORREO'   => 'email',
        'EMPRESA'  => 'company',
        'QUE HARA' => 'role',
        'AREA'     => 'areas',
    ];

    /** "Qué hará" ("empieza con") => slug del rol. */
    private const ROLES = [
        'CONSULTAR' => 'readonly',
        'CAPTURAR'  => 'operative',
    ];

    /** Errores que se muestran; si hay más, solo se cuentan. */
    private const MAX_ERRORS_SHOWN = 50;

    public function handle(): int
    {
        $dryRun    = (bool) $this->option('dry-run');
        $perMinute = (int) $this->option('por-minuto');
        $path      = (string) $this->argument('archivo');

        if ($perMinute < 1 || $perMinute > 30) {
            $this->error('--por-minuto va de 1 a 30.');

            return self::FAILURE;
        }

        if (! is_file($path)) {
            $this->error("No encontré el archivo {$path}.");

            return self::FAILURE;
        }

        $queueIsSync = config('queue.connections.' . config('queue.default') . '.driver') === 'sync';

        if ($queueIsSync && ! $dryRun) {
            $this->error('La cola está en "sync": las invitaciones saldrían todas de golpe. Revisa QUEUE_CONNECTION en el .env.');

            return self::FAILURE;
        }

        $group = $this->group();

        if (! $group) {
            $this->error('No encontré el grupo (se toma el de la empresa VIDENCI). Pásalo con --group=ID.');

            return self::FAILURE;
        }

        $rows = $this->readCsv($path);

        if ($rows === null) {
            return self::FAILURE;
        }

        $companies = $this->companies($group);
        $aliases   = $this->aliases($companies);

        if ($aliases === null) {
            return self::FAILURE;
        }

        $this->info(($dryRun ? '[Prueba] ' : '') . "Grupo {$group->name} (id {$group->id}) · " . count($rows) . ' filas en el archivo');
        // Desde la cola no hay página abierta: el enlace de "Activar cuenta" se arma con APP_URL.
        $this->line('El botón "Activar cuenta" de la invitación lleva a ' . config('app.url') . ': revisa que sea la dirección de la plataforma.');

        [$toCreate, $skipped, $errors, $matches] = $this->plan($rows, $group, $companies, $aliases);

        $this->report($toCreate, $skipped, $errors, $matches, $group);

        if ($errors !== []) {
            $this->error('No se guardó nada. Corrige el CSV (o usa --alias para una empresa) y vuelve a correrlo.');

            return self::FAILURE;
        }

        if ($dryRun) {
            if ($queueIsSync) {
                $this->warn('Ojo: la cola está en "sync". Sin --dry-run el comando no va a correr hasta que QUEUE_CONNECTION sea "database".');
            }

            $this->info('No se guardó nada. Sin --dry-run se crearían ' . $this->users(count($toCreate)) . " y sus invitaciones saldrían {$perMinute} por minuto (" . $this->minutes(count($toCreate), $perMinute) . ').');

            return self::SUCCESS;
        }

        if ($toCreate === []) {
            $this->info('No hay usuarios nuevos que crear.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Se crearán ' . $this->users(count($toCreate)) . ' y se les enviará su invitación. ¿Continuar?')) {
            $this->info('No se hizo nada.');

            return self::SUCCESS;
        }

        return $this->create($toCreate, $perMinute);
    }

    /**
     * Revisa cada fila: qué usuario se crearía, a quién se salta (ya tiene cuenta) y qué está mal.
     *
     * @param  array<int, array<string, string>>  $rows
     * @param  array<string, Company>  $aliases
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<string>, 3: array<string, array<string, mixed>>}
     */
    private function plan(array $rows, Group $group, Collection $companies, array $aliases): array
    {
        $roles    = Role::whereIn('slug', array_values(self::ROLES))->get()->keyBy('slug');
        $existing = User::query()->toBase()->pluck('email')->map(fn ($email) => Str::lower(trim($email)))->flip();

        $toCreate = [];
        $skipped  = [];
        $errors   = [];
        $matches  = []; // empresa del CSV (normalizada) => cómo se resolvió y en qué filas viene
        $seen     = []; // correo => fila

        foreach ($rows as $line => $row) {
            $name  = Str::squish($row['name']);
            $email = Str::lower($row['email']);

            if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->fails()) {
                $errors[] = "Fila {$line}: el correo «{$row['email']}» no es válido.";
                continue;
            }

            if (isset($seen[$email])) {
                $errors[] = "Fila {$line}: el correo {$email} ya viene en la fila {$seen[$email]}.";
                continue;
            }

            $seen[$email] = $line;

            if (isset($existing[$email])) {
                $skipped[] = "{$email} ({$name})";
                continue;
            }

            if ($name === '' || mb_strlen($name) > 255) {
                $errors[] = "Fila {$line}: falta el nombre (o pasa de 255 letras).";
                continue;
            }

            $slug = $this->roleSlug($row['role']);

            if (! $slug) {
                $errors[] = "Fila {$line}: «Qué hará» debe ser Consultar o Capturar (dice «{$row['role']}»). Los administradores se dan de alta en Usuarios.";
                continue;
            }

            if (! $roles->has($slug)) {
                $errors[] = "Fila {$line}: el rol «{$slug}» no existe en la plataforma.";
                continue;
            }

            $modules = $this->modules($row['areas']);

            if ($modules === null) {
                $errors[] = "Fila {$line}: «Áreas» debe ser Cumplimiento Fiscal, Cumplimiento Regulatorio o las dos (dice «{$row['areas']}»).";
                continue;
            }

            $company = null;

            if ($row['company'] !== '') {
                $key = $this->key($row['company']);
                $matches[$key] ??= ['csv' => Str::squish($row['company'])] + $this->findCompany($key, $companies, $aliases);
                $matches[$key]['lines'][] = $line;
                $company = $matches[$key]['company'];

                if (! $company) {
                    continue; // El error se da una sola vez por empresa, en report().
                }
            }

            $selection = PortalModules::fromSelection($modules);

            $toCreate[] = [
                'attributes' => [
                    'name'           => $name,
                    'email'          => $email,
                    'role_id'        => $roles[$slug]->id,
                    'company_id'     => $company?->id,
                    'group_id'       => $company->group_id ?? $group->id,
                    'scope_level'    => $company ? 'company' : 'group',
                    'module_access'  => $selection['module_access'],
                    'portal_modules' => $selection['portal_modules'],
                ],
                // Solo para el resumen.
                'role'    => $roles[$slug]->name,
                'modules' => implode(' + ', array_map(fn ($m) => PortalModules::LABELS[$m], $modules)),
            ];
        }

        foreach ($matches as $match) {
            if (! $match['company']) {
                $where = count($match['lines']) === 1
                    ? "fila {$match['lines'][0]}"
                    : count($match['lines']) . " filas, desde la {$match['lines'][0]}";
                $errors[] = "Empresa «{$match['csv']}» ({$where}): {$match['note']}.";
            }
        }

        return [$toCreate, $skipped, $errors, $matches];
    }

    /**
     * @param  list<array<string, mixed>>  $toCreate
     * @param  list<string>  $skipped
     * @param  list<string>  $errors
     * @param  array<string, array<string, mixed>>  $matches
     */
    private function report(array $toCreate, array $skipped, array $errors, array $matches, Group $group): void
    {
        $this->newLine();
        $this->line('Empresas:');
        $companyRows = collect($matches)->sortBy('csv')->map(fn ($m) => [
            $m['csv'],
            $m['company']->name ?? '—',
            $m['company'] ? $m['note'] : 'ERROR',
            count($m['lines']),
        ])->values()->all();

        $withoutCompany = collect($toCreate)->whereNull('attributes.company_id')->count();

        if ($withoutCompany > 0) {
            $companyRows[] = ['(vacía)', "Todo el grupo {$group->name}", '', $withoutCompany];
        }

        $this->table(['En el CSV', 'En la plataforma', 'Cómo se encontró', 'Usuarios nuevos'], $companyRows);

        if ($toCreate !== []) {
            $this->line('Usuarios nuevos: ' . count($toCreate));
            $this->table(
                ['Rol', 'Módulos', 'Usuarios'],
                collect($toCreate)->countBy(fn ($u) => $u['role'] . '|' . $u['modules'])
                    ->map(fn ($count, $key) => [...explode('|', $key), $count])->values()->all()
            );
        }

        if ($skipped !== []) {
            $this->warn('Ya tienen cuenta (se saltan, no se les cambia nada): ' . count($skipped));
            foreach ($skipped as $line) {
                $this->line("  {$line}");
            }
        }

        if ($errors !== []) {
            $this->error('Errores: ' . count($errors));
            foreach (array_slice($errors, 0, self::MAX_ERRORS_SHOWN) as $line) {
                $this->line("  {$line}");
            }
            if (count($errors) > self::MAX_ERRORS_SHOWN) {
                $this->line('  … y ' . (count($errors) - self::MAX_ERRORS_SHOWN) . ' más.');
            }
        }
    }

    /**
     * Crea cada usuario con su invitación en una transacción: si algo falla, los ya creados se
     * quedan y volver a correr el comando los salta. Las invitaciones se espacian con un retraso
     * en la cola para no pasar el límite de Microsoft 365.
     *
     * @param  list<array<string, mixed>>  $toCreate
     */
    private function create(array $toCreate, int $perMinute): int
    {
        $secondsApart = 60 / $perMinute;
        $bar = $this->output->createProgressBar(count($toCreate));

        foreach ($toCreate as $i => $item) {
            try {
                DB::transaction(function () use ($item, $i, $secondsApart) {
                    // Igual que el alta de Usuarios (UserController::store).
                    $user = User::create($item['attributes'] + [
                        'password'          => null,
                        'status'            => 'invited',
                        'invite_token'      => Str::random(64),
                        'invite_expires_at' => now()->addDays(3),
                    ]);

                    Mail::to($user->email)->queue((new UserInvitationMail($user))->delay((int) round($i * $secondsApart)));
                });
            } catch (\Throwable $e) {
                $bar->clear();
                $this->error("Se detuvo en {$item['attributes']['email']}: {$e->getMessage()}");
                $this->line("Se crearon {$i} antes del error. Puedes volver a correrlo: los que ya se crearon se saltan.");

                return self::FAILURE;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info('Listo: se crearon ' . $this->users(count($toCreate)) . ". Las invitaciones salen por la cola, {$perMinute} por minuto (" . $this->minutes(count($toCreate), $perMinute) . '); la cola (VigiaQueueWorker) debe estar corriendo.');

        return self::SUCCESS;
    }

    private function users(int $count): string
    {
        return $count === 1 ? '1 usuario' : "{$count} usuarios";
    }

    private function minutes(int $count, int $perMinute): string
    {
        $minutes = (int) ceil($count / $perMinute);

        return $minutes === 1 ? 'menos de 1 minuto' : "unos {$minutes} minutos";
    }

    private function group(): ?Group
    {
        $groupId = $this->option('group') ?: Company::query()
            ->where('otras', false)
            ->whereRaw('UPPER(name) = ?', ['VIDENCI'])
            ->value('group_id');

        return $groupId ? Group::find($groupId) : null;
    }

    /** Empresas a las que se puede asignar a alguien: activas, sin las "otras" ni la carpeta confidencial DIRECCIÓN. */
    private function companies(Group $group): Collection
    {
        return Company::query()
            ->where('group_id', $group->id)
            ->where('otras', false)
            ->where('is_active', true)
            ->where('is_restricted', false)
            ->orderBy('name')
            ->get();
    }

    /**
     * Los --alias "Empresa en el CSV=Nombre en la plataforma", ya resueltos. null si alguno no
     * apunta a exactamente una empresa del grupo.
     *
     * @return array<string, Company>|null
     */
    private function aliases(Collection $companies): ?array
    {
        $aliases = [];

        foreach ((array) $this->option('alias') as $alias) {
            [$from, $to] = array_pad(explode('=', $alias, 2), 2, '');
            $targets = $companies->filter(fn (Company $c) => $this->key($c->name) === $this->key($to));

            if ($this->key($from) === '' || $targets->count() !== 1) {
                $this->error("El --alias «{$alias}» no apunta a una empresa del grupo. Escribe: \"Empresa en el CSV=Nombre completo de la empresa en la plataforma\".");
                $this->line('Empresas del grupo: ' . $companies->pluck('name')->implode(', '));

                return null;
            }

            $aliases[$this->key($from)] = $targets->first();
        }

        return $aliases;
    }

    /**
     * La empresa para un nombre del CSV: por --alias; si no, la que se llama igual (o así se ve en
     * Procesos); si no, la única cuyo nombre lo contiene como palabra completa.
     *
     * @param  array<string, Company>  $aliases
     * @return array{company: ?Company, note: string}
     */
    private function findCompany(string $key, Collection $companies, array $aliases): array
    {
        if (isset($aliases[$key])) {
            return ['company' => $aliases[$key], 'note' => 'por --alias'];
        }

        $exact = $companies->filter(fn (Company $c) => in_array($key, [$this->key($c->name), $this->key((string) $c->process_name)], true));

        if ($exact->count() === 1) {
            $company = $exact->first();

            return ['company' => $company, 'note' => $this->key($company->name) === $key ? 'igual' : 'por su nombre en Procesos'];
        }

        $candidates = $exact->isNotEmpty() ? $exact : $companies->filter(fn (Company $c) => $this->containsWords($c->name, $key) || $this->containsWords((string) $c->process_name, $key));

        if ($candidates->count() === 1) {
            return ['company' => $candidates->first(), 'note' => 'por parecido: revisa que sea la correcta'];
        }

        return ['company' => null, 'note' => $candidates->isEmpty()
            ? 'no hay una empresa así en el grupo (empresas: ' . $companies->pluck('name')->implode(', ') . ')'
            : 'coincide con varias (' . $candidates->pluck('name')->implode(', ') . '); elige una con --alias'];
    }

    private function containsWords(string $text, string $key): bool
    {
        return (bool) preg_match('/(?<![A-Z0-9])' . preg_quote($key, '/') . '(?![A-Z0-9])/', $this->key($text));
    }

    private function roleSlug(string $value): ?string
    {
        foreach (self::ROLES as $prefix => $slug) {
            if (str_starts_with($this->key($value), $prefix)) {
                return $slug;
            }
        }

        return null;
    }

    /** Módulos de "Áreas"; vacía o "Ambas" = Fiscal y Regulatorio. null si no se entiende. */
    private function modules(string $value): ?array
    {
        $value = $this->key($value);

        if ($value === '' || str_contains($value, 'AMBAS')) {
            return ['fiscal', 'regulatorio'];
        }

        $modules = array_keys(array_filter([
            'fiscal'      => str_contains($value, 'FISCAL'),
            'regulatorio' => str_contains($value, 'REGULATORIO'),
        ]));

        return $modules === [] ? null : $modules;
    }

    /**
     * Filas del CSV con las columnas de COLUMNS, por número de fila como en Excel (el encabezado es
     * la 1). Acepta coma o punto y coma, y el CSV de Excel en Windows-1252. null si no sirve.
     *
     * @return array<int, array<string, string>>|null
     */
    private function readCsv(string $path): ?array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path));

        if (trim($content) === '') {
            $this->error('El archivo está vacío.');

            return null;
        }

        // "CSV (delimitado por comas)" de Excel no es UTF-8: sin convertirlo, los acentos llegan rotos.
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($content, "\r\n");
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $fields = [];
        foreach (fgetcsv($stream, null, $delimiter, '"', '') ?: [] as $index => $header) {
            foreach (self::COLUMNS as $prefix => $field) {
                if (str_starts_with($this->key((string) $header), $prefix)) {
                    $fields[$field] ??= $index;
                    break;
                }
            }
        }

        if (count($fields) !== count(self::COLUMNS)) {
            fclose($stream);
            $this->error('Al CSV le faltan columnas. Debe traer: Nombre completo, Correo de la empresa, Empresa, Qué hará, Áreas.');

            return null;
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;
            $row = array_map(fn (int $index) => trim((string) ($values[$index] ?? '')), $fields);

            if (implode('', $row) !== '') {
                $rows[$line] = $row;
            }
        }
        fclose($stream);

        return $rows;
    }

    /** Para comparar textos: mayúsculas, sin acentos y sin espacios de más. */
    private function key(string $value): string
    {
        return Str::of($value)->ascii()->upper()->squish()->value();
    }
}
