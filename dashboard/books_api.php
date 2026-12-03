<?php
declare(strict_types=1);

/**
 * JSON-эндпоинт управления книгами для дашборда: сессия админа + CSRF в заголовке X-CSRF.
 * Вся логика — в BooksRepo и src/Pdf/*; здесь только разбор запроса и ответ.
 */
define('DASHBOARD_BOOT', true);
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../src/Pdf/PdfBookParser.php';
require_once __DIR__ . '/../src/Pdf/PurePhpSource.php';
require_once __DIR__ . '/../src/Pdf/ExternalToolSource.php';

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
    $action = (string)($in['action'] ?? '');
    $repo = BooksRepo::fromEnv();

    switch ($action) {
        case 'list_books':
            reply(['books' => $repo->listBooks(), 'engine' => PdfSources::pick()->name()]);

        case 'get_book':
            $book = $repo->getBook((int)($in['book_id'] ?? 0));
            $book !== null || fail('Книга не найдена.', 404);
            reply(['book' => $book, 'paragraphs' => $repo->getParagraphs($book['id'])]);

        case 'save_book':
            $id = (int)($in['id'] ?? 0);
            if ($id > 0) {
                $repo->renameBook($id, (string)($in['title'] ?? ''));
            } else {
                $id = $repo->createBook((string)($in['title'] ?? ''));
            }
            reply(['book' => $repo->getBook($id)]);

        case 'delete_book':
            $repo->deleteBook((int)($in['id'] ?? 0));
            reply(['ok' => true]);

        case 'save_paragraph':
            $bookId = (int)($in['book_id'] ?? 0);
            $repo->getBook($bookId) !== null || fail('Книга не найдена.', 404);
            $row = $in['paragraph'] ?? null;
            is_array($row) || fail('Нет данных параграфа.', 400);
            $id = $repo->saveParagraph($bookId, $row);
            reply(['id' => $id, 'paragraphs' => $repo->getParagraphs($bookId)]);

        case 'delete_paragraph':
            $bookId = (int)($in['book_id'] ?? 0);
            $repo->deleteParagraph($bookId, (int)($in['id'] ?? 0));
            reply(['paragraphs' => $repo->getParagraphs($bookId)]);

        case 'parse_pdf':
            set_time_limit(180);
            $file = $_FILES['pdf'] ?? null;
            if (!is_array($file) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                fail('Файл не загружен (проверьте размер: до ' . ini_get('upload_max_filesize') . ').');
            }
            $head = (string)file_get_contents($file['tmp_name'], false, null, 0, 1024);
            str_contains($head, '%PDF-') || fail('Это не PDF-файл.');
            $source = PdfSources::pick();
            try {
                $parser = new PdfBookParser($source->lines($file['tmp_name'], trim((string)($in['pages'] ?? '')) ?: null));
                $result = $parser->convert((string)($in['title_sample'] ?? ''), (string)($in['question_sample'] ?? ''), (string)($in['text_sample'] ?? ''));
            } finally {
                @unlink($file['tmp_name']);
            }
            $result['report']['engine'] = $source->name();
            reply($result);

        case 'import':
            $paragraphs = $in['paragraphs'] ?? null;
            is_array($paragraphs) || fail('Нет параграфов для импорта.', 400);
            $bookId = $repo->importBook((string)($in['title'] ?? ''), $paragraphs);
            reply(['book_id' => $bookId]);

        default:
            fail('Неизвестное действие.', 400);
    }
} catch (InvalidArgumentException $e) {
    fail($e->getMessage());
} catch (Throwable $e) {
    logException('Дашборд: ошибка управления книгами', $e);
    fail('Внутренняя ошибка сервера.', 500);
}
