<?php
require __DIR__ . '/../bootstrap.php';

try {
    $ok = $conn->query('SELECT 1 AS ok')->fetch_assoc();
    echo "DB OK = " . $ok['ok'];
} catch (Throwable $e) {
    http_response_code(500);
    echo "Error DB: " . $e->getMessage();
}
