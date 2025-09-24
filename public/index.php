<?php
declare(strict_types=1);

// Bootstrap (sesión + conexión $conn)
require __DIR__ . '/../bootstrap.php';
// Funciones
require_once __DIR__ . '/../includes/functions.php';

// Endpoint AJAX: documentos por ticket (usado por el modal del técnico)
if (isset($_GET['get_documents'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ticketId = (int)$_GET['get_documents'];

    $docs = [];
    $stmt = $conn->prepare("SELECT id, ticket_id, file_path, file_name, uploaded_at FROM documents WHERE ticket_id = ?");
    $stmt->bind_param("i", $ticketId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $docs[] = $row; }
    $stmt->close();

    echo json_encode($docs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Logout
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit();
}

// Vista por rol
$view = 'auth';
if (isset($_SESSION['user_id'])) {
    $roles = $_SESSION['roles'] ?? getUserRoles((int)$_SESSION['user_id']);
    if (!isset($_SESSION['roles'])) $_SESSION['roles'] = $roles;

    if (in_array('admin', $roles, true)) {
        $view = 'admin_dashboard';
    } elseif (in_array('tecnico', $roles, true) || in_array('technician', $roles, true)) {
        $view = 'technician_dashboard';
    } else {
        $view = 'user_dashboard';
    }
}

?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <title>Sistema de Tickets</title>
    <link
      href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css"
      rel="stylesheet"
    />
    <style>
        body { background-color: #f3f4f6; font-family: 'Inter', sans-serif; }
        .container { max-width: 960px; }
        .btn-primary { background-color: #4f46e5; color: #fff; padding: .75rem 1.5rem; border-radius: .5rem; transition: background-color .3s; }
        .btn-primary:hover { background-color: #4338ca; }
        .btn-secondary { background-color: #d1d5db; color: #1f2937; padding: .75rem 1.5rem; border-radius: .5rem; transition: background-color .3s; }
        .btn-secondary:hover { background-color: #9ca3af; }
    </style>
</head>
<body class="bg-gray-100 min-h-screen p-4 flex flex-col items-center">
<?php
    $viewFile = __DIR__ . '/../views/' . basename($view) . '.php';
    if (is_readable($viewFile)) {
        include $viewFile;
    } else {
        echo '<div class="container mx-auto p-6 bg-white rounded-lg shadow">
                <h2 class="text-xl font-semibold text-red-600">Vista no encontrada</h2>
                <p class="text-gray-700 mt-2">No existe la vista: ' . htmlspecialchars($view) . '</p>
              </div>';
    }
?>
</body>
</html>
