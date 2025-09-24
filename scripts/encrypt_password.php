<?php
// scripts/encrypt_password.php
declare(strict_types=1);

/**
 * Genera valores para pegar en <password> del XML en dos modos:
 *
 * 1) Modo Sodium (recomendado):
 *    - alg="sodium_secretbox"
 *    - Requiere SODIUM_KEY (Base64 de 32 bytes) en .env o getenv()
 *    - Imprime: nonce (Base64) + cipher (Base64)
 *
 * 2) Modo AES-256-GCM (OpenSSL):
 *    - alg="aes-256-gcm"
 *    - Requiere CONFIG_KEY_BASE64 (Base64 de 32 bytes) en .env o getenv()
 *    - Imprime: iv (Base64), tag (Base64), cipher (Base64)
 */

function loadEnv(string $root): array {
    $env = [];
    $file = $root . DIRECTORY_SEPARATOR . '.env';
    if (!is_readable($file)) return $env;
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $k = trim(substr($line, 0, $pos));
        $v = trim(substr($line, $pos + 1));
        if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
            $v = substr($v, 1, -1);
        }
        if ($k !== '') $env[$k] = $v;
    }
    return $env;
}

function getB64Key(string $root, string $envName): ?string {
    $env = loadEnv($root);
    $b64 = $env[$envName] ?? getenv($envName) ?: '';
    $b64 = trim((string)$b64);
    if ($b64 === '') return null;
    $key = base64_decode($b64, true);
    if ($key === false || strlen($key) !== 32) return null;
    return $b64; // devolver en base64 para impresión y en bin para uso
}

$root = dirname(__DIR__);

// Elegir modo
fwrite(STDOUT, "Modo (1=sodium_secretbox, 2=aes-256-gcm) [1]: ");
$mode = trim(fgets(STDIN));
if ($mode === '') $mode = '1';

fwrite(STDOUT, "Password en claro a cifrar: ");
$plain = trim(fgets(STDIN));
if ($plain === '') {
    fwrite(STDERR, "Error: password vacío.\n");
    exit(1);
}

if ($mode === '1') {
    if (!extension_loaded('sodium')) {
        fwrite(STDERR, "Error: extensión libsodium no disponible.\n");
        exit(1);
    }
    $b64 = getB64Key($root, 'SODIUM_KEY');
    if ($b64 === null) {
        fwrite(STDERR, "Error: SODIUM_KEY ausente/ inválida (.env o getenv). Debe ser Base64 de 32 bytes.\n");
        exit(1);
    }
    $key = base64_decode($b64, true);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($plain, $nonce, $key);

    echo PHP_EOL . "=== Pega esto en tu XML ===" . PHP_EOL;
    echo 'alg="sodium_secretbox" nonce="' . base64_encode($nonce) . '"' . PHP_EOL;
    echo base64_encode($cipher) . PHP_EOL;

} elseif ($mode === '2') {
    if (!extension_loaded('openssl')) {
        fwrite(STDERR, "Error: extensión OpenSSL no disponible.\n");
        exit(1);
    }
    $b64 = getB64Key($root, 'CONFIG_KEY_BASE64');
    if ($b64 === null) {
        fwrite(STDERR, "Error: CONFIG_KEY_BASE64 ausente/ inválida (.env o getenv). Debe ser Base64 de 32 bytes.\n");
        exit(1);
    }
    $key = base64_decode($b64, true);
    $cipher = 'aes-256-gcm';
    $ivLen = openssl_cipher_iv_length($cipher);
    if (!$ivLen) {
        fwrite(STDERR, "Error: no se pudo obtener IV length para $cipher.\n");
        exit(1);
    }
    $iv = random_bytes($ivLen);
    $tag = '';
    $ct  = openssl_encrypt($plain, $cipher, $key, OPENSSL_RAW_DATA, $iv, $tag, '');
    if ($ct === false || $tag === '') {
        fwrite(STDERR, "Error: fallo cifrado AES-256-GCM.\n");
        exit(1);
    }

    echo PHP_EOL . "=== Pega esto en tu XML ===" . PHP_EOL;
    echo 'alg="aes-256-gcm" iv="' . base64_encode($iv) . '" tag="' . base64_encode($tag) . '"' . PHP_EOL;
    echo base64_encode($ct) . PHP_EOL;

} else {
    fwrite(STDERR, "Modo no reconocido.\n");
    exit(1);
}
