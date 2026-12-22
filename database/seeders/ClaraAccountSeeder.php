<?php

namespace Database\Seeders;

use App\Models\ClaraAccount;
use App\Models\Company;
use App\Services\Clara\ClaraCredentialImporter;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * Cuentas de Tarjeta Clara: una por cada carpeta de credenciales que entregó Clara.
 *
 *   php artisan db:seed --class=ClaraAccountSeeder
 *
 * - Las empresas se buscan por NOMBRE (no por id: los ids cambian entre local y producción). El id
 *   en el comentario es el de la base local del 26-nov-2026, solo de referencia. La relación la
 *   validaron los administradores en la hoja "Empresas y cuentas de Tarjeta Clara" (27-nov-2026).
 * - Antes llama a ClaraCompanySeeder, que da de alta las empresas que faltaban.
 * - Si una empresa no se encuentra, esa cuenta se omite con aviso.
 * - Las keys NO se escriben aquí (este archivo va a git): si CLARA_CREDENTIALS_PATH apunta a la
 *   carpeta "APIs, Certs and Keys", se leen de ahí con ClaraCredentialImporter. Sin esa variable
 *   solo se crean las cuentas, sin credenciales.
 * - Se puede correr las veces que sea: actualiza en lugar de duplicar.
 */
class ClaraAccountSeeder extends Seeder
{
    /**
     * Carpeta de credenciales (minúsculas con guion bajo, sin espacios ni acentos) => [razón social en Clara,
     * empresa del sistema (companies.name)]. Cada carpeta debe traer api2026_credentials.json;
     * public_key.crt, private_key.key y ca_public_key.pem son solo respaldo (el JSON ya los trae).
     */
    private const ACCOUNTS = [
        'asesorias_daval'                     => ['Asesorías DAVAL', 'ASESORÍAS DAVAL'],                              // id 7
        'combustibles_termogas'               => ['Combustibles Termogas', 'COMBUSTIBLES TG'],                       // id 15
        'distribuidora_gvr'                   => ['Distribuidora GVR', 'DISTRIBUIDORA GVR'],                         // nueva (ClaraCompanySeeder)
        'gasolinera_ebano'                    => ['Gasolinera Ébano', 'GASOLINERA ÉBANO'],                           // nueva (ClaraCompanySeeder)
        'ibpme'                               => ['IBPME', 'BIOMEX'],                                                // id 2 — IBPME es razón social de BIOMEX (Anexos 8)
        'inmobiliaria_jovimi'                 => ['Inmobiliaria Jovimi', 'JOVIMI'],                                  // nueva (ClaraCompanySeeder)
        'mercantil_distribuidora'             => ['Mercantil Distribuidora', 'MERCANTIL DISTRIBUIDORA'],             // id 8
        'propane'                             => ['Propane Services', 'PROPANE SERVICES'],                           // id 9
        'servicios_organizacionales_monclova' => ['Servicios Organizacionales Monclova', 'SOM'],                     // id 6
        'servicios_ramirez_tepatitlan'        => ['Servicios Ramírez Tepatitlán', 'GASOLINERA SERVICIOS RAMÍREZ'],   // nueva (ClaraCompanySeeder)
        'soluciones_para_el_transporte'       => ['Soluciones para el Transporte', 'SOLUCIONES TECNOLOGICAS PARA EL TRANSPORTE'], // id 26
        'somos_pacto'                         => ['Somos Pacto', 'PACTO'],                                           // id 24
        'super_servicio_54'                   => ['Super Servicio 54', 'GASOLINERA SUPER SERVICIOS'],                // nueva (ClaraCompanySeeder)
        'terminal_almacen_logistica'          => ['Terminal Almacén Logística', 'ALCOM'],                            // id 1
        'terrenos_vigia'                      => ['Terrenos Vigía', 'Terrenos Vigia'],                               // id 12
        'transportes_migar'                   => ['Transportes Migar', 'MIGAR CAPITAL'],                             // en producción no existe TRANSPORTES MIGAR (30-nov-2026)
        'veritas_energia'                     => ['Veritas Energía', 'VERITAS ENERGÍA (KIWI GAS)'],                  // id 14
        'videnci'                             => ['Videnci', 'VIDENCI'],                                             // id 18
    ];

    /**
     * Cómo aparece cada cuenta en la columna "Empresa" del Excel del portal de Clara. Solo se
     * ponen si la cuenta todavía no tiene equivalencias (las que se guardan al importar se respetan).
     */
    private const EXCEL_ALIASES = [
        'Mercantil Distribuidora' => ['MDI'],
        'IBPME'                   => ['IBPME'],
        'Propane Services'        => ['PROPANE'],
        'Videnci'                 => ['VIDENCI'],
        'Transportes Migar'       => ['MIGAR'],
    ];

    /**
     * Llamadas al mes para este sistema (mitad del acuerdo con Clara, dic 2026); las demás, 400.
     * Solo se ponen si la cuenta no tiene límite (uno cambiado a mano se respeta).
     */
    private const MONTHLY_LIMITS = [
        'Mercantil Distribuidora' => 2600,
        'Transportes Migar'       => 1000,
    ];

    public function run(ClaraCredentialImporter $importer): void
    {
        // Primero las empresas que faltaban (no toca las que ya existen).
        $this->call(ClaraCompanySeeder::class);

        $credentialsPath = config('services.clara.credentials_path');
        $credentialsPath = $credentialsPath ? rtrim($credentialsPath, '/\\') : null;

        if (! $credentialsPath) {
            $this->command->warn('CLARA_CREDENTIALS_PATH vacío: se crean las cuentas sin credenciales.');
        } elseif (! is_dir($credentialsPath)) {
            $this->command->error("No existe la carpeta de credenciales: $credentialsPath");
            return;
        }

        $created = $withCredentials = 0;

        foreach (self::ACCOUNTS as $folder => [$name, $companyName]) {
            // Sin el filtro de la carpeta confidencial: el seeder corre sin usuario, pero por si acaso.
            $company = $companyName
                ? Company::withoutGlobalScope('restricted')->where('name', $companyName)->first()
                : null;

            if (! $company) {
                $this->command->warn("· $folder: " . ($companyName
                    ? "no encontré la empresa \"$companyName\", se omite."
                    : 'falta dar de alta su empresa en companies, se omite.'));
                continue;
            }

            // La cuenta se identifica por su razón social en Clara: si aquí cambia su empresa, la
            // cuenta (con sus transacciones) se mueve en lugar de duplicarse.
            $account = ClaraAccount::firstOrNew(['name' => $name]);
            $account->fill(['company_id' => $company->id, 'is_active' => true]);
            if (empty($account->excel_aliases) && isset(self::EXCEL_ALIASES[$name])) {
                $account->excel_aliases = self::EXCEL_ALIASES[$name];
            }
            $account->monthly_call_limit ??= self::MONTHLY_LIMITS[$name] ?? 400;
            $account->save();
            $account->fill(['company_id' => $company->id, 'is_active' => true])->save();
            $created++;

            if (! $credentialsPath) {
                continue;
            }

            $jsonFile = $credentialsPath . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . 'api2026_credentials.json';
            if (! is_file($jsonFile)) {
                $this->command->warn("· $folder: no encontré api2026_credentials.json, queda sin credenciales.");
                continue;
            }

            try {
                $importer->import($account, json_decode(file_get_contents($jsonFile), true, flags: JSON_THROW_ON_ERROR));
                $withCredentials++;

                $expires = $account->credentials_expire_at;
                $note = match (true) {
                    $account->credentialsExpired()     => ' — ⚠ VENCIDAS desde ' . $expires->format('d/m/Y'),
                    $account->credentialsExpireSoon()  => ' — vencen el ' . $expires->format('d/m/Y'),
                    default                            => $expires ? ' — vigentes hasta ' . $expires->format('d/m/Y') : '',
                };
                $this->command->info("· $folder → {$company->name}: credenciales cargadas ({$account->project_name})$note");
            } catch (Throwable $e) {
                // Solo el mensaje: nunca se imprime el contenido del JSON.
                $this->command->error("· $folder: no se pudieron cargar las credenciales: {$e->getMessage()}");
            }
        }

        $this->command->info("Cuentas de Clara: $created creadas/actualizadas, $withCredentials con credenciales.");
    }
}
