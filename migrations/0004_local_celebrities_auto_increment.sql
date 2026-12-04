-- В старой боевой таблице local_celebrities у id нет AUTO_INCREMENT (ошибка 1364 при вставке из дашборда).
-- Повторный запуск безопасен. Требует, чтобы id был ключом (PRIMARY KEY), как в 0001_baseline.sql.
ALTER TABLE `local_celebrities` MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;
