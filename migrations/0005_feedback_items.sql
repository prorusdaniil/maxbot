-- Отзывы пользователей: запросы фич, баги и мнения вместо свободного текста.
--   feedback_items    — канонические записи (фича или баг) с весом = числу уникальных голосов;
--   feedback_inbox    — сырые тексты от пользователей, ждут пакетной классификации (processed = 0);
--   feedback_votes    — по одному голосу пользователя за запись (PRIMARY KEY item_id + user_id);
--   feedback_opinions — оценки «хорошо/плохо» (+1/-1), без участия LLM.
-- Старые отзывы из feedback переносятся в inbox с kind = 'unknown'; тип определит классификатор. Затем feedback удаляется.
-- Везде явный AUTO_INCREMENT (см. 0004).

CREATE TABLE IF NOT EXISTS `feedback_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` enum('feature','bug') COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `weight` int(11) NOT NULL DEFAULT 0,
  `status` enum('open','in_progress','closed','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `pr_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `closed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `kind_status_weight` (`kind`,`status`,`weight`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feedback_inbox` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) NOT NULL,
  `user_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `kind` enum('feature','bug','unknown') COLLATE utf8mb4_unicode_ci NOT NULL,
  `text` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `processed` tinyint(1) NOT NULL DEFAULT 0,
  `item_id` int(11) DEFAULT NULL,
  `attempts` tinyint(4) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `processed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `processed_created` (`processed`,`created_at`),
  KEY `user_created` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feedback_votes` (
  `item_id` int(11) NOT NULL,
  `user_id` bigint(20) NOT NULL,
  `inbox_id` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`item_id`,`user_id`),
  KEY `user_created` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feedback_opinions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) NOT NULL,
  `rating` tinyint(4) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `user_created` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Перенос старых отзывов (защита от повторного запуска после частичного сбоя: только в пустой inbox).
INSERT INTO `feedback_inbox` (`user_id`, `user_name`, `kind`, `text`, `processed`, `created_at`)
SELECT `user_id`, `user_name`, 'unknown', `text`, 0, `created_at` FROM `feedback`
WHERE NOT EXISTS (SELECT 1 FROM `feedback_inbox`);

DROP TABLE IF EXISTS `feedback`;
