-- --------------------------------------------------------
-- Esquema de la base de datos para el sistema de tickets
-- --------------------------------------------------------

SET FOREIGN_KEY_CHECKS = 0;

-- Eliminar tablas si existen para evitar errores
DROP TABLE IF EXISTS `event_log`;
DROP TABLE IF EXISTS `documents`;
DROP TABLE IF EXISTS `user_roles`;
DROP TABLE IF EXISTS `tickets`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `roles`;

SET FOREIGN_KEY_CHECKS = 1;

-- Base de datos
CREATE DATABASE IF NOT EXISTS `tickets` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `tickets`;

-- Tabla para los roles de usuario
CREATE TABLE IF NOT EXISTS `roles` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `role_name` VARCHAR(50) NOT NULL UNIQUE,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insertar roles predeterminados
INSERT INTO `roles` (`role_name`) VALUES 
('admin'), 
('tecnico'), 
('usuario');

-- Tabla para los usuarios
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(191) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `deleted_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insertar usuarios predeterminados
-- Contraseña para 'admin', 'usuario_prueba' y 'tecnico_1' es 'password123'
INSERT IGNORE INTO `users` (`id`, `username`, `password`) VALUES
(1, 'admin', '$2y$10$wT/t/w7/N2Xp.9l.R7C65uW3Y6aK2jH.3N3c9.T6a.q.7W.X3n.5S'),
(2, 'usuario_prueba', '$2y$10$wT/t/w7/N2Xp.9l.R7C65uW3Y6aK2jH.3N3c9.T6a.q.7W.X3n.5S'),
(3, 'tecnico_1', '$2y$10$wT/t/w7/N2Xp.9l.R7C65uW3Y6aK2jH.3N3c9.T6a.q.7W.X3n.5S');

-- Tabla de relación entre usuarios y roles
CREATE TABLE IF NOT EXISTS `user_roles` (
  `user_id` INT(11) NOT NULL,
  `role_id` INT(11) NOT NULL,
  PRIMARY KEY (`user_id`, `role_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Asignar roles a los usuarios predeterminados
INSERT IGNORE INTO `user_roles` (`user_id`, `role_id`) VALUES
(1, (SELECT id FROM roles WHERE role_name = 'admin')),
(2, (SELECT id FROM roles WHERE role_name = 'usuario')),
(3, (SELECT id FROM roles WHERE role_name = 'tecnico'));

-- Tabla para los tickets
CREATE TABLE IF NOT EXISTS `tickets` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `subject` VARCHAR(255) NOT NULL,
  `description` TEXT,
  `status` ENUM('abierto', 'en progreso', 'cerrado') NOT NULL DEFAULT 'abierto',
  `priority` ENUM('baja', 'media', 'alta') NOT NULL DEFAULT 'media',
  `user_id` INT(11) NOT NULL,
  `assigned_to` INT(11) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`assigned_to`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tabla para los documentos y archivos adjuntos
CREATE TABLE IF NOT EXISTS `documents` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` INT(11) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `file_name` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`ticket_id`) REFERENCES `tickets`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tabla de registro de eventos (bitácora)
CREATE TABLE IF NOT EXISTS `event_log` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `event_type` VARCHAR(50) NOT NULL,
  `details` TEXT NULL DEFAULT NULL,
  `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
