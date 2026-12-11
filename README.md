# MAX-бот для пересказа параграфов

Сервер бота работает в Docker (PHP 8.3 + Apache). База данных MySQL/MariaDB внешняя, в контейнер не входит.

## Установка

1. Скопируйте `.env.example` в `.env` и заполните:
   - `MAX_BOT_TOKEN` — токен бота MAX;
   - `MAX_WEBHOOK_SECRET` — секрет вебхука (символы A-Z, a-z, 0-9, `_`, `-`);
   - `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` — доступ к удалённой базе данных;
   - ключ ИИ: `DEEPSEEK_API_KEY`;
   - необязательно `LOG_LEVEL` (`DEBUG`, `INFO`, `WARNING`, `ERROR`; по умолчанию `ERROR`).

Бизнес-логика отделена от кода: промпты — в `prompts/*.txt`, меню бота — в `config/menu.php`,
нейросеть — в `src/Llm/` (интерфейс `LlmClient` и реализация `DeepSeekClient`).
Формат строки лога: `время УРОВЕНЬ user=<id MAX> username=<имя> сообщение`.
Статистика использования пишется в таблицу `stats` (`created_at`, `user_id`, `user_name`, `book_id`, `paragraph_id`, `feature`, `input_tokens`, `cached_tokens`, `output_tokens`); отключается `STATS_ENABLED=false`.

## Запуск сервера

```
docker compose up -d --build
```

Сервер слушает порт `8080` (`http://localhost:8080/webhook.php`). Логи бота пишутся в `logs/bot.log`.
Остановка: `docker compose down`.

## Прописать вебхук в MAX

MAX принимает вебхук только по HTTPS на порту 443, поэтому опубликуйте сервер на своём домене
(например, через nginx/Caddy с TLS-сертификатом, проксирующий на порт `8080`). Затем выполните:

```
docker compose exec bot php set_webhook.php --url=https://<домен>/webhook.php
```

Проверить подписку:

```
docker compose exec bot php set_webhook.php --list
```

Удалить подписку:

```
docker compose exec bot php set_webhook.php --delete=https://<домен>/webhook.php
```

## Размещение на внешнем хостинге по FTP

Требования к хостингу: Apache с поддержкой `.htaccess` (`AllowOverride`), PHP 8.1+ с расширениями
`curl`, `mbstring`, `pdo_mysql`, HTTPS-домен.

1. Заполните `.env` локально (см. «Установка»).
2. Подключитесь к хостингу по FTP/SFTP (FileZilla, WinSCP и т. п.) и загрузите в папку сайта
   (например, `public_html/maxbot/`):
   - `webhook.php`, `api.php`, `set_webhook.php`, `generate_details.php`;
   - папки `src/`, `certs/`, `dashboard/`, `migrations/` и `bin/`;
   - `.htaccess` и `.env` (скрытые файлы: включите в FTP-клиенте показ скрытых файлов);
   - пустую папку `logs/` вместе с `logs/.htaccess`, права на запись для PHP (`755` или `775`).

   Не загружайте `.git/`, `tests/`, `http/`, `Dockerfile`, `docker-compose.yml`, `.dockerignore`.
3. Проверьте, что `https://<домен>/<путь>/.env` отдаёт `403`/`404`, а не содержимое файла.
   Если файл открывается, `.htaccess` не работает: включите `AllowOverride` у хостинга.
4. Пропишите вебхук (см. выше). Если на хостинге нет SSH, выполните команду со своего компьютера
   с тем же `.env` — ей нужен только доступ к MAX API:

   ```
   docker compose run --rm bot php set_webhook.php --url=https://<домен>/<путь>/webhook.php
   ```

   Адрес вебхука должен вести на загруженный `webhook.php`.
5. При обновлении бота заново загрузите изменённые файлы; `.env` перезаписывайте только при
   изменении настроек.


## Дашборд (`/dashboard/`)

Закрытая админка: статистика, отзывы, профиль. Страницы добавляются в реестр `dashboard/pages.php`
(одна строка) плюс файл в `dashboard/pages/`. Вход по логину и паролю из таблицы `admins`
(bcrypt, ограничение перебора по IP и логину в БД, CSRF, сессионная cookie `HttpOnly`/`Secure`/`SameSite=Strict`).

- Миграция `0003_admins.sql` создаёт администраторов `admin` и `mrjohn` с временным паролем:
  при первом входе их заставляют сменить пароль (страница «Профиль»). Войдите и смените пароль сразу после деплоя.
- Правила нового пароля: от 12 до 72 байт; не менее трёх видов символов либо от 16 символов;
  без логина, частых паролей и последовательностей.
- Новый администратор добавляется SQL-запросом на хостинге (скрипта создания нет):

  ```sql
  INSERT INTO admins (login, password_hash, must_change_password, created_at)
  VALUES ('login', '<bcrypt-хеш>', 1, NOW());
  ```

  Хеш: `php -r 'echo password_hash("временный_пароль", PASSWORD_DEFAULT);'`.

### Книги (`?page=books`)

CRUD книг, параграфов, частей и вопросов (серверный слой `src/BooksRepo.php`, JSON-эндпоинт `dashboard/books_api.php`;
`api.php` и его `X-API-Key` дашборд не использует). Параграфы листаются кнопками ← →, правки пишутся кнопкой «Сохранить».

«Загрузить PDF» разбирает учебник по трём образцам (заголовок, вопрос, основной текст) — порт `Конвертер_PDF_в_CSV.py`
(`src/Pdf/`). Результат открывается в том же редакторе как черновик; «Применить всё в базу» пишет книгу одной транзакцией.
Движок выбирается автоматически и показан на странице: `mutool`/`pdftohtml` (если есть на сервере), иначе чистый PHP
(`lib/pdfparser`, smalot/pdfparser, LGPL-3.0; цвет текста в этом режиме не определяется). Нужен текстовый PDF, не скан.
После любой записи сбрасывается файловый кэш списков книг бота.

### Пересказы и ответы (`?page=details`)

Правка LLM-данных `paragraph_details` (то, что заполняет `generate_details.php`): выбор книги → параграфа, затем пересказ,
тезисы (markdown, тезисы разделяются пустой строкой) и ответы на вопросы (список, вопросы параграфа показаны рядом).
Слой `src/DetailsRepo.php`, эндпоинт `dashboard/details_api.php`. Если все поля очистить, запись удаляется и скрипт
сгенерирует её заново. Страница доступна всем администраторам.

### Случайные факты (`?page=facts`)

CRUD таблицы `local_celebrities` (`src/FactsRepo.php`, `dashboard/facts_api.php`) с поиском, фильтром по категории и
импортом из CSV (UTF-8, заголовок `category,subcategory,name,years,known_for,fact,tags`, разделитель «,» или «;»).
Импорт идёт одной транзакцией — при ошибке в любой строке откатывается весь файл; режим «заменить» сначала очищает таблицу.

Общие части дашборда с JSON-API: `dashboard/api_boot.php` (сессия, CSRF, ошибки), `dashboard/assets/dash.js`
(`call`, `flash`, `Repeater`), `dashboard/partials/` (`repeater.php`, `selectors.php`, `ui.php`).

## Миграции базы данных

Схема БД описана файлами `migrations/NNNN_name.sql` (совместимо с MariaDB 10.2; выражения разделяются `;`,
триггеры и процедуры не поддерживаются). Применённые миграции учитываются в таблице `schema_migrations`
вместе с контрольной суммой — **применённые файлы не редактируйте, добавляйте новые**. Миграции пишите идемпотентными
(`IF NOT EXISTS`).

```
php bin/migrate.php            # применить новые миграции
php bin/migrate.php --status   # показать состояние
php bin/migrate.php --dry-run  # ничего не применять
```

Раннер работает только из командной строки (из веба отдаёт 404); каталоги `bin/` и `migrations/` закрыты `.htaccess`.
В post-deploy скрипт хостинга добавьте после удаления файлов из `.deployignore`:

```
cd <папка_сайта> && php bin/migrate.php || exit 1
```

Проверьте, что `php -v` в этом окружении показывает `(cli)`; на Plesk CLI-бинарь обычно лежит в
`/opt/plesk/php/8.3/bin/php`. После деплоя убедитесь, что `/migrations/0001_baseline.sql`, `/bin/migrate.php`,
`/dashboard/pages/stats.php` отдают `403`/`404`.

## API книг (`api.php`)

Бот берёт данные книг из собственного `api.php` (`APP_URL` или адрес определяется по запросу вебхука;
явные `BOOK_API_URL`, `BOOKS_API_URL`, `RANDOM_FACT_API_URL` приоритетнее). Чтение открыто, запись
(POST/PUT/DELETE) требует заголовок `X-API-Key`, равный `API_KEY` из `.env`.

## Обратная связь: фичи, баги, мнения

Меню «Обратная связь» в боте: «Мне не хватает в боте», «Работает неправильно», «Просто хочу оценить».

- Пользователь видит топ открытых записей нужного типа плюс пару случайных и может поддержать запись (+1) или
  написать своё. Один голос на запись на пользователя (PRIMARY KEY в `feedback_votes`), плюс общий лимит обращений
  `FEEDBACK_DAILY_LIMIT` в сутки и пауза `FEEDBACK_COOLDOWN` секунд.
- Новый текст сохраняется в `feedback_inbox` (`processed = 0`) без вызова LLM. Оценки 👍/👎 — в `feedback_opinions`.
- Пакетный разбор запускается по cron, например раз в сутки: `php bin/classify_feedback.php [--limit=100] [--dry-run]`.
  Один вызов LLM на пачку: дубликаты сливаются в существующую запись или в одну новую, вес = число уникальных
  голосов. Ответ с ошибкой оставляет строки в очереди, после 3 попыток они закрываются без записи.
- Старые отзывы перенесены миграцией 0005 в очередь с типом `unknown`, их тип (и «мнения» вроде «хороший бот»)
  определит первый запуск классификатора.

### API для ИИ-агента

Закрыто отдельным ключом `FEEDBACK_API_KEY` (заголовок `X-API-Key`, и для GET тоже):

- `GET /api.php/feedback/top[?kind=feature|bug][&claim=1]` — самая популярная открытая запись или `null`;
  `claim=1` переводит её в `in_progress`, чтобы не взять дважды.
- `POST /api.php/feedback/close` с телом `{"id": N, "pr_url": "..."}` — закрыть запись (повтор безопасен).

Агент кладёт в описание PR строку `Feedback-Id: N`; workflow `.github/workflows/close-feedback.yml` при merge
вызывает `close`. Нужны секреты репозитория `FEEDBACK_API_URL` (адрес `api.php`) и `FEEDBACK_API_KEY`.
