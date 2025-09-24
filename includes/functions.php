<?php
declare(strict_types=1);

// Mensajes UI
function showMessage(string $message, string $type): void {
    $class = match ($type) {
        'success' => 'bg-green-100 border-green-400 text-green-700',
        'error'   => 'bg-red-100 border-red-400 text-red-700',
        default   => 'bg-blue-100 border-blue-400 text-blue-700',
    };
    echo "<div class='border-l-4 $class p-4 mb-4' role='alert'><p>" .
         htmlspecialchars($message) . "</p></div>";
}

// Password
function hashPassword(string $password): string {
    return password_hash($password, PASSWORD_BCRYPT);
}
function verifyPassword(string $password, string $hash): bool {
    return password_verify($password, $hash);
}

// Auditoría
function logEvent(int $user_id, string $event_type, string $details): void {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO event_log (user_id, event_type, details) VALUES (?, ?, ?)");
    $stmt->bind_param("iss", $user_id, $event_type, $details);
    $stmt->execute();
    $stmt->close();
}

// Roles
function getRoleId(string $role_name): ?int {
    global $conn;
    $stmt = $conn->prepare("SELECT id FROM roles WHERE role_name = ?");
    $stmt->bind_param("s", $role_name);
    $stmt->execute();
    $res = $stmt->get_result();
    $id = ($row = $res->fetch_assoc()) ? (int)$row['id'] : null;
    $stmt->close();
    return $id;
}
function assignRole(int $user_id, ?int $role_id): void {
    if ($role_id === null) return;
    global $conn;
    $stmt = $conn->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)");
    $stmt->bind_param("ii", $user_id, $role_id);
    $stmt->execute();
    $stmt->close();
}
function getUserRoles(int $user_id): array {
    global $conn;
    $roles = [];
    $sql = "SELECT r.role_name FROM user_roles ur
            JOIN roles r ON ur.role_id = r.id
            WHERE ur.user_id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) $roles[] = $row['role_name'];
    $stmt->close();
    return $roles;
}
function updateUserRole(int $user_id, int $role_id): void {
    global $conn;
    $stmt = $conn->prepare("UPDATE user_roles SET role_id = ? WHERE user_id = ?");
    $stmt->bind_param("ii", $role_id, $user_id);
    $stmt->execute();
    $stmt->close();
}

// Archivos adjuntos
function handleFileUploads(int $ticket_id, array $files): array {
    global $conn;
    $uploads_dir = dirname(__DIR__) . '/uploads';
    if (!is_dir($uploads_dir)) { mkdir($uploads_dir, 0777, true); }

    $uploaded_paths = [];
    $names = $files['name'] ?? [];
    $tmp   = $files['tmp_name'] ?? [];
    $errs  = $files['error'] ?? [];

    foreach ($tmp as $i => $tmp_name) {
        if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $file_name = uniqid('file_', true) . '_' . basename((string)$names[$i]);
            $target    = $uploads_dir . '/' . $file_name;

            if (is_uploaded_file($tmp_name) && move_uploaded_file($tmp_name, $target)) {
                $file_path = 'uploads/' . $file_name;
                $stmt = $conn->prepare("INSERT INTO documents (ticket_id, file_path, file_name) VALUES (?, ?, ?)");
                $stmt->bind_param("iss", $ticket_id, $file_path, $file_name);
                $stmt->execute();
                $stmt->close();
                $uploaded_paths[] = $file_path;
            }
        }
    }
    return $uploaded_paths;
}

// ... (tus funciones actuales)

/** Registra cambio de estado en el historial */
function addStatusHistory(int $ticket_id, ?string $old_status, string $new_status, int $user_id): void {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO ticket_status_history (ticket_id, old_status, new_status, changed_by) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("issi", $ticket_id, $old_status, $new_status, $user_id);
    $stmt->execute();
    $stmt->close();
}

/** Agrega un comentario de seguimiento */
function addTicketComment(int $ticket_id, int $user_id, string $comment): void {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO ticket_comments (ticket_id, user_id, comment) VALUES (?, ?, ?)");
    $stmt->bind_param("iis", $ticket_id, $user_id, $comment);
    $stmt->execute();
    $stmt->close();
}

/** Obtiene el estado actual de un ticket */
function getTicketStatus(int $ticket_id): ?string {
    global $conn;
    $stmt = $conn->prepare("SELECT status FROM tickets WHERE id = ?");
    $stmt->bind_param("i", $ticket_id);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $res['status'] ?? null;
}

/** KPIs rápidos por rango (abiertos/creados) */
function kpiTicketsCreatedCount(string $dateFrom, string $dateTo, ?string $status = null): int {
    global $conn;
    if ($status) {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM tickets WHERE created_at BETWEEN ? AND ? AND status = ?");
        $stmt->bind_param("sss", $dateFrom, $dateTo, $status);
    } else {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM tickets WHERE created_at BETWEEN ? AND ?");
        $stmt->bind_param("ss", $dateFrom, $dateTo);
    }
    $stmt->execute();
    $c = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $c;
}

/** Conteos agrupados por día/semana/mes/año */
function aggregateTickets(string $granularity, string $dateFrom, string $dateTo): array {
    global $conn;
    switch ($granularity) {
        case 'day':
            $groupExpr = "DATE(created_at)";
            break;
        case 'week':
            // YEARWEEK: año+semana
            $groupExpr = "YEARWEEK(created_at, 3)";
            break;
        case 'month':
            $groupExpr = "DATE_FORMAT(created_at, '%Y-%m')";
            break;
        case 'year':
        default:
            $groupExpr = "YEAR(created_at)";
            break;
    }
    $sql = "SELECT $groupExpr AS bucket, COUNT(*) AS total FROM tickets
            WHERE created_at BETWEEN ? AND ?
            GROUP BY bucket ORDER BY bucket";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $dateFrom, $dateTo);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Tickets por técnico asignado */
function ticketsByAssignee(string $dateFrom, string $dateTo): array {
    global $conn;
    $sql = "SELECT COALESCE(u.username,'(sin asignar)') AS assignee, COUNT(*) total
            FROM tickets t
            LEFT JOIN users u ON t.assigned_to = u.id
            WHERE t.created_at BETWEEN ? AND ?
            GROUP BY t.assigned_to ORDER BY total DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $dateFrom, $dateTo);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
