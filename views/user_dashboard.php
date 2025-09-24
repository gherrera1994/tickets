<?php
declare(strict_types=1);

// Requiere sesión activa
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$message = '';
$message_type = '';

// Crear ticket
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_ticket'])) {
    $subject     = trim($_POST['subject'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $priority    = $_POST['priority'] ?? 'media';
    $user_id     = (int)$_SESSION['user_id'];

    if ($subject === '' || $description === '') {
        $message = "El asunto y la descripción son obligatorios.";
        $message_type = "error";
    } else {
        $stmt = $conn->prepare("INSERT INTO tickets (subject, description, priority, user_id) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("sssi", $subject, $description, $priority, $user_id);
        if ($stmt->execute()) {
            $ticket_id = $stmt->insert_id;
            $stmt->close();
            if (!empty($_FILES['documents']['name'][0] ?? '')) {
                handleFileUploads($ticket_id, $_FILES['documents']);
            }
            $message = "Ticket creado con éxito.";
            $message_type = "success";
        } else {
            $message = "Error al crear el ticket.";
            $message_type = "error";
            $stmt->close();
        }
    }
}

// Tickets del usuario
$tickets = [];
$stmt = $conn->prepare("SELECT t.* FROM tickets t WHERE t.user_id = ? ORDER BY t.created_at DESC");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) $tickets[] = $row;
$stmt->close();

// Documentos por ticket
$ticket_documents = [];
if ($tickets) {
    $ids = array_column($tickets, 'id');
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $typ = str_repeat('i', count($ids));
    $stmt = $conn->prepare("SELECT * FROM documents WHERE ticket_id IN ($ph)");
    $stmt->bind_param($typ, ...$ids);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($d = $res->fetch_assoc()) {
        $ticket_documents[$d['ticket_id']][] = $d;
    }
    $stmt->close();
}
?>

<div class="container mx-auto p-8 bg-white rounded-lg shadow-lg my-8">
    <h1 class="text-3xl font-bold text-center text-gray-800 mb-6">Sistema de Tickets</h1>
    <div class="flex justify-between items-center mb-6">
        <p class="text-lg text-gray-700">Bienvenido, <span class="font-semibold"><?= htmlspecialchars($_SESSION['username']) ?></span></p>
        <a href="?logout" class="btn-secondary">Cerrar Sesión</a>
    </div>

    <?php if ($message): ?>
        <?php showMessage($message, $message_type); ?>
    <?php endif; ?>

    <!-- Formulario -->
    <div class="bg-gray-50 p-6 rounded-lg shadow-sm mb-8">
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Crear Nuevo Ticket</h2>
        <form action="" method="POST" enctype="multipart/form-data" class="space-y-4">
            <div>
                <label for="subject" class="block text-gray-700 font-medium mb-1">Asunto:</label>
                <input type="text" id="subject" name="subject" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" required>
            </div>
            <div>
                <label for="description" class="block text-gray-700 font-medium mb-1">Descripción:</label>
                <textarea id="description" name="description" rows="4" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" required></textarea>
            </div>
            <div>
                <label for="priority" class="block text-gray-700 font-medium mb-1">Prioridad:</label>
                <select id="priority" name="priority" class="w-full px-4 py-2 border border-gray-300 rounded-md">
                    <option value="baja">Baja</option>
                    <option value="media" selected>Media</option>
                    <option value="alta">Alta</option>
                </select>
            </div>
            <div>
                <label for="documents" class="block text-gray-700 font-medium mb-1">Adjuntar Documentos/Imágenes:</label>
                <input type="file" id="documents" name="documents[]" multiple accept="image/*,application/pdf" class="w-full px-4 py-2 border rounded-md">
            </div>
            <button type="submit" name="create_ticket" class="btn-primary">Enviar Ticket</button>
        </form>
    </div>

    <!-- Lista -->
    <div class="bg-gray-50 p-6 rounded-lg shadow-sm">
        <h2 class="text-2xl font-semibold mb-4 text-gray-800">Mis Tickets</h2>
        <?php if (!$tickets): ?>
            <p class="text-gray-500">No hay tickets para mostrar.</p>
        <?php else: ?>
            <div class="space-y-6">
                <?php foreach ($tickets as $t): ?>
                    <div class="border p-4 rounded-lg bg-white shadow-sm">
                        <div class="flex justify-between items-start mb-2">
                            <h3 class="text-lg font-bold text-gray-900"><?= htmlspecialchars($t['subject']) ?></h3>
                            <span class="inline-block px-3 py-1 text-xs font-semibold rounded-full capitalize
                                <?= $t['status'] === 'abierto' ? 'bg-yellow-200 text-yellow-800' : '' ?>
                                <?= $t['status'] === 'en progreso' ? 'bg-indigo-200 text-indigo-800' : '' ?>
                                <?= $t['status'] === 'cerrado' ? 'bg-green-200 text-green-800' : '' ?>">
                                <?= htmlspecialchars($t['status']) ?>
                            </span>
                        </div>
                        <p class="text-gray-700 text-sm mb-2"><?= nl2br(htmlspecialchars($t['description'])) ?></p>

                        <?php if (!empty($ticket_documents[$t['id']] ?? [])): ?>
                            <div class="mt-4">
                                <p class="text-sm font-medium text-gray-600 mb-2">Documentos Adjuntos:</p>
                                <ul class="list-disc list-inside space-y-1">
                                    <?php foreach ($ticket_documents[$t['id']] as $doc): ?>
                                        <li>
                                            <?php if (str_ends_with(strtolower($doc['file_name']), '.pdf')): ?>
                                                <span class="text-red-500">PDF:</span>
                                                <a href="../<?= htmlspecialchars($doc['file_path']) ?>" target="_blank" class="text-indigo-600 hover:underline"><?= htmlspecialchars($doc['file_name']) ?></a>
                                            <?php else: ?>
                                                <a href="../<?= htmlspecialchars($doc['file_path']) ?>" target="_blank" class="text-indigo-600 hover:underline"><?= htmlspecialchars($doc['file_name']) ?></a>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>

                        <div class="flex justify-between text-xs text-gray-500 mt-4">
                            <p><span class="font-semibold">Prioridad:</span>
                                <span class="capitalize
                                    <?= $t['priority'] === 'baja' ? 'text-green-600' : '' ?>
                                    <?= $t['priority'] === 'media' ? 'text-yellow-600' : '' ?>
                                    <?= $t['priority'] === 'alta' ? 'text-red-600' : '' ?>">
                                    <?= htmlspecialchars($t['priority']) ?>
                                </span>
                            </p>
                            <p>Creado en: <?= htmlspecialchars($t['created_at']) ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
