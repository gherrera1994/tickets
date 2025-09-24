<?php
// Reportar todos los errores para depuración
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

// Configuración de la base de datos
$servername = "localhost";
$username = "root";
$password = "T3mpor@l2022..";
$dbname = "tickets";

// Crear conexión
$conn = new mysqli($servername, $username, $password, $dbname);

// Verificar la conexión
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$message = '';
$message_type = '';

// Función para mostrar mensajes de estado
function showMessage($msg, $type) {
    echo "<div class='p-4 mb-4 text-sm " . ($type == 'success' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700') . " rounded-lg' role='alert'>$msg</div>";
}

// Función para generar un hash seguro de la contraseña
function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT);
}

// --- Lógica de la aplicación ---

// Lógica de registro
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['register'])) {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    if (empty($username) || empty($password)) {
        $message = "Por favor, completa todos los campos.";
        $message_type = "error";
    } else {
        $hashed_password = hashPassword($password);

        // Sentencia preparada para evitar inyección SQL
        $stmt = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, 'user')");
        $stmt->bind_param("ss", $username, $hashed_password);

        try {
            if ($stmt->execute()) {
                $message = "¡Registro exitoso! Ya puedes iniciar sesión.";
                $message_type = "success";
            }
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() == 1062) { // Código de error para 'Duplicate entry'
                $message = "El nombre de usuario ya existe. Por favor, elige otro.";
                $message_type = "error";
            } else {
                $message = "Error al registrar: " . $e->getMessage();
                $message_type = "error";
            }
        }
        $stmt->close();
    }
}

// Lógica de inicio de sesión
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['login'])) {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    if (empty($username) || empty($password)) {
        $message = "Por favor, completa todos los campos.";
        $message_type = "error";
    } else {
        $stmt = $conn->prepare("SELECT id, username, password, role FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($user = $result->fetch_assoc()) {
            if (password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];
                header("Location: ticket_system.php");
                exit();
            } else {
                $message = "Contraseña incorrecta.";
                $message_type = "error";
            }
        } else {
            $message = "Usuario no encontrado.";
            $message_type = "error";
        }
        $stmt->close();
    }
}

// Lógica de cierre de sesión
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: ticket_system.php");
    exit();
}

// Lógica para crear un ticket
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['create_ticket'])) {
    if (isset($_SESSION['user_id'])) {
        $subject = trim($_POST['subject']);
        $description = trim($_POST['description']);
        $priority = $_POST['priority'];
        $user_id = $_SESSION['user_id'];

        if (empty($subject) || empty($description)) {
            $message = "El asunto y la descripción son obligatorios.";
            $message_type = "error";
        } else {
            $stmt = $conn->prepare("INSERT INTO tickets (subject, description, priority, user_id) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("sssi", $subject, $description, $priority, $user_id);
            if ($stmt->execute()) {
                $message = "Ticket creado con éxito.";
                $message_type = "success";
            } else {
                $message = "Error al crear el ticket.";
                $message_type = "error";
            }
            $stmt->close();
        }
    } else {
        $message = "Debes iniciar sesión para crear un ticket.";
        $message_type = "error";
    }
}

// Lógica para actualizar un ticket (solo admin)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_ticket'])) {
    if (isset($_SESSION['role']) && $_SESSION['role'] == 'admin') {
        $ticket_id = $_POST['ticket_id'];
        $subject = trim($_POST['subject']);
        $description = trim($_POST['description']);
        $status = $_POST['status'];
        $priority = $_POST['priority'];
        $assigned_to = $_POST['assigned_to'] != '' ? $_POST['assigned_to'] : NULL;

        if (empty($subject) || empty($description)) {
            $message = "El asunto y la descripción son obligatorios.";
            $message_type = "error";
        } else {
            $stmt = $conn->prepare("UPDATE tickets SET subject = ?, description = ?, status = ?, priority = ?, assigned_to = ?, updated_at = NOW() WHERE id = ?");
            if ($assigned_to === NULL) {
                $stmt->bind_param("ssssii", $subject, $description, $status, $priority, $assigned_to, $ticket_id);
            } else {
                $stmt->bind_param("ssssii", $subject, $description, $status, $priority, $assigned_to, $ticket_id);
            }

            if ($stmt->execute()) {
                $message = "Ticket actualizado con éxito.";
                $message_type = "success";
            } else {
                $message = "Error al actualizar el ticket.";
                $message_type = "error";
            }
            $stmt->close();
        }
    }
}

// Lógica para eliminar un ticket (solo admin)
if (isset($_GET['delete_ticket_id'])) {
    if (isset($_SESSION['role']) && $_SESSION['role'] == 'admin') {
        $ticket_id = $_GET['delete_ticket_id'];
        $stmt = $conn->prepare("DELETE FROM tickets WHERE id = ?");
        $stmt->bind_param("i", $ticket_id);
        if ($stmt->execute()) {
            $message = "Ticket eliminado con éxito.";
            $message_type = "success";
        } else {
            $message = "Error al eliminar el ticket.";
            $message_type = "error";
        }
        $stmt->close();
        header("Location: ticket_system.php");
        exit();
    }
}

// Obtener la lista de usuarios para asignar tickets (solo admin)
$users = [];
if (isset($_SESSION['role']) && $_SESSION['role'] == 'admin') {
    $result_users = $conn->query("SELECT id, username FROM users WHERE role = 'user'");
    while ($row = $result_users->fetch_assoc()) {
        $users[] = $row;
    }
}

// Obtener tickets para el usuario actual o todos para el admin
$tickets = [];
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] == 'admin') {
        // Consulta para administradores con LEFT JOIN para obtener el nombre del usuario asignado
        $stmt = $conn->prepare("
            SELECT t.*, u1.username AS user_name, u2.username AS assigned_name
            FROM tickets t
            JOIN users u1 ON t.user_id = u1.id
            LEFT JOIN users u2 ON t.assigned_to = u2.id
            ORDER BY t.created_at DESC
        ");
        $stmt->execute();
        $result = $stmt->get_result();
    } else {
        // Consulta para usuarios normales
        $stmt = $conn->prepare("SELECT * FROM tickets WHERE user_id = ? ORDER BY created_at DESC");
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();
        $result = $stmt->get_result();
    }

    while ($row = $result->fetch_assoc()) {
        $tickets[] = $row;
    }
    $stmt->close();
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistema de Tickets</title>
    <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f3f4f6;
            font-family: 'Inter', sans-serif;
        }
        .container {
            max-width: 960px;
        }
        .card {
            background-color: #fff;
            border-radius: 0.75rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }
        .btn-primary {
            background-color: #4f46e5;
            color: #fff;
            padding: 0.75rem 1.5rem;
            border-radius: 0.5rem;
            transition: background-color 0.3s;
        }
        .btn-primary:hover {
            background-color: #4338ca;
        }
        .btn-secondary {
            background-color: #d1d5db;
            color: #1f2937;
            padding: 0.75rem 1.5rem;
            border-radius: 0.5rem;
            transition: background-color 0.3s;
        }
        .btn-secondary:hover {
            background-color: #9ca3af;
        }
    </style>
</head>
<body class="bg-gray-100 min-h-screen p-4 flex flex-col items-center">

<div class="container mx-auto p-8 bg-white rounded-lg shadow-lg my-8">
    <h1 class="text-3xl font-bold text-center text-gray-800 mb-6">Sistema de Tickets</h1>

    <div class="flex justify-between items-center mb-6">
        <?php if (isset($_SESSION['user_id'])): ?>
            <p class="text-lg text-gray-700">Bienvenido, <span class="font-semibold"><?= htmlspecialchars($_SESSION['username']) ?></span></p>
            <a href="?logout" class="btn-secondary">Cerrar Sesión</a>
        <?php else: ?>
            <p class="text-lg text-gray-700">Por favor, inicia sesión o regístrate.</p>
        <?php endif; ?>
    </div>

    <?php if ($message): ?>
        <?php showMessage($message, $message_type); ?>
    <?php endif; ?>

    <?php if (!isset($_SESSION['user_id'])): ?>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
            <!-- Formulario de Registro -->
            <div class="card p-6">
                <h2 class="text-2xl font-semibold mb-4 text-gray-800">Registro</h2>
                <form action="" method="POST" class="space-y-4">
                    <div>
                        <label for="reg_username" class="block text-gray-700 font-medium mb-1">Usuario:</label>
                        <input type="text" id="reg_username" name="username" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" required>
                    </div>
                    <div>
                        <label for="reg_password" class="block text-gray-700 font-medium mb-1">Contraseña:</label>
                        <input type="password" id="reg_password" name="password" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" required>
                    </div>
                    <button type="submit" name="register" class="w-full btn-primary">Registrarse</button>
                </form>
            </div>

            <!-- Formulario de Inicio de Sesión -->
            <div class="card p-6">
                <h2 class="text-2xl font-semibold mb-4 text-gray-800">Iniciar Sesión</h2>
                <form action="" method="POST" class="space-y-4">
                    <div>
                        <label for="log_username" class="block text-gray-700 font-medium mb-1">Usuario:</label>
                        <input type="text" id="log_username" name="username" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" required>
                    </div>
                    <div>
                        <label for="log_password" class="block text-gray-700 font-medium mb-1">Contraseña:</label>
                        <input type="password" id="log_password" name="password" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" required>
                    </div>
                    <button type="submit" name="login" class="w-full btn-primary">Entrar</button>
                </form>
            </div>
        </div>
    <?php else: ?>
        <!-- Formulario para crear un ticket (visible solo si se ha iniciado sesión) -->
        <div class="card p-6 mb-8">
            <h2 class="text-2xl font-semibold mb-4 text-gray-800">Crear Nuevo Ticket</h2>
            <form action="" method="POST" class="space-y-4">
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
                    <select id="priority" name="priority" class="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="baja">Baja</option>
                        <option value="media" selected>Media</option>
                        <option value="alta">Alta</option>
                    </select>
                </div>
                <button type="submit" name="create_ticket" class="btn-primary">Enviar Ticket</button>
            </form>
        </div>

        <!-- Lista de tickets -->
        <div class="card p-6">
            <h2 class="text-2xl font-semibold mb-4 text-gray-800"><?= $_SESSION['role'] == 'admin' ? 'Todos los Tickets' : 'Mis Tickets' ?></h2>
            <?php if (empty($tickets)): ?>
                <p class="text-gray-500">No hay tickets para mostrar.</p>
            <?php else: ?>
                <div class="space-y-6">
                    <?php foreach ($tickets as $ticket): ?>
                        <div class="border p-6 rounded-lg shadow-sm">
                            <div class="flex justify-between items-start mb-2">
                                <div>
                                    <h3 class="text-xl font-bold text-gray-900"><?= htmlspecialchars($ticket['subject']) ?></h3>
                                    <p class="text-sm text-gray-500">Creado por: <?= htmlspecialchars($ticket['user_name'] ?? 'N/A') ?></p>
                                </div>
                                <div class="text-right">
                                    <span class="inline-block px-3 py-1 text-sm font-semibold rounded-full capitalize
                                        <?= $ticket['status'] == 'abierto' ? 'bg-yellow-200 text-yellow-800' : '' ?>
                                        <?= $ticket['status'] == 'en progreso' ? 'bg-blue-200 text-blue-800' : '' ?>
                                        <?= $ticket['status'] == 'cerrado' ? 'bg-green-200 text-green-800' : '' ?>">
                                        <?= htmlspecialchars($ticket['status']) ?>
                                    </span>
                                </div>
                            </div>
                            <p class="text-gray-700 mb-4"><?= nl2br(htmlspecialchars($ticket['description'])) ?></p>
                            <div class="flex justify-between text-sm text-gray-600 mb-2">
                                <p><span class="font-semibold">Prioridad:</span>
                                    <span class="capitalize
                                        <?= $ticket['priority'] == 'baja' ? 'text-green-600' : '' ?>
                                        <?= $ticket['priority'] == 'media' ? 'text-yellow-600' : '' ?>
                                        <?= $ticket['priority'] == 'alta' ? 'text-red-600' : '' ?>">
                                        <?= htmlspecialchars($ticket['priority']) ?>
                                    </span>
                                </p>
                                <?php if (isset($ticket['assigned_name'])): ?>
                                    <p><span class="font-semibold">Asignado a:</span> <?= htmlspecialchars($ticket['assigned_name']) ?></p>
                                <?php else: ?>
                                    <p><span class="font-semibold">Asignado a:</span> <span class="text-gray-400">Sin asignar</span></p>
                                <?php endif; ?>
                            </div>
                            <div class="text-xs text-gray-400">
                                <p>Creado en: <?= htmlspecialchars($ticket['created_at']) ?></p>
                                <p>Última actualización: <?= htmlspecialchars($ticket['updated_at'] ?? 'N/A') ?></p>
                            </div>

                            <?php if ($_SESSION['role'] == 'admin'): ?>
                                <hr class="my-4">
                                <h4 class="font-semibold mb-2">Administrar Ticket</h4>
                                <form action="" method="POST" class="space-y-2">
                                    <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
                                    <div class="flex items-center space-x-2">
                                        <label for="admin_subject_<?= $ticket['id'] ?>" class="font-medium">Asunto:</label>
                                        <input type="text" id="admin_subject_<?= $ticket['id'] ?>" name="subject" value="<?= htmlspecialchars($ticket['subject']) ?>" class="flex-grow px-2 py-1 border rounded" required>
                                    </div>
                                    <div class="flex items-center space-x-2">
                                        <label for="admin_description_<?= $ticket['id'] ?>" class="font-medium">Descripción:</label>
                                        <textarea id="admin_description_<?= $ticket['id'] ?>" name="description" rows="2" class="flex-grow px-2 py-1 border rounded" required><?= htmlspecialchars($ticket['description']) ?></textarea>
                                    </div>
                                    <div class="flex items-center space-x-4">
                                        <div>
                                            <label for="status_<?= $ticket['id'] ?>" class="font-medium">Estado:</label>
                                            <select id="status_<?= $ticket['id'] ?>" name="status" class="px-2 py-1 border rounded">
                                                <option value="abierto" <?= $ticket['status'] == 'abierto' ? 'selected' : '' ?>>Abierto</option>
                                                <option value="en progreso" <?= $ticket['status'] == 'en progreso' ? 'selected' : '' ?>>En progreso</option>
                                                <option value="cerrado" <?= $ticket['status'] == 'cerrado' ? 'selected' : '' ?>>Cerrado</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label for="priority_<?= $ticket['id'] ?>" class="font-medium">Prioridad:</label>
                                            <select id="priority_<?= $ticket['id'] ?>" name="priority" class="px-2 py-1 border rounded">
                                                <option value="baja" <?= $ticket['priority'] == 'baja' ? 'selected' : '' ?>>Baja</option>
                                                <option value="media" <?= $ticket['priority'] == 'media' ? 'selected' : '' ?>>Media</option>
                                                <option value="alta" <?= $ticket['priority'] == 'alta' ? 'selected' : '' ?>>Alta</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label for="assigned_to_<?= $ticket['id'] ?>" class="font-medium">Asignar a:</label>
                                            <select id="assigned_to_<?= $ticket['id'] ?>" name="assigned_to" class="px-2 py-1 border rounded">
                                                <option value="">Sin asignar</option>
                                                <?php foreach ($users as $user): ?>
                                                    <option value="<?= $user['id'] ?>" <?= $ticket['assigned_to'] == $user['id'] ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($user['username']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="flex space-x-2 mt-4">
                                        <button type="submit" name="update_ticket" class="btn-primary py-1 px-4 text-sm">Actualizar</button>
                                        <a href="?delete_ticket_id=<?= $ticket['id'] ?>" class="btn-secondary py-1 px-4 text-sm" onclick="return confirm('¿Estás seguro de que quieres eliminar este ticket?');">Eliminar</a>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

</body>
</html>
