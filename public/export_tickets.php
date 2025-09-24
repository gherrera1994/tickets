<?php
declare(strict_types=1);
session_start();

require __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../includes/functions.php';

// Solo admin
if (!isset($_SESSION['roles']) || !in_array('admin', $_SESSION['roles'], true)) {
    http_response_code(403); die('Forbidden');
}

$from = $_GET['from'] ?? date('Y-m-01').' 00:00:00';
$to   = $_GET['to']   ?? date('Y-m-d').' 23:59:59';
$status   = $_GET['status']   ?? '';
$priority = $_GET['priority'] ?? '';

$sql = "SELECT t.id, t.subject, t.status, t.priority, u1.username AS author, u2.username AS assignee,
               t.created_at, t.updated_at, t.closed_at
        FROM tickets t
        JOIN users u1 ON t.user_id = u1.id
        LEFT JOIN users u2 ON t.assigned_to = u2.id
        WHERE t.created_at BETWEEN ? AND ?";
$params = [$from, $to];
$types  = "ss";

if ($status !== '')   { $sql .= " AND t.status = ?";   $params[] = $status;   $types .= "s"; }
if ($priority !== '') { $sql .= " AND t.priority = ?"; $params[] = $priority; $types .= "s"; }

$sql .= " ORDER BY t.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="tickets_export.csv"');

$out = fopen('php://output', 'w');
fputcsv($out, ['ID','Asunto','Estado','Prioridad','Autor','Asignado a','Creado','Actualizado','Cerrado']);

while ($row = $res->fetch_assoc()) {
    fputcsv($out, [
        $row['id'],
        $row['subject'],
        $row['status'],
        $row['priority'],
        $row['author'],
        $row['assignee'],
        $row['created_at'],
        $row['updated_at'],
        $row['closed_at']
    ]);
}
fclose($out);
exit;
