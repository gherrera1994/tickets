<?php
declare(strict_types=1);

/**
 * Conector MySQLi (formato <database> + cifrado opcional).
 *
 * Soporta:
 *  - <password alg="sodium_secretbox" nonce="...">cipher_b64</password>
 *      - Clave: SODIUM_KEY (Base64 de 32 bytes) en .env o getenv()
 *  - <password alg="aes-256-gcm" iv="..." tag="...">cipher_b64</password>
 *      - Clave: CONFIG_KEY_BASE64 (Base64 de 32 bytes) en .env o getenv()
 *  - Password en claro (sin alg)
 *
 * Expone:
 *   db_connect(): mysqli               -> usa config/database.xml por defecto
 *   db_connect_from_xml($path): mysqli -> usa el XML indicado
 * Aliases: Conectar(), conexion(), dbConnect(), getConexion()
 */

// ========== Utilidades ==========

function _tickets_env_load(string $root): array {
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

function _tickets_env_get_b64_key(string $root, string $envName): ?string {
    $env = _tickets_env_load($root);
    $b64 = $env[$envName] ?? getenv($envName) ?: '';
    $b64 = trim((string)$b64);
    if ($b64 === '') return null;
    $key = base64_decode($b64, true);
    if ($key === false || strlen($key) !== 32) return null;
    return $key;
}

function _tickets_decrypt_sodium(string $cipherB64, string $nonceB64, string $keyBin): ?string {
    if (!extension_loaded('sodium')) return null;
    $ct = base64_decode(trim($cipherB64), true);
    $iv = base64_decode(trim($nonceB64), true);
    if ($ct === false || $iv === false) return null;
    if (strlen($iv) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $plain = sodium_crypto_secretbox_open($ct, $iv, $keyBin);
    return ($plain === false) ? null : $plain;
}

function _tickets_decrypt_aes_gcm(string $cipherB64, string $ivB64, string $tagB64, string $keyBin): ?string {
    if (!extension_loaded('openssl')) return null;
    $ct  = base64_decode(trim($cipherB64), true);
    $iv  = base64_decode(trim($ivB64), true);
    $tag = base64_decode(trim($tagB64), true);
    if ($ct === false || $iv === false || $tag === false) return null;
    $plain = openssl_decrypt($ct, 'aes-256-gcm', $keyBin, OPENSSL_RAW_DATA, $iv, $tag, '');
    return ($plain === false) ? null : $plain;
}

// ========== Núcleo ==========

if (!function_exists('db_connect_from_xml')) {
    /**
     * Conecta a MySQL leyendo el XML dado (formato <database>).
     * @throws RuntimeException
     */
    function db_connect_from_xml(string $xmlPath): mysqli
    {
        if (!is_readable($xmlPath)) {
            throw new RuntimeException("No se puede leer el archivo XML: $xmlPath");
        }
        libxml_use_internal_errors(true);
        $xml = simplexml_load_file($xmlPath);
        if ($xml === false) {
            throw new RuntimeException('XML inválido o no legible.');
        }
        if (!isset($xml->database)) {
            throw new RuntimeException('El XML no contiene el nodo <database> esperado.');
        }

        $dbNode  = $xml->database;
        $root    = dirname(__DIR__);
        $host    = trim((string)($dbNode->host    ?? 'localhost'));
        $port    = (int)trim((string)($dbNode->port ?? '3306')) ?: 3306;
        $user    = trim((string)($dbNode->user    ?? 'root'));
        $dbName  = trim((string)($dbNode->name    ?? ''));
        $charset = trim((string)($dbNode->charset ?? 'utf8mb4')) ?: 'utf8mb4';
        if ($dbName === '') {
            throw new RuntimeException('El nodo <name> (nombre de la base de datos) es obligatorio.');
        }

        // Password: claro | sodium_secretbox | aes-256-gcm
        $pass = '';
        if (isset($dbNode->password)) {
            $pwd     = $dbNode->password;
            $alg     = strtolower(trim((string)($pwd['alg'] ?? '')));
            $cipherB64 = (string)$pwd;

            if ($alg === 'sodium_secretbox') {
                $nonceB64 = (string)($pwd['nonce'] ?? '');
                if ($nonceB64 === '') {
                    throw new RuntimeException('Falta atributo nonce en <password alg="sodium_secretbox">.');
                }
                $keyBin = _tickets_env_get_b64_key($root, 'SODIUM_KEY');
                if ($keyBin === null) {
                    throw new RuntimeException('SODIUM_KEY ausente/ inválida (.env o getenv) — Base64 de 32 bytes requerido.');
                }
                $plain = _tickets_decrypt_sodium($cipherB64, $nonceB64, $keyBin);
                if ($plain === null) {
                    throw new RuntimeException('No se pudo desencriptar password con sodium_secretbox.');
                }
                $pass = $plain;

            } elseif ($alg === 'aes-256-gcm') {
                $ivB64  = (string)($pwd['iv']  ?? '');
                $tagB64 = (string)($pwd['tag'] ?? '');
                if ($ivB64 === '' || $tagB64 === '') {
                    throw new RuntimeException('Faltan atributos iv / tag en <password alg="aes-256-gcm">.');
                }
                $keyBin = _tickets_env_get_b64_key($root, 'CONFIG_KEY_BASE64');
                if ($keyBin === null) {
                    throw new RuntimeException('CONFIG_KEY_BASE64 ausente/ inválida (.env o getenv) — Base64 de 32 bytes requerido.');
                }
                $plain = _tickets_decrypt_aes_gcm($cipherB64, $ivB64, $tagB64, $keyBin);
                if ($plain === null) {
                    throw new RuntimeException('No se pudo desencriptar password con aes-256-gcm.');
                }
                $pass = $plain;

            } else {
                // Texto plano
                $pass = (string)$pwd;
            }
        }

        // Conexión
        mysqli_report(MYSQLI_REPORT_OFF); // manejamos errores manualmente
        $mysqli = @new mysqli($host, $user, $pass, $dbName, $port);
        if ($mysqli->connect_errno) {
            throw new RuntimeException("Conexión fallida ({$mysqli->connect_errno}): {$mysqli->connect_error}");
        }
        if (!$mysqli->set_charset($charset)) {
            $err = $mysqli->error;
            $mysqli->close();
            throw new RuntimeException("No se pudo establecer el charset '$charset': $err");
        }
        return $mysqli;
    }
}

if (!function_exists('db_connect')) {
    /**
     * Conecta usando projectRoot/config/database.xml
     */
    function db_connect(): mysqli
    {
        $root = dirname(__DIR__);
        $xml  = $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.xml';
        return db_connect_from_xml($xml);
    }
}

// Aliases
if (!function_exists('Conectar'))    { function Conectar(): mysqli    { return db_connect(); } }
if (!function_exists('conexion'))    { function conexion(): mysqli    { return db_connect(); } }
if (!function_exists('dbConnect'))   { function dbConnect(): mysqli   { return db_connect(); } }
if (!function_exists('getConexion')) { function getConexion(): mysqli { return db_connect(); } }
