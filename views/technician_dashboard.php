<?php
// views/technician_dashboard.php
declare(strict_types=1);

// NOTA: public/index.php ya cargó bootstrap.php (con $conn) y functions.php

// Redirigir si no hay sesión o no tiene rol técnico/admin
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['roles']) ||
    (!in_array('tecnico', $_SESSION['roles'], true) && !in_array('admin', $_SESSION['roles'], true))
) {
    header("Location: index.php");
    exit();
}

$message = '';
$message_type = '';

// ====== Actualizar ticket ======
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_ticket'])) {
    $ticket_id   = (int)($_POST['ticket_id'] ?? 0);
    $status      = (string)($_POST['status'] ?? 'abierto');
    $priority    = (string)($_POST['priority'] ?? 'media');
    $assigned_to = ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null;
    $updated_at  = date('Y-m-d H:i:s');

    if ($ticket_id <= 0) {
        $message = "Ticket inválido.";
        $message_type = "error";
    } else {
        // 1) Leer estado anterior ANTES del update
        $old = getTicketStatus($ticket_id);

        // 2) Ejecutar update (fíjate en la firma: "ssisi")
        $stmt = $conn->prepare("UPDATE tickets SET status = ?, priority = ?, assigned_to = ?, updated_at = ? WHERE id = ?");
        $stmt->bind_param("ssisi", $status, $priority, $assigned_to, $updated_at, $ticket_id);

        if ($stmt->execute()) {
            $stmt->close();

            // 3) Adjuntos nuevos (opcional)
            if (!empty($_FILES['new_documents']['name'][0] ?? '')) {
                handleFileUploads($ticket_id, $_FILES['new_documents']);
            }

            // 4) Registrar historial de estado
            addStatusHistory($ticket_id, $old, $status, (int)$_SESSION['user_id']);

            // 5) Manejar closed_at según nuevo estado
            if ($status === 'cerrado') {
                $conn->query("UPDATE tickets SET closed_at = NOW() WHERE id = " . (int)$ticket_id);
            } else {
                $conn->query("UPDATE tickets SET closed_at = NULL WHERE id = " . (int)$ticket_id);
            }

            // 6) Log y mensaje
            logEvent((int)$_SESSION['user_id'], 'TICKET_UPDATED', "Ticket ID {$ticket_id} updated by technician.");
            $message = "Ticket actualizado con éxito.";
            $message_type = "success";
        } else {
            // Si algo falla, deja pista en log para depurar
            error_log('[TECH UPDATE ERROR] ' . $conn->error . PHP_EOL, 3, __DIR__ . '/../logs/app.log');
            $message = "Error al actualizar el ticket.";
            $message_type = "error";
            $stmt->close();
        }
    }
}


// ====== Tickets asignados al técnico actual o abiertos ======
$tickets = [];
$stmt = $conn->prepare("
    SELECT t.*, u1.username AS user_name, u2.username AS assigned_name
    FROM tickets t
    JOIN users u1 ON t.user_id = u1.id
    LEFT JOIN users u2 ON t.assigned_to = u2.id
    WHERE t.assigned_to = ? OR t.status = 'abierto'
    ORDER BY t.created_at DESC
");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $tickets[] = $row;
}
$stmt->close();

// ====== Lista de usuarios asignables (técnicos y administradores) ======
$assignable_users = [];
$sql_assign = "
    SELECT DISTINCT u.id, u.username
    FROM users u
    JOIN user_roles ur ON u.id = ur.user_id
    JOIN roles r ON ur.role_id = r.id
    WHERE r.role_name IN ('tecnico','technician','admin')
    ORDER BY u.username ASC
";
if ($res_assign = $conn->query($sql_assign)) {
    while ($row = $res_assign->fetch_assoc()) {
        $assignable_users[] = $row;
    }
}

// ====== Documentos por ticket (para las tarjetas) ======
$ticket_documents = [];
if (!empty($tickets)) {
    $ticket_ids = array_column($tickets, 'id');
    $placeholders = implode(',', array_fill(0, count($ticket_ids), '?'));
    $types = str_repeat('i', count($ticket_ids));

    $stmt_docs = $conn->prepare("SELECT * FROM documents WHERE ticket_id IN ($placeholders)");
    $stmt_docs->bind_param($types, ...$ticket_ids);
    $stmt_docs->execute();
    $result_docs = $stmt_docs->get_result();
    while ($doc = $result_docs->fetch_assoc()) {
        $ticket_documents[$doc['ticket_id']][] = $doc;
    }
    $stmt_docs->close();
}
?>

<div class="container mx-auto p-8 bg-white rounded-lg shadow-lg my-8">
    <h1 class="text-3xl font-bold text-center text-gray-800 mb-6">Panel de Técnico</h1>
    <div class="flex justify-between items-center mb-6">
        <p class="text-lg text-gray-700">Bienvenido, <span class="font-semibold"><?= htmlspecialchars($_SESSION['username']) ?></span></p>
        <a href="?logout" class="btn-secondary">Cerrar Sesión</a>
    </div>

    <?php if ($message): ?>
        <?php showMessage($message, $message_type); ?>
    <?php endif; ?>

    <!-- Tabla de Tickets -->
    <h2 class="text-2xl font-semibold mb-4 text-gray-800">Tickets Asignados y Abiertos</h2>
    <div class="overflow-x-auto">
        <?php if (empty($tickets)): ?>
            <p class="text-gray-500">No hay tickets para mostrar.</p>
        <?php else: ?>
            <table class="min-w-full bg-white rounded-lg shadow-sm">
                <thead class="bg-gray-200">
                    <tr>
                        <th class="py-2 px-4 text-left text-gray-700 font-semibold">Asunto</th>
                        <th class="py-2 px-4 text-left text-gray-700 font-semibold">Autor</th>
                        <th class="py-2 px-4 text-left text-gray-700 font-semibold">Estado</th>
                        <th class="py-2 px-4 text-left text-gray-700 font-semibold">Prioridad</th>
                        <th class="py-2 px-4 text-left text-gray-700 font-semibold">Asignado a</th>
                        <th class="py-2 px-4 text-left text-gray-700 font-semibold">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tickets as $ticket): ?>
                        <tr class="border-b hover:bg-gray-50">
                            <td class="py-3 px-4"><?= htmlspecialchars($ticket['subject']) ?></td>
                            <td class="py-3 px-4"><?= htmlspecialchars($ticket['user_name']) ?></td>
                            <td class="py-3 px-4 capitalize">
                                <span class="px-2 py-1 text-xs font-semibold rounded-full
                                    <?= $ticket['status'] === 'abierto' ? 'bg-yellow-200 text-yellow-800' : '' ?>
                                    <?= $ticket['status'] === 'en progreso' ? 'bg-indigo-200 text-indigo-800' : '' ?>
                                    <?= $ticket['status'] === 'cerrado' ? 'bg-green-200 text-green-800' : '' ?>">
                                    <?= htmlspecialchars($ticket['status']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-4 capitalize">
                                <span class="px-2 py-1 text-xs font-semibold rounded-full
                                    <?= $ticket['priority'] === 'baja' ? 'bg-green-200 text-green-800' : '' ?>
                                    <?= $ticket['priority'] === 'media' ? 'bg-yellow-200 text-yellow-800' : '' ?>
                                    <?= $ticket['priority'] === 'alta' ? 'bg-red-200 text-red-800' : '' ?>">
                                    <?= htmlspecialchars($ticket['priority']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-4"><?= htmlspecialchars($ticket['assigned_name'] ?? 'Sin asignar') ?></td>
                            <td class="py-3 px-4">
                                <button onclick="showTicketModal(<?= htmlspecialchars(json_encode($ticket)) ?>)" class="bg-indigo-500 text-white p-2 rounded-full hover:bg-indigo-600 transition-colors duration-200" title="Editar ticket">
                                    ✎
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- Modal para editar tickets -->
    <div id="edit-ticket-modal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden">
        <div class="relative top-20 mx-auto p-5 border w-full max-w-lg shadow-lg rounded-md bg-white">
            <h3 class="text-xl font-semibold mb-4">Editar Ticket</h3>
            <form id="edit-ticket-form" action="" method="POST" enctype="multipart/form-data" class="space-y-4">
                <input type="hidden" id="modal_ticket_id" name="ticket_id">
                <div>
                    <label for="modal_subject" class="block text-gray-700 font-medium mb-1">Asunto:</label>
                    <input type="text" id="modal_subject" name="subject" class="w-full px-4 py-2 border rounded-md" readonly>
                </div>
                <div>
                    <label for="modal_description" class="block text-gray-700 font-medium mb-1">Descripción:</label>
                    <textarea id="modal_description" name="description" rows="3" class="w-full px-4 py-2 border rounded-md" readonly></textarea>
                </div>
                <div>
                    <label for="modal_status" class="block text-gray-700 font-medium mb-1">Estado:</label>
                    <select id="modal_status" name="status" class="w-full px-4 py-2 border rounded-md">
                        <option value="abierto">Abierto</option>
                        <option value="en progreso">En progreso</option>
                        <option value="cerrado">Cerrado</option>
                    </select>
                </div>
                <div>
                    <label for="modal_priority" class="block text-gray-700 font-medium mb-1">Prioridad:</label>
                    <select id="modal_priority" name="priority" class="w-full px-4 py-2 border rounded-md">
                        <option value="baja">Baja</option>
                        <option value="media">Media</option>
                        <option value="alta">Alta</option>
                    </select>
                </div>
                <div>
                    <label for="modal_assigned_to" class="block text-gray-700 font-medium mb-1">Asignar a:</label>
                    <select id="modal_assigned_to" name="assigned_to" class="w-full px-4 py-2 border rounded-md">
                        <option value="">Sin asignar</option>
                        <?php foreach ($assignable_users as $user): ?>
                            <option value="<?= $user['id'] ?>"><?= htmlspecialchars($user['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="modal_new_documents" class="block text-gray-700 font-medium mb-1">Adjuntar nuevos documentos/imágenes:</label>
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
</div>

<script>
function showTicketModal(ticket) {
    document.getElementById('modal_ticket_id').value = ticket.id;
    document.getElementById('modal_subject').value = ticket.subject;
    document.getElementById('modal_description').value = ticket.description;
    document.getElementById('modal_status').value = ticket.status;
    document.getElementById('modal_priority').value = ticket.priority;
    document.getElementById('modal_assigned_to').value = ticket.assigned_to ?? '';

    // Cargar documentos del ticket (endpoint en public/index.php)
    fetch(`?get_documents=${ticket.id}`)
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
