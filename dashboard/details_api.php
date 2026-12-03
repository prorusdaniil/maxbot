<?php
declare(strict_types=1);

/**
 * JSON-эндпоинт правки LLM-данных (пересказ, тезисы, ответы) для дашборда.
 * Сессия, CSRF и обработка ошибок — в api_boot.php, логика — в DetailsRepo.
 */
require __DIR__ . '/api_boot.php';

apiRun('Дашборд: ошибка правки LLM-данных', function (array $in, string $action): never {
    $details = DetailsRepo::fromEnv();
    $bookId = (int)($in['book_id'] ?? 0);

    switch ($action) {
        case 'list_books':
            reply(['books' => BooksRepo::fromEnv()->listBooks()]);

        case 'get_paragraphs':
            BooksRepo::fromEnv()->getBook($bookId) !== null || fail('Книга не найдена.', 404);
            reply(['paragraphs' => $details->listParagraphs($bookId)]);

        case 'get_details':
            reply(['details' => $details->get($bookId, (int)($in['paragraph_id'] ?? 0))]);

        case 'save_details':
            $saved = $details->save(
                $bookId,
                (int)($in['paragraph_id'] ?? 0),
                (string)($in['summary'] ?? ''),
                $in['main_points'] ?? [],
                $in['answers'] ?? []
            );
            reply(['saved' => $saved]);

        case 'delete_details':
            $details->delete($bookId, (int)($in['paragraph_id'] ?? 0));
            reply(['ok' => true]);

        default:
            fail('Неизвестное действие.', 400);
    }
});
