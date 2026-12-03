-- Для старых таблиц stats, созданных до разделения токенов (MariaDB 10.2: ADD COLUMN IF NOT EXISTS).
ALTER TABLE `stats` ADD COLUMN IF NOT EXISTS `input_tokens` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `stats` ADD COLUMN IF NOT EXISTS `cached_tokens` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `stats` ADD COLUMN IF NOT EXISTS `output_tokens` int(11) NOT NULL DEFAULT 0;
