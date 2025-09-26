<?php

declare(strict_types=1);

if (!function_exists('esc')) {
    function esc($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

// Incluir funciones (la conexión $conn ya viene desde public/index.php → bootstrap.php)
require_once __DIR__ . '/../includes/functions.php';

// --- Gate de seguridad: solo admin ---
if (!isset($_SESSION['roles']) || !in_array('admin', $_SESSION['roles'], true)) {
    header("Location: index.php");
    exit();
}

$message = '';
$message_type = '';
$current_tab = $_GET['tab'] ?? 'tickets';

// ======================================================================
// AJAX: devolver documentos de un ticket para los modales (JSON)
// ======================================================================
if (isset($_GET['get_documents'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ticket_id = (int)$_GET['get_documents'];
    $docs = [];
    $stmt = $conn->prepare("SELECT id, ticket_id, file_path, file_name, created_at FROM documents WHERE ticket_id = ?");
    $stmt->bind_param("i", $ticket_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $docs[] = $r;
    }
    $stmt->close();
    echo json_encode($docs);
    exit;
}

// ======================================================================
// ACCIONES: USUARIOS
// ======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    $username = trim($_POST['new_username'] ?? '');
    $password = (string)($_POST['new_password'] ?? '');
    $role_name = (string)($_POST['new_role'] ?? 'usuario');

    if ($username === '' || $password === '') {
        $message = "Por favor, completa todos los campos.";
        $message_type = "error";
    } else {
        $hashed_password = hashPassword($password);
        $stmt = $conn->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
        $stmt->bind_param("ss", $username, $hashed_password);
        try {
            if ($stmt->execute()) {
                $user_id = (int)$stmt->insert_id;
                $role_id = getRoleId($role_name);
                assignRole($user_id, $role_id);
                logEvent((int)$_SESSION['user_id'], 'USER_CREATED', "New user {$username} created with role {$role_name}.");
                $message = "Usuario creado con éxito.";
                $message_type = "success";
            }
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() == 1062) {
                $message = "El nombre de usuario ya existe. Por favor, elige otro.";
                $message_type = "error";
            } else {
                $message = "Error al crear el usuario: " . $e->getMessage();
                $message_type = "error";
            }
        }
        $stmt->close();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_user'])) {
    $user_id  = (int)($_POST['user_id'] ?? 0);
    $username = trim($_POST['username'] ?? '');
    $role_name = (string)($_POST['role'] ?? 'usuario');
    $deleted_at = (isset($_POST['deleted_at']) && $_POST['deleted_at'] === 'on') ? date('Y-m-d H:i:s') : null;

    if ($user_id <= 0 || $username === '') {
        $message = "El nombre de usuario es obligatorio.";
        $message_type = "error";
    } else {
        $stmt_user = $conn->prepare("UPDATE users SET username = ?, deleted_at = ? WHERE id = ?");
        $stmt_user->bind_param("ssi", $username, $deleted_at, $user_id);
        $stmt_user->execute();
        $stmt_user->close();

        $role_id = getRoleId($role_name);
        updateUserRole($user_id, $role_id);

        logEvent((int)$_SESSION['user_id'], 'USER_UPDATED', "User ID {$user_id} updated. Role set to {$role_name}. Deleted: " . ($deleted_at ? 'Yes' : 'No') . ".");
        $message = "Usuario actualizado con éxito.";
        $message_type = "success";
    }
}

// Soft-delete opcional (si tienes botón dedicado)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $user_id = (int)($_POST['user_id'] ?? 0);
    if ($user_id > 0 && $user_id !== (int)$_SESSION['user_id']) {
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare("UPDATE users SET deleted_at = ? WHERE id = ?");
        $stmt->bind_param("si", $now, $user_id);
        $stmt->execute();
        $stmt->close();
        logEvent((int)$_SESSION['user_id'], 'USER_SOFT_DELETE', "User ID {$user_id} soft-deleted.");
        $message = "Usuario marcado como eliminado.";
        $message_type = "success";
    }
}

// ======================================================================
// ACCIONES: TICKETS
// ======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_ticket'])) {
    $subject = trim($_POST['subject'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $priority = (string)($_POST['priority'] ?? 'media');
    $user_id = (int)($_POST['ticket_user_id'] ?? 0);

    if ($subject === '' || $description === '' || $user_id <= 0) {
        $message = "El asunto, descripción y usuario son obligatorios.";
        $message_type = "error";
    } else {
        $stmt = $conn->prepare("INSERT INTO tickets (subject, description, priority, user_id, status, created_at) VALUES (?, ?, ?, ?, 'abierto', NOW())");
        $stmt->bind_param("sssi", $subject, $description, $priority, $user_id);
        if ($stmt->execute()) {
            $ticket_id = (int)$stmt->insert_id;
            $stmt->close();

            if (!empty($_FILES['documents']['name'][0] ?? '')) {
                handleFileUploads($ticket_id, $_FILES['documents']);
            }
            logEvent((int)$_SESSION['user_id'], 'TICKET_CREATED', "Ticket created with ID {$ticket_id} for user ID {$user_id}.");
            $message = "Ticket creado con éxito.";
            $message_type = "success";
        } else {
            $message = "Error al crear el ticket.";
            $message_type = "error";
            $stmt->close();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_ticket'])) {
    $ticket_id   = (int)($_POST['ticket_id'] ?? 0);
    $subject     = trim($_POST['subject'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status      = (string)($_POST['status'] ?? 'abierto');
    $priority    = (string)($_POST['priority'] ?? 'media');
    $assigned_to = ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null;

    if ($ticket_id <= 0 || $subject === '' || $description === '') {
        $message = "El asunto y la descripción son obligatorios.";
        $message_type = "error";
    } else {
        // Estado anterior ANTES del UPDATE
        $old = getTicketStatus($ticket_id);

        $stmt = $conn->prepare(
            "UPDATE tickets
             SET subject=?, description=?, status=?, priority=?, assigned_to=?, updated_at=NOW()
             WHERE id=?"
        );
        $stmt->bind_param("ssssii", $subject, $description, $status, $priority, $assigned_to, $ticket_id);

        if ($stmt->execute()) {
            $stmt->close();

            // Registrar historial + closed_at
            addStatusHistory($ticket_id, $old, $status, (int)$_SESSION['user_id']);
            if ($status === 'cerrado') {
                $conn->query("UPDATE tickets SET closed_at = NOW() WHERE id = " . (int)$ticket_id);
            } else {
                $conn->query("UPDATE tickets SET closed_at = NULL WHERE id = " . (int)$ticket_id);
            }

            if (!empty($_FILES['new_documents']['name'][0] ?? '')) {
                handleFileUploads($ticket_id, $_FILES['new_documents']);
            }

            logEvent((int)$_SESSION['user_id'], 'TICKET_UPDATED', "Ticket ID {$ticket_id} updated.");
            $message = "Ticket actualizado con éxito.";
            $message_type = "success";
        } else {
            $message = "Error al actualizar el ticket.";
            $message_type = "error";
            $stmt->close();
        }
    }
}

if (isset($_GET['delete_ticket_id'])) {
    $ticket_id = (int)$_GET['delete_ticket_id'];

    // Borrar archivos físicos
    $stmt_docs = $conn->prepare("SELECT file_path FROM documents WHERE ticket_id = ?");
    $stmt_docs->bind_param("i", $ticket_id);
    $stmt_docs->execute();
    $res_docs = $stmt_docs->get_result();
    while ($doc = $res_docs->fetch_assoc()) {
        @unlink(__DIR__ . '/../' . $doc['file_path']);
    }
    $stmt_docs->close();

    $stmt = $conn->prepare("DELETE FROM tickets WHERE id = ?");
    $stmt->bind_param("i", $ticket_id);
    if ($stmt->execute()) {
        logEvent((int)$_SESSION['user_id'], 'TICKET_DELETED', "Ticket ID {$ticket_id} deleted.");
        $message = "Ticket eliminado con éxito.";
        $message_type = "success";
    } else {
        $message = "Error al eliminar el ticket.";
        $message_type = "error";
    }
    $stmt->close();

    header("Location: index.php?tab=tickets");
    exit();
}

// ======================================================================
// ACCIONES: DOCUMENTOS
// ======================================================================
if (isset($_GET['delete_document_id'])) {
    $document_id = (int)$_GET['delete_document_id'];

    $stmt = $conn->prepare("SELECT file_path, ticket_id FROM documents WHERE id = ?");
    $stmt->bind_param("i", $document_id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($document = $res->fetch_assoc()) {
        @unlink(__DIR__ . '/../' . $document['file_path']);
        logEvent((int)$_SESSION['user_id'], 'DOCUMENT_DELETED', "Document ID {$document_id} deleted from ticket ID {$document['ticket_id']}.");
    }
    $stmt->close();

    $stmt = $conn->prepare("DELETE FROM documents WHERE id = ?");
    $stmt->bind_param("i", $document_id);
    if ($stmt->execute()) {
        $message = "Documento eliminado con éxito.";
        $message_type = "success";
    } else {
        $message = "Error al eliminar el documento.";
        $message_type = "error";
    }
    $stmt->close();

    header("Location: index.php?tab=documents");
    exit();
}

// ======================================================================
// DATOS para render
// ======================================================================

// Usuarios + roles
$users = [];
$res_users = $conn->query("SELECT id, username, deleted_at FROM users ORDER BY id ASC");
while ($u = $res_users->fetch_assoc()) {
    $u['roles'] = getUserRoles((int)$u['id']);
    $users[] = $u;
}

// Tickets + nombres
$tickets = [];
$stmt = $conn->prepare("
    SELECT t.*, u1.username AS user_name, u2.username AS assigned_name
    FROM tickets t
    JOIN users u1 ON t.user_id = u1.id
    LEFT JOIN users u2 ON t.assigned_to = u2.id
    ORDER BY t.created_at DESC
");
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) $tickets[] = $row;
$stmt->close();

// Conteo por estado
$status_counts = ['abierto' => 0, 'en progreso' => 0, 'cerrado' => 0, 'total' => count($tickets)];
foreach ($tickets as $t) {
    if (isset($status_counts[$t['status']])) $status_counts[$t['status']]++;
}

// Documentos
$documents = [];
$res_docs = $conn->query("
    SELECT d.*, t.subject, u.username
    FROM documents d
    JOIN tickets t ON d.ticket_id = t.id
    JOIN users  u ON t.user_id   = u.id
    ORDER BY d.created_at DESC
");
if ($res_docs) {
    while ($row = $res_docs->fetch_assoc()) $documents[] = $row;
}

// Log (últimos 20)
$event_logs = [];
$res_logs = $conn->query("
    SELECT el.*, u.username
    FROM event_log el
    JOIN users u ON el.user_id = u.id
    ORDER BY el.timestamp DESC
    LIMIT 20
");
if ($res_logs) {
    while ($row = $res_logs->fetch_assoc()) $event_logs[] = $row;
}

// Usuarios asignables (tecnico/admin)
$assignable_users = [];
$res_assign = $conn->query("
    SELECT DISTINCT u.id, u.username
    FROM users u
    JOIN user_roles ur ON u.id = ur.user_id
    JOIN roles r ON ur.role_id = r.id
    WHERE r.role_name IN ('tecnico','technician','admin')
    ORDER BY u.username ASC
");
while ($row = $res_assign->fetch_assoc()) $assignable_users[] = $row;

// ======================================================================
// KPIs / Estadísticas / Reportes
// ======================================================================
$todayStart = date('Y-m-d 00:00:00');
$todayEnd   = date('Y-m-d 23:59:59');
$weekStart  = date('Y-m-d 00:00:00', strtotime('monday this week'));
$weekEnd    = date('Y-m-d 23:59:59', strtotime('sunday this week'));
$monthStart = date('Y-m-01 00:00:00');
$monthEnd   = date('Y-m-t 23:59:59');
$yearStart  = date('Y-01-01 00:00:00');
$yearEnd    = date('Y-12-31 23:59:59');

$kpi = [
    'today' => [
        'total'   => kpiTicketsCreatedCount($todayStart, $todayEnd, null),
        'abierto' => kpiTicketsCreatedCount($todayStart, $todayEnd, 'abierto'),
        'progreso' => kpiTicketsCreatedCount($todayStart, $todayEnd, 'en progreso'),
        'cerrado' => kpiTicketsCreatedCount($todayStart, $todayEnd, 'cerrado'),
    ],
    'week' => [
        'total'   => kpiTicketsCreatedCount($weekStart, $weekEnd, null),
        'abierto' => kpiTicketsCreatedCount($weekStart, $weekEnd, 'abierto'),
        'progreso' => kpiTicketsCreatedCount($weekStart, $weekEnd, 'en progreso'),
        'cerrado' => kpiTicketsCreatedCount($weekStart, $weekEnd, 'cerrado'),
    ],
    'month' => [
        'total'   => kpiTicketsCreatedCount($monthStart, $monthEnd, null),
        'abierto' => kpiTicketsCreatedCount($monthStart, $monthEnd, 'abierto'),
        'progreso' => kpiTicketsCreatedCount($monthStart, $monthEnd, 'en progreso'),
        'cerrado' => kpiTicketsCreatedCount($monthStart, $monthEnd, 'cerrado'),
    ],
    'year' => [
        'total'   => kpiTicketsCreatedCount($yearStart, $yearEnd, null),
        'abierto' => kpiTicketsCreatedCount($yearStart, $yearEnd, 'abierto'),
        'progreso' => kpiTicketsCreatedCount($yearStart, $yearEnd, 'en progreso'),
        'cerrado' => kpiTicketsCreatedCount($yearStart, $yearEnd, 'cerrado'),
    ],
];

$stats_range_from = $_GET['from'] ?? $monthStart;
$stats_range_to   = $_GET['to']   ?? $monthEnd;
$agg_day   = aggregateTickets('day',   $stats_range_from, $stats_range_to);
$agg_week  = aggregateTickets('week',  $stats_range_from, $stats_range_to);
$agg_month = aggregateTickets('month', $stats_range_from, $stats_range_to);
$agg_year  = aggregateTickets('year',  $stats_range_from, $stats_range_to);
$by_assignee = ticketsByAssignee($stats_range_from, $stats_range_to);

// ======================================================================
// VISTA
// ======================================================================
?>
<div class="container mx-auto p-8 bg-white rounded-lg shadow-lg my-8">
    <h1 class="text-3xl font-bold text-center text-gray-800 mb-6">Panel de Administración</h1>
    <div class="flex justify-between items-center mb-6">
        <p class="text-lg text-gray-700">Bienvenido, <span class="font-semibold"><?= esc($_SESSION['username']) ?></span></p>
        <a href="?logout" class="btn-secondary">Cerrar Sesión</a>
    </div>

    <?php if ($message): ?>
        <?php showMessage($message, $message_type); ?>
    <?php endif; ?>

    <!-- Tabs -->
    <div class="flex border-b border-gray-200 mb-6">
        <a href="?tab=tickets" class="py-2 px-4 text-sm font-medium <?= $current_tab === 'tickets'   ? 'border-b-2 border-indigo-500 text-indigo-600' : 'text-gray-500 hover:text-gray-700' ?>">Gestión de Tickets</a>
        <a href="?tab=users" class="py-2 px-4 text-sm font-medium <?= $current_tab === 'users'     ? 'border-b-2 border-indigo-500 text-indigo-600' : 'text-gray-500 hover:text-gray-700' ?>">Gestión de Usuarios</a>
        <a href="?tab=documents" class="py-2 px-4 text-sm font-medium <?= $current_tab === 'documents' ? 'border-b-2 border-indigo-500 text-indigo-600' : 'text-gray-500 hover:text-gray-700' ?>">Gestión de Documentos</a>
        <a href="?tab=log" class="py-2 px-4 text-sm font-medium <?= $current_tab === 'log'       ? 'border-b-2 border-indigo-500 text-indigo-600' : 'text-gray-500 hover:text-gray-700' ?>">Registro de Eventos</a>
        <a href="?tab=stats" class="py-2 px-4 text-sm font-medium <?= $current_tab === 'stats'     ? 'border-b-2 border-indigo-500 text-indigo-600' : 'text-gray-500 hover:text-gray-700' ?>">Estadísticas</a>
        <a href="?tab=reports" class="py-2 px-4 text-sm font-medium <?= $current_tab === 'reports'   ? 'border-b-2 border-indigo-500 text-indigo-600' : 'text-gray-500 hover:text-gray-700' ?>">Reportes</a>
    </div>

    <?php if ($current_tab === 'tickets'): ?>
        <!-- RESUMEN -->
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Resumen de Tickets</h2>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-8">
            <div class="bg-blue-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-4xl font-bold text-blue-700"><?= (int)$status_counts['total'] ?></p>
                <p class="text-blue-500 font-semibold">Total de Tickets</p>
            </div>
            <div class="bg-yellow-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-4xl font-bold text-yellow-700"><?= (int)$status_counts['abierto'] ?></p>
                <p class="text-yellow-500 font-semibold">Abiertos</p>
            </div>
            <div class="bg-indigo-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-4xl font-bold text-indigo-700"><?= (int)$status_counts['en progreso'] ?></p>
                <p class="text-indigo-500 font-semibold">En Progreso</p>
            </div>
            <div class="bg-green-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-4xl font-bold text-green-700"><?= (int)$status_counts['cerrado'] ?></p>
                <p class="text-green-500 font-semibold">Cerrados</p>
            </div>
        </div>

        <div class="flex justify-end mb-4">
            <button onclick="document.getElementById('create-ticket-modal').classList.remove('hidden')" class="btn-primary">Crear Nuevo Ticket</button>
        </div>

        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Todos los Tickets</h2>
        <div class="overflow-x-auto">
            <?php if (empty($tickets)): ?>
                <p class="text-gray-500">No hay tickets para mostrar.</p>
            <?php else: ?>
                <table class="min-w-full bg-white rounded-lg shadow-sm">
                    <thead class="bg-gray-200">
                        <tr>
                            <th class="py-2 px-4">Asunto</th>
                            <th class="py-2 px-4">Autor</th>
                            <th class="py-2 px-4">Estado</th>
                            <th class="py-2 px-4">Prioridad</th>
                            <th class="py-2 px-4">Asignado a</th>
                            <th class="py-2 px-4">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tickets as $ticket): ?>
                            <tr class="border-b hover:bg-gray-50">
                                <td class="py-3 px-4"><?= esc($ticket['subject']) ?></td>
                                <td class="py-3 px-4"><?= esc($ticket['user_name']) ?></td>
                                <td class="py-3 px-4 capitalize">
                                    <span class="px-2 py-1 text-xs font-semibold rounded-full
                                    <?= $ticket['status'] === 'abierto' ? 'bg-yellow-200 text-yellow-800' : '' ?>
                                    <?= $ticket['status'] === 'en progreso' ? 'bg-indigo-200 text-indigo-800' : '' ?>
                                    <?= $ticket['status'] === 'cerrado' ? 'bg-green-200 text-green-800' : '' ?>">
                                        <?= esc($ticket['status']) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-4 capitalize">
                                    <span class="px-2 py-1 text-xs font-semibold rounded-full
                                    <?= $ticket['priority'] === 'baja' ? 'bg-green-200 text-green-800' : '' ?>
                                    <?= $ticket['priority'] === 'media' ? 'bg-yellow-200 text-yellow-800' : '' ?>
                                    <?= $ticket['priority'] === 'alta' ? 'bg-red-200 text-red-800' : '' ?>">
                                        <?= esc($ticket['priority']) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-4"><?= esc($ticket['assigned_name'] ?? 'Sin asignar') ?></td>
                                <td class="py-3 px-4 flex items-center space-x-2">
                                    <button onclick="showTicketModal(<?= esc(json_encode($ticket)) ?>)" class="bg-indigo-500 text-white p-2 rounded-full hover:bg-indigo-600" title="Editar">✎</button>
                                    <a href="?tab=tickets&delete_ticket_id=<?= (int)$ticket['id'] ?>" class="bg-red-500 text-white p-2 rounded-full hover:bg-red-600" onclick="return confirm('¿Eliminar este ticket?');" title="Eliminar">🗑️</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Modal: Crear Ticket -->
        <div id="create-ticket-modal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden">
            <div class="relative top-20 mx-auto p-5 border w-full max-w-lg shadow-lg rounded-md bg-white">
                <h3 class="text-xl font-semibold mb-4">Crear Nuevo Ticket</h3>
                <form action="?tab=tickets" method="POST" enctype="multipart/form-data" class="space-y-4">
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Usuario:</label>
                        <select name="ticket_user_id" class="w-full px-4 py-2 border rounded-md" required>
                            <option value="">Selecciona un usuario</option>
                            <?php foreach ($users as $u): ?>
                                <option value="<?= (int)$u['id'] ?>"><?= esc($u['username']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Asunto:</label>
                        <input type="text" name="subject" class="w-full px-4 py-2 border rounded-md" required>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Descripción:</label>
                        <textarea name="description" rows="3" class="w-full px-4 py-2 border rounded-md" required></textarea>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Prioridad:</label>
                        <select name="priority" class="w-full px-4 py-2 border rounded-md">
                            <option value="baja">Baja</option>
                            <option value="media" selected>Media</option>
                            <option value="alta">Alta</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Adjuntar Documentos/Imágenes:</label>
                        <input type="file" name="documents[]" multiple accept="image/*,application/pdf" class="w-full px-4 py-2 border rounded-md">
                    </div>
                    <div class="flex items-center justify-end space-x-2 mt-4">
                        <button type="submit" name="create_ticket" class="btn-primary">Crear Ticket</button>
                        <button type="button" onclick="document.getElementById('create-ticket-modal').classList.add('hidden')" class="btn-secondary">Cancelar</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal: Editar Ticket -->
        <div id="edit-ticket-modal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden">
            <div class="relative top-20 mx-auto p-5 border w-full max-w-lg shadow-lg rounded-md bg-white">
                <h3 class="text-xl font-semibold mb-4">Editar Ticket</h3>
                <form id="edit-ticket-form" action="?tab=tickets" method="POST" enctype="multipart/form-data" class="space-y-4">
                    <input type="hidden" id="modal_ticket_id" name="ticket_id">
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Asunto:</label>
                        <input type="text" id="modal_subject" name="subject" class="w-full px-4 py-2 border rounded-md" required>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Descripción:</label>
                        <textarea id="modal_description" name="description" rows="3" class="w-full px-4 py-2 border rounded-md" required></textarea>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Estado:</label>
                        <select id="modal_status" name="status" class="w-full px-4 py-2 border rounded-md">
                            <option value="abierto">Abierto</option>
                            <option value="en progreso">En progreso</option>
                            <option value="cerrado">Cerrado</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Prioridad:</label>
                        <select id="modal_priority" name="priority" class="w-full px-4 py-2 border rounded-md">
                            <option value="baja">Baja</option>
                            <option value="media">Media</option>
                            <option value="alta">Alta</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Asignar a:</label>
                        <select id="modal_assigned_to" name="assigned_to" class="w-full px-4 py-2 border rounded-md">
                            <option value="">Sin asignar</option>
                            <?php foreach ($assignable_users as $u): ?>
                                <option value="<?= (int)$u['id'] ?>"><?= esc($u['username']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Adjuntar nuevos documentos/imágenes:</label>
                        <input type="file" id="modal_new_documents" name="new_documents[]" multiple accept="image/*,application/pdf" class="w-full px-4 py-2 border rounded-md">
                    </div>
                    <div id="modal_documents_container" class="mt-4 hidden">
                        <label class="block text-gray-700 font-medium mb-1">Documentos actuales:</label>
                        <ul id="modal_document_list" class="space-y-2"></ul>
                    </div>
                    <div class="flex items-center justify-end space-x-2 mt-4">
                        <button type="submit" name="update_ticket" class="btn-primary">Guardar Cambios</button>
                        <button type="button" onclick="document.getElementById('edit-ticket-modal').classList.add('hidden')" class="btn-secondary">Cancelar</button>
                    </div>
                </form>
            </div>
        </div>

    <?php elseif ($current_tab === 'users'): ?>
        <div class="flex justify-end mb-4">
            <button onclick="document.getElementById('create-user-modal').classList.remove('hidden')" class="btn-primary">Crear Nuevo Usuario</button>
        </div>
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Gestión de Usuarios</h2>
        <div class="overflow-x-auto">
            <?php if (empty($users)): ?>
                <p class="text-gray-500">No hay usuarios para mostrar.</p>
            <?php else: ?>
                <table class="min-w-full bg-white rounded-lg shadow-sm">
                    <thead class="bg-gray-200">
                        <tr>
                            <th class="py-2 px-4">ID</th>
                            <th class="py-2 px-4">Usuario</th>
                            <th class="py-2 px-4">Rol</th>
                            <th class="py-2 px-4">Eliminado</th>
                            <th class="py-2 px-4">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <tr class="border-b hover:bg-gray-50">
                                <td class="py-3 px-4"><?= (int)$u['id'] ?></td>
                                <td class="py-3 px-4"><?= esc($u['username']) ?></td>
                                <td class="py-3 px-4">
                                    <form action="?tab=users" method="POST" class="flex items-center space-x-2">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <input type="hidden" name="username" value="<?= esc($u['username']) ?>">
                                        <select name="role" class="px-2 py-1 border rounded text-sm">
                                            <option value="usuario" <?= in_array('usuario', $u['roles']) ? 'selected' : '' ?>>Usuario</option>
                                            <option value="tecnico" <?= in_array('tecnico', $u['roles']) ? 'selected' : '' ?>>Técnico</option>
                                            <option value="admin" <?= in_array('admin',   $u['roles']) ? 'selected' : '' ?>>Administrador</option>
                                        </select>
                                        <label class="flex items-center space-x-1 text-sm text-gray-600">
                                            <input type="checkbox" name="deleted_at" <?= $u['deleted_at'] ? 'checked' : '' ?>>
                                            <span>Eliminado</span>
                                        </label>
                                        <button type="submit" name="update_user" class="bg-indigo-500 text-white p-2 rounded-full hover:bg-indigo-600" title="Guardar">💾</button>
                                        <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                            <button type="submit" name="delete_user" class="bg-red-500 text-white p-2 rounded-full hover:bg-red-600" onclick="return confirm('¿Eliminar (soft) este usuario?');" title="Eliminar">🗑️</button>
                                        <?php endif; ?>
                                    </form>
                                </td>
                                <td class="py-3 px-4"><?= $u['deleted_at'] ? esc($u['deleted_at']) : '-' ?></td>
                                <td class="py-3 px-4"></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Modal: Crear Usuario -->
        <div id="create-user-modal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden">
            <div class="relative top-20 mx-auto p-5 border w-96 shadow-lg rounded-md bg-white">
                <h3 class="text-xl font-semibold mb-4">Crear Nuevo Usuario</h3>
                <form action="?tab=users" method="POST" class="space-y-4">
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Usuario:</label>
                        <input type="text" name="new_username" class="w-full px-4 py-2 border rounded-md" required>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Contraseña:</label>
                        <input type="password" name="new_password" class="w-full px-4 py-2 border rounded-md" required>
                    </div>
                    <div>
                        <label class="block text-gray-700 font-medium mb-1">Rol:</label>
                        <select name="new_role" class="w-full px-4 py-2 border rounded-md">
                            <option value="usuario">Usuario</option>
                            <option value="tecnico">Técnico</option>
                            <option value="admin">Administrador</option>
                        </select>
                    </div>
                    <div class="flex items-center justify-end space-x-2 mt-4">
                        <button type="submit" name="create_user" class="btn-primary">Crear Usuario</button>
                        <button type="button" onclick="document.getElementById('create-user-modal').classList.add('hidden')" class="btn-secondary">Cancelar</button>
                    </div>
                </form>
            </div>
        </div>

    <?php elseif ($current_tab === 'documents'): ?>
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Gestión de Documentos</h2>
        <div class="overflow-x-auto">
            <?php if (empty($documents)): ?>
                <p class="text-gray-500">No hay documentos para mostrar.</p>
            <?php else: ?>
                <table class="min-w-full bg-white rounded-lg shadow-sm">
                    <thead class="bg-gray-200">
                        <tr>
                            <th class="py-2 px-4">ID</th>
                            <th class="py-2 px-4">Archivo</th>
                            <th class="py-2 px-4">Ticket</th>
                            <th class="py-2 px-4">Usuario</th>
                            <th class="py-2 px-4">Fecha</th>
                            <th class="py-2 px-4">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documents as $doc): ?>
                            <tr class="border-b hover:bg-gray-50">
                                <td class="py-3 px-4"><?= (int)$doc['id'] ?></td>
                                <td class="py-3 px-4"><a href="../<?= esc($doc['file_path']) ?>" target="_blank" class="text-indigo-600 hover:underline"><?= esc($doc['file_name']) ?></a></td>
                                <td class="py-3 px-4"><?= esc($doc['subject']) ?></td>
                                <td class="py-3 px-4"><?= esc($doc['username']) ?></td>
                                <td class="py-3 px-4 text-sm text-gray-500"><?= esc($doc['created_at']) ?></td>
                                <td class="py-3 px-4">
                                    <a href="?tab=documents&delete_document_id=<?= (int)$doc['id'] ?>" class="bg-red-500 text-white p-2 rounded-full hover:bg-red-600" onclick="return confirm('¿Eliminar este documento?');">🗑️</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

    <?php elseif ($current_tab === 'log'): ?>
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Registro de Eventos</h2>
        <div class="overflow-x-auto">
            <?php if (empty($event_logs)): ?>
                <p class="text-gray-500">No hay eventos para mostrar.</p>
            <?php else: ?>
                <table class="min-w-full bg-white rounded-lg shadow-sm">
                    <thead class="bg-gray-200">
                        <tr>
                            <th class="py-2 px-4">ID</th>
                            <th class="py-2 px-4">Usuario</th>
                            <th class="py-2 px-4">Evento</th>
                            <th class="py-2 px-4">Detalles</th>
                            <th class="py-2 px-4">Fecha</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($event_logs as $log): ?>
                            <tr class="border-b hover:bg-gray-50">
                                <td class="py-3 px-4"><?= (int)$log['id'] ?></td>
                                <td class="py-3 px-4"><?= esc($log['username']) ?></td>
                                <td class="py-3 px-4"><?= esc($log['event_type']) ?></td>
                                <td class="py-3 px-4"><?= esc($log['details']) ?></td>
                                <td class="py-3 px-4 text-sm text-gray-500"><?= esc($log['timestamp']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

    <?php elseif ($current_tab === 'stats'): ?>
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Estadísticas</h2>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
            <div class="bg-blue-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-xl font-bold text-blue-700">Hoy</p>
                <p>Total: <strong><?= (int)$kpi['today']['total'] ?></strong></p>
                <p>Abiertos: <?= (int)$kpi['today']['abierto'] ?> | Progreso: <?= (int)$kpi['today']['progreso'] ?> | Cerrados: <?= (int)$kpi['today']['cerrado'] ?></p>
            </div>
            <div class="bg-yellow-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-xl font-bold text-yellow-700">Semana</p>
                <p>Total: <strong><?= (int)$kpi['week']['total'] ?></strong></p>
                <p>Abiertos: <?= (int)$kpi['week']['abierto'] ?> | Progreso: <?= (int)$kpi['week']['progreso'] ?> | Cerrados: <?= (int)$kpi['week']['cerrado'] ?></p>
            </div>
            <div class="bg-indigo-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-xl font-bold text-indigo-700">Mes</p>
                <p>Total: <strong><?= (int)$kpi['month']['total'] ?></strong></p>
                <p>Abiertos: <?= (int)$kpi['month']['abierto'] ?> | Progreso: <?= (int)$kpi['month']['progreso'] ?> | Cerrados: <?= (int)$kpi['month']['cerrado'] ?></p>
            </div>
            <div class="bg-green-100 p-4 rounded-lg text-center shadow-sm">
                <p class="text-xl font-bold text-green-700">Año</p>
                <p>Total: <strong><?= (int)$kpi['year']['total'] ?></strong></p>
                <p>Abiertos: <?= (int)$kpi['year']['abierto'] ?> | Progreso: <?= (int)$kpi['year']['progreso'] ?> | Cerrados: <?= (int)$kpi['year']['cerrado'] ?></p>
            </div>
        </div>

        <form class="mb-4 flex flex-wrap items-end gap-2" method="get">
            <input type="hidden" name="tab" value="stats">
            <div>
                <label class="block text-sm text-gray-600">Desde</label>
                <input type="datetime-local" name="from" class="border rounded px-2 py-1"
                    value="<?= esc(str_replace(' ', 'T', substr($stats_range_from, 0, 16))) ?>">
            </div>
            <div>
                <label class="block text-sm text-gray-600">Hasta</label>
                <input type="datetime-local" name="to" class="border rounded px-2 py-1"
                    value="<?= esc(str_replace(' ', 'T', substr($stats_range_to, 0, 16))) ?>">
            </div>
            <button class="btn-primary" type="submit">Actualizar</button>
        </form>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div>
                <h3 class="font-semibold mb-2">Por Día</h3>
                <table class="min-w-full bg-white rounded shadow-sm">
                    <thead class="bg-gray-100">
                        <tr>
                            <th class="px-3 py-2">Día</th>
                            <th class="px-3 py-2">Tickets</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($agg_day as $r): ?>
                            <tr class="border-b">
                                <td class="px-3 py-2"><?= esc($r['bucket']) ?></td>
                                <td class="px-3 py-2"><?= (int)$r['total'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div>
                <h3 class="font-semibold mb-2">Por Semana (YEARWEEK)</h3>
                <table class="min-w-full bg-white rounded shadow-sm">
                    <thead class="bg-gray-100">
                        <tr>
                            <th class="px-3 py-2">AñoSemana</th>
                            <th class="px-3 py-2">Tickets</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($agg_week as $r): ?>
                            <tr class="border-b">
                                <td class="px-3 py-2"><?= esc($r['bucket']) ?></td>
                                <td class="px-3 py-2"><?= (int)$r['total'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div>
                <h3 class="font-semibold mb-2">Por Mes</h3>
                <table class="min-w-full bg-white rounded shadow-sm">
                    <thead class="bg-gray-100">
                        <tr>
                            <th class="px-3 py-2">Mes</th>
                            <th class="px-3 py-2">Tickets</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($agg_month as $r): ?>
                            <tr class="border-b">
                                <td class="px-3 py-2"><?= esc($r['bucket']) ?></td>
                                <td class="px-3 py-2"><?= (int)$r['total'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div>
                <h3 class="font-semibold mb-2">Por Año</h3>
                <table class="min-w-full bg-white rounded shadow-sm">
                    <thead class="bg-gray-100">
                        <tr>
                            <th class="px-3 py-2">Año</th>
                            <th class="px-3 py-2">Tickets</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($agg_year as $r): ?>
                            <tr class="border-b">
                                <td class="px-3 py-2"><?= esc($r['bucket']) ?></td>
                                <td class="px-3 py-2"><?= (int)$r['total'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-6">
            <h3 class="font-semibold mb-2">Por Técnico (creados en rango)</h3>
            <table class="min-w-full bg-white rounded shadow-sm">
                <thead class="bg-gray-100">
                    <tr>
                        <th class="px-3 py-2">Técnico</th>
                        <th class="px-3 py-2">Tickets</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($by_assignee as $r): ?>
                        <tr class="border-b">
                            <td class="px-3 py-2"><?= esc($r['assignee']) ?></td>
                            <td class="px-3 py-2"><?= (int)$r['total'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($current_tab === 'reports'): ?>
        <?php
        $rep_from = $_GET['from'] ?? $monthStart;
        $rep_to   = $_GET['to']   ?? $monthEnd;
        $rep_status = $_GET['status'] ?? '';
        $rep_priority = $_GET['priority'] ?? '';

        $sql = "SELECT t.*, u1.username AS author, u2.username AS assignee
                FROM tickets t
                JOIN users u1 ON t.user_id = u1.id
                LEFT JOIN users u2 ON t.assigned_to = u2.id
                WHERE t.created_at BETWEEN ? AND ?";
        $params = [$rep_from, $rep_to];
        $types  = "ss";
        if ($rep_status !== '') {
            $sql .= " AND t.status = ?";
            $params[] = $rep_status;
            $types .= "s";
        }
        if ($rep_priority !== '') {
            $sql .= " AND t.priority = ?";
            $params[] = $rep_priority;
            $types .= "s";
        }
        $sql .= " ORDER BY t.created_at DESC";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rep_rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        ?>
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Reportes</h2>

        <form class="mb-4 flex flex-wrap items-end gap-2" method="get">
            <input type="hidden" name="tab" value="reports">
            <div>
                <label class="block text-sm text-gray-600">Desde</label>
                <input type="datetime-local" name="from" class="border rounded px-2 py-1"
                    value="<?= esc(str_replace(' ', 'T', substr($rep_from, 0, 16))) ?>">
            </div>
            <div>
                <label class="block text-sm text-gray-600">Hasta</label>
                <input type="datetime-local" name="to" class="border rounded px-2 py-1"
                    value="<?= esc(str_replace(' ', 'T', substr($rep_to, 0, 16))) ?>">
            </div>
            <div>
                <label class="block text-sm text-gray-600">Estado</label>
                <select name="status" class="border rounded px-2 py-1">
                    <option value="">(Todos)</option>
                    <option value="abierto" <?= $rep_status === 'abierto' ? 'selected' : '' ?>>Abierto</option>
                    <option value="en progreso" <?= $rep_status === 'en progreso' ? 'selected' : '' ?>>En Progreso</option>
                    <option value="cerrado" <?= $rep_status === 'cerrado' ? 'selected' : '' ?>>Cerrado</option>
                </select>
            </div>
            <div>
                <label class="block text-sm text-gray-600">Prioridad</label>
                <select name="priority" class="border rounded px-2 py-1">
                    <option value="">(Todas)</option>
                    <option value="baja" <?= $rep_priority === 'baja' ? 'selected' : '' ?>>Baja</option>
                    <option value="media" <?= $rep_priority === 'media' ? 'selected' : '' ?>>Media</option>
                    <option value="alta" <?= $rep_priority === 'alta' ? 'selected' : '' ?>>Alta</option>
                </select>
            </div>
            <button class="btn-primary" type="submit">Filtrar</button>
            <a class="btn-secondary" target="_blank"
                href="<?= 'export_tickets.php?from=' . urlencode($rep_from) . '&to=' . urlencode($rep_to) . '&status=' . urlencode($rep_status) . '&priority=' . urlencode($rep_priority) ?>">
                Exportar CSV
            </a>
        </form>

        <div class="overflow-x-auto">
            <?php if (!$rep_rows): ?>
                <p class="text-gray-500">No hay datos para el rango/criterios seleccionados.</p>
            <?php else: ?>
                <table class="min-w-full bg-white rounded-lg shadow-sm">
                    <thead class="bg-gray-200">
                        <tr>
                            <th class="py-2 px-4">ID</th>
                            <th class="py-2 px-4">Asunto</th>
                            <th class="py-2 px-4">Estado</th>
                            <th class="py-2 px-4">Prioridad</th>
                            <th class="py-2 px-4">Autor</th>
                            <th class="py-2 px-4">Asignado</th>
                            <th class="py-2 px-4">Creado</th>
                            <th class="py-2 px-4">Actualizado</th>
                            <th class="py-2 px-4">Cerrado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rep_rows as $r): ?>
                            <tr class="border-b hover:bg-gray-50">
                                <td class="py-2 px-4"><?= (int)$r['id'] ?></td>
                                <td class="py-2 px-4"><?= esc($r['subject']) ?></td>
                                <td class="py-2 px-4 capitalize"><?= esc($r['status']) ?></td>
                                <td class="py-2 px-4 capitalize"><?= esc($r['priority']) ?></td>
                                <td class="py-2 px-4"><?= esc($r['author']) ?></td>
                                <td class="py-2 px-4"><?= $r['assigned_to'] ? esc($r['assignee']) : 'Sin asignar' ?></td>
                                <td class="py-2 px-4 text-sm text-gray-500"><?= esc($r['created_at'] ?? '') ?></td>
                                <td class="py-2 px-4 text-sm text-gray-500"><?= esc($r['updated_at'] ?? '') ?></td>
                                <td class="py-2 px-4 text-sm text-gray-500"><?= esc($r['closed_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

    <?php endif; ?>
</div>

<script>
    function showTicketModal(ticket) {
        document.getElementById('modal_ticket_id').value = ticket.id;
        document.getElementById('modal_subject').value = ticket.subject;
        document.getElementById('modal_description').value = ticket.description;
        document.getElementById('modal_status').value = ticket.status;
        document.getElementById('modal_priority').value = ticket.priority;
        document.getElementById('modal_assigned_to').value = ticket.assigned_to ?? '';

        fetch(`?tab=tickets&get_documents=${ticket.id}`)
            .then(r => r.json())
            .then(documents => {
                const container = document.getElementById('modal_documents_container');
                const list = document.getElementById('modal_document_list');
                list.innerHTML = '';
                if (Array.isArray(documents) && documents.length > 0) {
                    documents.forEach(doc => {
                        const isPdf = doc.file_name.toLowerCase().endsWith('.pdf');
                        const li = document.createElement('li');
                        li.innerHTML = `
                        <div class="flex items-center justify-between space-x-2">
                            <a href="../${doc.file_path}" target="_blank" class="text-indigo-600 hover:underline truncate">${doc.file_name}</a>
                            ${isPdf ? '<span class="text-red-500 font-semibold">PDF</span>' :
                                      '<a href="../'+doc.file_path+'" target="_blank" class="text-indigo-600 hover:underline">Ver Imagen</a>'}
                            <a href="?tab=documents&delete_document_id=${doc.id}" class="bg-red-500 text-white p-1 rounded-full text-xs hover:bg-red-600" onclick="return confirm('¿Eliminar este documento?');">🗑️</a>
                        </div>`;
                        list.appendChild(li);
                    });
                    container.classList.remove('hidden');
                } else {
                    container.classList.add('hidden');
                }
            });

        document.getElementById('edit-ticket-modal').classList.remove('hidden');
    }
</script>