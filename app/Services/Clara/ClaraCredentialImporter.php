<?php

namespace App\Services\Clara;

use App\Models\ClaraAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Carga a una ClaraAccount el JSON de credenciales que da Clara al crear un proyecto de API.
 *
 * Clara entrega dos formatos y se aceptan los dos:
 *   - API2026: { projectName, permissions, credentials: { clientId, clientSecret, publicKey, privateKey, … } }
 *   - API2025: { project, clientId, clientSecret, publicKey, privateKey, expireAt, grants, … }
 *
 * El Client ID y el Secret (cifrado) van a la base; el certificado y la llave privada al disco
 * "private" (ClaraAccount::storageDirectory()). El vencimiento es el más próximo entre el
 * certificado y el expireAt del JSON. Lo usa ClaraAccountSeeder y, después, la pantalla de carga.
 */
class ClaraCredentialImporter
{
    public function import(ClaraAccount $account, array $json): ClaraAccount
    {
        $data = isset($json['credentials']) && is_array($json['credentials'])
            ? $json['credentials'] + $json
            : $json;

        $clientId = $data['clientId'] ?? null;
        $secret = $data['clientSecret'] ?? null;
        $certificate = $data['publicKey'] ?? null;
        $privateKey = $data['privateKey'] ?? null;

        if (! $clientId || ! $secret || ! $certificate || ! $privateKey) {
            throw new InvalidArgumentException('El JSON no trae clientId, clientSecret, publicKey y privateKey.');
        }

        $certInfo = openssl_x509_parse($certificate);
        if ($certInfo === false) {
            throw new InvalidArgumentException('El certificado (publicKey) del JSON no es válido.');
        }
        if (! openssl_x509_check_private_key($certificate, $privateKey)) {
            throw new InvalidArgumentException('La llave privada no corresponde al certificado.');
        }

        $expiresAt = collect([
            isset($certInfo['validTo_time_t']) ? CarbonImmutable::createFromTimestamp($certInfo['validTo_time_t']) : null,
            isset($data['expireAt']) ? CarbonImmutable::parse($data['expireAt']) : null,
        ])->filter()->min();

        $account->fill([
            'project_name'          => $json['projectName'] ?? $json['project'] ?? null,
            'client_id'             => $clientId,
            'client_secret'         => $secret,
            'credentials_expire_at' => $expiresAt,
        ])->save();

        // Archivos de la cuenta (ya con id): visibilidad "private" = solo lectura del dueño.
        $disk = Storage::disk(ClaraAccount::DISK);
        $dir = $account->storageDirectory();
        $disk->put("$dir/public_key.crt", $this->normalizePem($certificate), 'private');
        $disk->put("$dir/private_key.key", $this->normalizePem($privateKey), 'private');

        return $account;
    }

    /** El JSON trae los PEM con "\n" literales en algunos casos; se dejan con saltos reales. */
    private function normalizePem(string $pem): string
    {
        return trim(str_replace('\n', "\n", $pem)) . "\n";
    }
}
