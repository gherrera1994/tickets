<?php
declare(strict_types=1);

// Requiere $conn (de bootstrap.php) y funciones (cargadas en index.php)
$message = '';
$message_type = '';
$show_register = isset($_GET['register']);

// Registro
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $message = "Por favor, completa todos los campos.";
        $message_type = "error";
    } else {
        $hashed = hashPassword($password);
        try {
            $stmt = $conn->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
            $stmt->bind_param("ss", $username, $hashed);
            $stmt->execute();
            $user_id = $stmt->insert_id;
            $stmt->close();

            // Rol por defecto: 'usuario'
            $rid = getRoleId('usuario');
            assignRole($user_id, $rid);
            logEvent($user_id, 'USER_REGISTER', 'User registered successfully.');

            $message = "¡Registro exitoso! Ya puedes iniciar sesión.";
            $message_type = "success";
            $show_register = false;

        } catch (mysqli_sql_exception $e) {
            if ((int)$e->getCode() === 1062) {
                $message = "El nombre de usuario ya existe. Por favor, elige otro.";
            } else {
                $message = "Error al registrar: " . $e->getMessage();
            }
            $message_type = "error";
        }
    }
}

// Login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $message = "Por favor, completa todos los campos.";
        $message_type = "error";
    } else {
        $stmt = $conn->prepare("SELECT id, username, password FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($user = $res->fetch_assoc()) {
            if (password_verify($password, $user['password'])) {
                $_SESSION['user_id']  = (int)$user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['roles']    = getUserRoles((int)$user['id']);
                logEvent((int)$user['id'], 'USER_LOGIN', 'User logged in.');
                header("Location: index.php");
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
?>

<div class="container mx-auto p-8 bg-white rounded-lg shadow-lg my-8">
    <h1 class="text-3xl font-bold text-center text-gray-800 mb-6">Sistema de Tickets</h1>

    <div class="flex justify-between items-center mb-6">
        <p class="text-lg text-gray-700"><?= $show_register ? 'Crea una cuenta para comenzar.' : 'Por favor, inicia sesión para continuar.' ?></p>
    </div>

    <?php if ($message): ?>
        <?php showMessage($message, $message_type); ?>
    <?php endif; ?>

    <?php if ($show_register): ?>
        <div class="bg-gray-50 p-6 rounded-lg shadow-sm max-w-md mx-auto">
            <h2 class="text-2xl font-semibold mb-4 text-gray-800">Registro</h2>
            <form action="?register" method="POST" class="space-y-4">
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
            <p class="mt-4 text-center text-gray-600">¿Ya tienes una cuenta? <a href="index.php" class="text-indigo-600 hover:underline">Iniciar Sesión</a></p>
        </div>
    <?php else: ?>
        <div class="bg-gray-50 p-6 rounded-lg shadow-sm max-w-md mx-auto">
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
            <p class="mt-4 text-center text-gray-600">¿No tienes una cuenta? <a href="?register" class="text-indigo-600 hover:underline">Regístrate</a></p>
        </div>
    <?php endif; ?>
</div>
