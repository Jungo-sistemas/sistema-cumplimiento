<?php
/**
 * Prueba de conexión a la API de Clara para TODAS las carpetas de credenciales.
 *
 * Colócalo en la carpeta "APIs, Certs and Keys" (la que contiene una subcarpeta por empresa,
 * cada una con api2026_credentials.json, public_key.crt, private_key.key y ca_public_key.pem).
 *
 * Uso (en Git Bash o CMD, dentro de esa carpeta):
 *   php clara_check.php                      → prueba cada carpeta con su propia key (2 llamadas por empresa)
 *   php clara_check.php "Asesorias DAVAL"    → prueba solo esa carpeta
 *   php clara_check.php "Asesorias DAVAL" RFC_DE_OTRA_EMPRESA
 *                                             → usa la key de DAVAL para pedir datos de otra empresa
 *                                               (sirve para saber si es una sola cuenta multi-entidad)
 *
 * No imprime secrets: de cada token solo muestra los primeros caracteres.
 * NO subir este archivo ni las carpetas de credenciales a ningún repositorio.
 */

const BASE_URL = 'https://public-api.mx.clara.com';

$root   = __DIR__;
$only   = $argv[1] ?? null;
$rfcArg = $argv[2] ?? null;

echo 'PHP ' . PHP_VERSION . ' · cURL con ' . curl_version()['ssl_version'] . "\n\n";

$folders = array_values(array_filter(
    scandir($root),
    fn ($f) => $f !== '.' && $f !== '..' && is_dir("$root/$f") && is_file("$root/$f/api2026_credentials.json")
));

if ($only !== null) {
    $folders = array_values(array_filter($folders, fn ($f) => mb_strtolower($f) === mb_strtolower($only)));
    if ($folders === []) {
        exit("No encontré la carpeta \"$only\" con api2026_credentials.json.\n");
    }
}

if ($folders === []) {
    exit("No encontré subcarpetas con api2026_credentials.json junto a este script.\n");
}

$results = [];

foreach ($folders as $folder) {
    echo str_repeat('─', 70) . "\n$folder\n";
    $results[] = checkFolder("$root/$folder", $folder, $rfcArg);
}

echo "\n" . str_repeat('═', 70) . "\nRESUMEN\n";
printf("%-36s %-7s %-6s %-12s %s\n", 'Carpeta', 'Token', 'HTTP', 'Transacc.', 'Llamadas restantes');
foreach ($results as $r) {
    printf("%-36s %-7s %-6s %-12s %s\n",
        mb_strimwidth($r['folder'], 0, 35, '…'),
        $r['token'] ? 'OK' : 'FALLA',
        $r['http'] ?? '-',
        $r['total'] ?? '-',
        $r['remaining'] ?? '-'
    );
}

// ─────────────────────────────────────────────────────────────────────────────

function checkFolder(string $dir, string $folder, ?string $rfc): array
{
    $result = ['folder' => $folder, 'token' => false, 'http' => null, 'total' => null, 'remaining' => null];

    foreach (['public_key.crt', 'private_key.key'] as $file) {
        if (! is_file("$dir/$file")) {
            echo "  ✗ Falta $file\n";
            return $result;
        }
    }

    $json = json_decode(file_get_contents("$dir/api2026_credentials.json"), true);
    if (! is_array($json)) {
        echo "  ✗ api2026_credentials.json no es un JSON válido\n";
        return $result;
    }

    // El nombre exacto de los campos puede variar: se buscan por patrón en todo el JSON.
    $clientId   = findValue($json, '/^client[_-]?id$/i');
    $secret     = findValue($json, '/^client[_-]?secret$/i');
    $passphrase = findValue($json, '/pass(phrase|word)/i');
    $taxId      = findValue($json, '/(rfc|tax[_-]?id(entifier)?)/i');

    echo '  Campos del JSON: ' . implode(', ', listKeys($json)) . "\n";

    if (! $clientId || ! $secret) {
        echo "  ✗ No encontré client id / client secret en el JSON (revisa los campos de arriba)\n";
        return $result;
    }
    if ($taxId) {
        echo "  RFC en el JSON: $taxId\n";
    }

    $tls = [
        CURLOPT_SSLCERT => "$dir/public_key.crt",
        CURLOPT_SSLKEY  => "$dir/private_key.key",
    ];
    if ($passphrase) {
        $tls[CURLOPT_SSLKEYPASSWD] = $passphrase;
    }
    $ca = is_file("$dir/ca_public_key.pem") ? "$dir/ca_public_key.pem" : null;

    // 1) Token. Primero valida el servidor con el CA de Clara; si no aplica, con los CA del sistema.
    $tokenOpts = [
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
        CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode("$clientId:$secret")],
    ];

    $useCa = $ca !== null;
    $res = request(BASE_URL . '/oauth/token', $tokenOpts, $tls, $useCa ? $ca : null);
    if (in_array($res['errno'], [60, 77], true) && $useCa) {
        echo "  · ca_public_key.pem no valida el servidor; reintento con los CA del sistema\n";
        $useCa = false;
        $res = request(BASE_URL . '/oauth/token', $tokenOpts, $tls, null);
    }
    if ($res['errno']) {
        echo "  ✗ Error de conexión ({$res['errno']}): {$res['error']}\n";
        if (in_array($res['errno'], [60, 77], true)) {
            echo "    PHP no tiene lista de CA: en php.ini configura curl.cainfo (ver instrucciones)\n";
        }
        return $result;
    }

    $token = json_decode($res['body'], true)['access_token'] ?? null;
    echo "  Token → HTTP {$res['code']}" . ($token ? ' · ' . substr($token, 0, 12) . '…' : '') . "\n";
    if (! $token) {
        echo '  Respuesta: ' . mb_strimwidth($res['body'], 0, 300, '…') . "\n";
        return $result;
    }
    $result['token'] = true;

    // 2) Una transacción (opcionalmente de otra empresa por RFC).
    $headers = ["Authorization: Bearer $token"];
    if ($rfc) {
        $headers[] = "X-Tax-Identifier: $rfc";
    }
    $res = request(BASE_URL . '/api/v3/transactions?size=1', [CURLOPT_HTTPHEADER => $headers], $tls, $useCa ? $ca : null);
    $result['http'] = $res['code'];

    echo '  Transacciones' . ($rfc ? " (RFC $rfc)" : '') . " → HTTP {$res['code']}\n";

    if (preg_match('/^x-ratelimit-remaining:\s*(.+)$/mi', $res['headers'], $m)) {
        $result['remaining'] = trim($m[1]);
    }

    $data = json_decode($res['body'], true);
    if (isset($data['content'])) {
        $result['total'] = $data['totalElements'] ?? '?';
        echo "  Total visibles: {$result['total']}\n";
        if ($t = $data['content'][0] ?? null) {
            echo '  Ejemplo: ' . ($t['merchant']['name'] ?? '?') . ' | '
                . ($t['amountValue']['value'] ?? '?') . ' ' . ($t['amountValue']['currency'] ?? '') . ' | '
                . ($t['user']['email'] ?? '?') . "\n";

            // DUMP=1 php clara_check.php "Carpeta" → muestra la transacción completa tal como la regresa Clara.
            if (getenv('DUMP')) {
                echo "  Transacción completa:\n"
                    . json_encode($t, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
        }
    } else {
        echo '  Respuesta: ' . mb_strimwidth((string) $res['body'], 0, 300, '…') . "\n";
    }

    return $result;
}

function request(string $url, array $opts, array $tls, ?string $ca): array
{
    $ch = curl_init($url);
    if ($ca) {
        $tls[CURLOPT_CAINFO] = $ca;
    }
    curl_setopt_array($ch, $opts + $tls + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 30,
    ]);

    $raw = curl_exec($ch);
    if ($raw === false) {
        return ['code' => 0, 'headers' => '', 'body' => '', 'errno' => curl_errno($ch), 'error' => curl_error($ch)];
    }

    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    return [
        'code'    => curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
        'headers' => substr($raw, 0, $hs),
        'body'    => substr($raw, $hs),
        'errno'   => 0,
        'error'   => '',
    ];
}

/** Primer valor escalar cuya llave coincida con el patrón, buscando en todo el JSON. */
function findValue(array $data, string $pattern): ?string
{
    foreach ($data as $key => $value) {
        if (is_string($key) && preg_match($pattern, $key) && is_scalar($value) && $value !== '') {
            return (string) $value;
        }
        if (is_array($value) && ($found = findValue($value, $pattern)) !== null) {
            return $found;
        }
    }

    return null;
}

/** Nombres de los campos del JSON (sin valores), para saber cómo viene sin exponer secretos. */
function listKeys(array $data, string $prefix = ''): array
{
    $keys = [];
    foreach ($data as $key => $value) {
        $name = $prefix . (is_int($key) ? "[$key]" : $key);
        if (is_array($value) && ! array_is_list($value)) {
            $keys = [...$keys, ...listKeys($value, "$name.")];
        } else {
            $keys[] = $name;
        }
    }

    return $keys;
}
