-- Администраторы дашборда. password_hash — bcrypt.
CREATE TABLE IF NOT EXISTS `admins` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `login` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `login` (`login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Неудачные попытки входа (ограничение перебора по IP и логину).
CREATE TABLE IF NOT EXISTS `admin_login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `login` varchar(64) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ip_created` (`ip`,`created_at`),
  KEY `login_created` (`login`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Первые администраторы: пароль временный, при первом входе его нужно сменить.
INSERT INTO `admins` (`login`, `password_hash`, `must_change_password`, `created_at`)
SELECT 'admin', '$2y$12$wPRgAUXe963JaG5l3/5ehu9Pa29x6D5HRPyNU0PA5M.Pd6kOpCpC2', 1, NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `admins` WHERE `login` = 'admin');

INSERT INTO `admins` (`login`, `password_hash`, `must_change_password`, `created_at`)
SELECT 'mrjohn', '$2y$12$ttnyw9bkXrjSL74YGBI9XuFA1XarUQAbV/.5Y2y85PRTPNWVQ27ki', 1, NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `admins` WHERE `login` = 'mrjohn');
