<?php
declare(strict_types=1);

session_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require __DIR__ . '/src/db.php';

try {
    $conn = db_connect_from_xml(__DIR__ . '/config/database.xml');
} catch (RuntimeException $e) {
    if (!is_dir(__DIR__ . '/logs')) {
        @mkdir(__DIR__ . '/logs', 0777, true);
    }
    error_log('[DB ERROR] ' . $e->getMessage() . PHP_EOL, 3, __DIR__ . '/logs/app.log');
    http_response_code(500);
    die('Error interno, contacte al administrador.');
}

date_default_timezone_set('America/Guatemala');
