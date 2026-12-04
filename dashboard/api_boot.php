<?php
declare(strict_types=1);

/**
 * Общий каркас JSON-эндпоинтов дашборда: сессия админа, must_change_password, POST, CSRF (X-CSRF),
 * разбор тела (JSON или multipart) и единое преобразование исключений в ответ.
 * Эндпоинт подключает файл и вызывает apiRun(), передавая обработчик действий.
 */
define('DASHBOARD_BOOT', true);
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $status = 422): never
{
    reply(['error' => $message], $status);
}

/**
 * @param callable(array $in, string $action): never $handler обработчик обязан завершиться через reply()/fail()
 */
function apiRun(string $errorLog, callable $handler): never
{
    try {
        $admin = AdminSession::current(new AdminAuth(db()));
        if ($admin === null) {
            fail('Сессия истекла, войдите заново.', 401);
        }
        if ($admin['must_change_password'] === 1) {
            fail('Сначала смените временный пароль.', 403);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            fail('Метод не поддерживается.', 405);
        }
        if (!AdminSession::csrfValid($_SERVER['HTTP_X_CSRF'] ?? null)) {
            fail('Сессия устарела, обновите страницу.', 403);
        }

        $isMultipart = str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data');
        $in = $isMultipart ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: []);
        if (!is_array($in)) {
            fail('Некорректный запрос.', 400);
        }
        $handler($in, (string)($in['action'] ?? ''));
    } catch (InvalidArgumentException $e) {
        fail($e->getMessage());
    } catch (Throwable $e) {
        logException($errorLog, $e);
        fail('Внутренняя ошибка сервера: ' . get_class($e) . ': ' . $e->getMessage(), 500);
    }
}
