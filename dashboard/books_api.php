<?php
declare(strict_types=1);

/**
 * JSON-эндпоинт управления книгами для дашборда: сессия админа + CSRF в заголовке X-CSRF.
 * Вся логика — в BooksRepo и src/Pdf/*; здесь только разбор запроса и ответ.
 */
require __DIR__ . '/api_boot.php';
require_once __DIR__ . '/../src/Pdf/PdfBookParser.php';
require_once __DIR__ . '/../src/Pdf/PurePhpSource.php';
require_once __DIR__ . '/../src/Pdf/ExternalToolSource.php';

apiRun('Дашборд: ошибка управления книгами', function (array $in, string $action): never {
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
});
