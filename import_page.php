<?php
declare(strict_types=1);

/** Разбор PDF и запись учебника. Вызывается из admin.php после входа и проверки CSRF. */
function adminHandleImport(string $action): never
{
    set_time_limit(180);
    if ($action === 'import_book') {
        adminConfirmImport();
    }
    adminParseUpload();
}

function adminParseUpload(): never
{
    $bookId = adminInt($_POST['book_id'] ?? null);
    $bookTitle = trim((string)($_POST['book_title'] ?? ''));
    $titleSample = trim((string)($_POST['title_sample'] ?? ''));
    $questionSample = trim((string)($_POST['question_sample'] ?? ''));
    $textSample = trim((string)($_POST['text_sample'] ?? ''));
    $pages = trim((string)($_POST['pages'] ?? ''));
    $_SESSION['import_form'] = [
        'book_id' => $bookId > 0 ? (string)$bookId : '',
        'book_title' => $bookTitle,
        'title_sample' => $titleSample,
        'question_sample' => $questionSample,
        'text_sample' => $textSample,
        'pages' => $pages,
    ];
    $pdf = null;
    try {
        if ($bookId < 1) {
            throw new TextbookParseException('Укажите положительный номер книги.');
        }
        if ($bookTitle === '' || mb_strlen($bookTitle) > 255) {
            throw new TextbookParseException('Укажите название учебника не длиннее 255 символов.');
        }
        foreach (['заголовка' => $titleSample, 'вопроса' => $questionSample, 'текста' => $textSample] as $label => $sample) {
            if (mb_strlen($sample) < 3 || mb_strlen($sample) > 500) {
                throw new TextbookParseException("Пример {$label} должен быть от 3 до 500 символов.");
            }
        }
        if (mb_strlen($pages) > 40) {
            throw new TextbookParseException('Диапазон страниц слишком длинный.');
        }
        $pdf = adminStoreUpload();
        $lines = (new PdfExtractor())->extract($pdf, $pages !== '' ? $pages : null);
        $parsed = (new TextbookParser())->convert($lines, $titleSample, $questionSample, $textSample, $bookId);
        if (!empty($_SESSION['import_token']) && is_string($_SESSION['import_token'])) {
            ImportDraft::delete($_SESSION['import_token']);
        }
        $_SESSION['import_token'] = ImportDraft::store([
            'book_id' => $bookId,
            'book_title' => $bookTitle,
            'pages' => $pages,
            'paragraphs' => $parsed['rows'],
            'report' => $parsed['report'],
        ]);
        adminFlash('ok', 'PDF разобран. Проверьте параграфы и только потом загружайте в базу.');
        adminRedirect('section=import&n=1');
    } catch (TextbookParseException $error) {
        adminFlash('err', $error->getMessage());
        adminRedirect('section=import');
    } catch (Throwable $error) {
        logException('Админка: разбор PDF', $error);
        adminFlash('err', 'Не удалось разобрать PDF.');
        adminRedirect('section=import');
    } finally {
        if (is_string($pdf) && is_file($pdf)) {
            @unlink($pdf);
        }
    }
}

function adminStoreUpload(): string
{
    $file = $_FILES['pdf'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new TextbookParseException('Выберите PDF-файл.');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 64 * 1024 * 1024) {
        throw new TextbookParseException('PDF должен быть не больше 64 МБ.');
    }
    $name = strtolower((string)($file['name'] ?? ''));
    if (!str_ends_with($name, '.pdf')) {
        throw new TextbookParseException('Нужен файл с расширением .pdf.');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    $head = (string)file_get_contents($tmp, false, null, 0, 5);
    if ($head !== '%PDF-') {
        throw new TextbookParseException('Файл не похож на PDF.');
    }
    $path = tempnam(sys_get_temp_dir(), 'maxbot-upload-');
    if ($path === false || !move_uploaded_file($tmp, $path)) {
        throw new TextbookParseException('Не удалось сохранить загруженный файл.');
    }
    return $path;
}

function adminConfirmImport(): never
{
    $token = $_SESSION['import_token'] ?? '';
    $draft = is_string($token) ? ImportDraft::load($token) : null;
    if ($draft === null) {
        adminFlash('err', 'Разбор устарел. Загрузите PDF ещё раз.');
        adminRedirect('section=import');
    }
    try {
        $importer = new BookImporter(db());
        $importer->import(
            (int)$draft['book_id'],
            (string)$draft['book_title'],
            is_array($draft['paragraphs'] ?? null) ? $draft['paragraphs'] : [],
            ($_POST['replace'] ?? '') === '1'
        );
    } catch (BookImportException $error) {
        adminFlash('err', $error->getMessage());
        adminRedirect('section=import&n=1');
    } catch (Throwable $error) {
        logException('Админка: запись книги', $error);
        adminFlash('err', 'Не удалось записать книгу. Изменения отменены.');
        adminRedirect('section=import&n=1');
    }
    ImportDraft::delete($token);
    unset($_SESSION['import_token']);
    foreach (glob(sys_get_temp_dir() . '/maxbot_books_*.json') ?: [] as $cache) {
        @unlink($cache);
    }
    $count = is_array($draft['paragraphs'] ?? null) ? count($draft['paragraphs']) : 0;
    adminFlash('ok', 'Книга «' . $draft['book_title'] . '» записана: ' . $count . ' параграфов.');
    adminRedirect('section=paragraphs&book=' . (int)$draft['book_id']);
}

function adminRenderImport(): void
{
    $token = $_SESSION['import_token'] ?? '';
    $draft = is_string($token) ? ImportDraft::load($token) : null;
    $number = adminInt($_GET['n'] ?? null);
    if ($draft !== null && $number > 0) {
        adminRenderImportPreview($draft, $number);
        return;
    }
    adminRenderImportForm();
}

function adminRenderImportForm(): void
{
    $form = $_SESSION['import_form'] ?? [];
    if (!is_array($form)) {
        $form = [];
    }
    $value = static function (string $key) use ($form): string {
        $item = $form[$key] ?? '';
        return is_string($item) || is_int($item) ? (string)$item : '';
    };
    $html = adminFlashHtml();
    $html .= '<div class="card"><h1>Загрузка учебника</h1>'
        . '<p class="muted">PDF с текстовым слоем, не скан. Три примера копируются из файла: заголовок параграфа, вопрос из блока вопросов и кусок основного текста. По ним определяются стили. Скан без распознавания не подойдёт.</p>'
        . '<form method="post" action="admin.php" enctype="multipart/form-data">'
        . adminCsrfField()
        . '<input type="hidden" name="action" value="parse_pdf">'
        . '<input type="hidden" name="MAX_FILE_SIZE" value="' . (64 * 1024 * 1024) . '">'
        . '<label for="pdf">Файл PDF</label>'
        . '<input id="pdf" name="pdf" type="file" accept="application/pdf,.pdf" required>'
        . '<label for="book_title">Название учебника</label>'
        . '<input id="book_title" name="book_title" type="text" maxlength="255" required value="' . adminEscape($value('book_title')) . '">'
        . '<label for="book_id">Номер книги</label>'
        . '<input id="book_id" name="book_id" type="number" min="1" step="1" required value="' . adminEscape($value('book_id')) . '">'
        . '<p class="muted">Это books.id: тот же номер, по которому бот выбирает учебник. Параграфы нумеруются с 1 по порядку записей, а номер § остаётся в заголовке.</p>'
        . '<label for="title_sample">Пример заголовка</label>'
        . '<textarea id="title_sample" name="title_sample" maxlength="500" required>' . adminEscape($value('title_sample')) . '</textarea>'
        . '<label for="question_sample">Пример вопроса</label>'
        . '<textarea id="question_sample" name="question_sample" maxlength="500" required>' . adminEscape($value('question_sample')) . '</textarea>'
        . '<label for="text_sample">Пример основного текста</label>'
        . '<textarea id="text_sample" name="text_sample" maxlength="500" required>' . adminEscape($value('text_sample')) . '</textarea>'
        . '<label for="pages">Страницы, если нужен не весь файл</label>'
        . '<input id="pages" name="pages" type="text" maxlength="40" placeholder="6-16 или 1,3,5-10" value="' . adminEscape($value('pages')) . '">'
        . '<div class="row"><button class="primary" type="submit">Разобрать</button></div>'
        . '</form></div>';
    adminRenderShell('Загрузка учебника', $html, true);
}

/** @param array<string,mixed> $draft */
function adminRenderImportPreview(array $draft, int $number): void
{
    $paragraphs = is_array($draft['paragraphs'] ?? null) ? array_values($draft['paragraphs']) : [];
    $total = count($paragraphs);
    if ($total === 0) {
        adminRenderImportForm();
        return;
    }
    $number = min($total, max(1, $number));
    $paragraph = $paragraphs[$number - 1];
    if (!is_array($paragraph)) {
        adminRenderImportForm();
        return;
    }
    $report = is_array($draft['report'] ?? null) ? $draft['report'] : [];
    $bookId = (int)($draft['book_id'] ?? 0);
    $exists = false;
    $currentTitle = null;
    try {
        $importer = new BookImporter(db());
        $exists = $importer->exists($bookId);
        $currentTitle = $exists ? $importer->title($bookId) : null;
    } catch (Throwable $error) {
        logException('Админка: проверка номера книги', $error);
    }

    $html = adminFlashHtml();
    $html .= '<div class="card"><h1>' . adminEscape((string)($draft['book_title'] ?? '')) . '</h1>'
        . '<p class="muted">Книга № ' . $bookId . '. В базу ещё ничего не записано.</p>'
        . '<div class="stats">'
        . '<span class="stat">Параграфов: ' . (int)($report['paragraphs'] ?? $total) . '</span>'
        . '<span class="stat">Подзаголовков: ' . (int)($report['parts'] ?? 0) . '</span>'
        . '<span class="stat">Вопросов: ' . (int)($report['questions'] ?? 0) . '</span>'
        . '</div>';
    $html .= adminImportFlags($report);
    foreach ($report['warnings'] ?? [] as $warning) {
        if (is_string($warning) && $warning !== '') {
            $html .= '<p class="flag">' . adminEscape($warning) . '</p>';
        }
    }
    if ($exists) {
        $html .= '<p class="flag">Книга № ' . $bookId . ' уже есть'
            . ($currentTitle !== null ? ' («' . adminEscape($currentTitle) . '»)' : '')
            . '. Замена удалит её параграфы и сгенерированные пересказы, ответы и тезисы.</p>';
    }
    $html .= '</div>';

    $html .= '<div class="card"><div class="row" style="margin-top:0">';
    if ($number > 1) {
        $html .= '<a class="btn ghost" href="admin.php?section=import&amp;n=' . ($number - 1) . '">Назад</a>';
    }
    $html .= '<span>Параграф ' . $number . ' из ' . $total . '</span>';
    if ($number < $total) {
        $html .= '<a class="btn ghost" href="admin.php?section=import&amp;n=' . ($number + 1) . '">Дальше</a>';
    }
    $html .= '</div><h2>' . adminEscape((string)($paragraph['title'] ?? '')) . '</h2>'
        . '<p class="muted">В боте этот текст открывается номером ' . (int)($paragraph['paragraph_id'] ?? $number) . '.</p>';
    $parts = is_array($paragraph['parts'] ?? null) ? $paragraph['parts'] : [];
    if (!$parts) {
        $html .= '<p class="flag">Нет частей текста.</p>';
    }
    foreach ($parts as $part) {
        if (!is_array($part)) {
            continue;
        }
        $partTitle = trim((string)($part['title'] ?? ''));
        $partText = (string)($part['text'] ?? '');
        $html .= '<h3>' . adminEscape($partTitle !== '' ? $partTitle : 'Текст до подзаголовка') . '</h3>';
        if (trim($partText) === '') {
            $html .= '<p class="flag">У этого подзаголовка нет текста.</p>';
        } else {
            $html .= '<p class="preview-text">' . adminEscape($partText) . '</p>';
        }
    }
    $questions = is_array($paragraph['questions'] ?? null) ? $paragraph['questions'] : [];
    $html .= '<h3>Вопросы</h3>';
    if (!$questions) {
        $html .= '<p class="flag">Нет вопросов.</p>';
    } else {
        $html .= '<ol class="plain">';
        foreach ($questions as $question) {
            $html .= '<li>' . adminEscape((string)$question) . '</li>';
        }
        $html .= '</ol>';
    }
    $html .= '</div>';

    $html .= '<div class="card"><form method="post" action="admin.php">'
        . adminCsrfField()
        . '<input type="hidden" name="action" value="import_book">';
    if ($exists) {
        $html .= '<label class="check"><input type="checkbox" name="replace" value="1"> Заменить существующую книгу № ' . $bookId . '</label>';
    }
    $html .= '<div class="row"><button class="primary" type="submit">Загрузить в базу</button>'
        . '<a class="btn ghost" href="admin.php?section=import">Разобрать другой файл</a></div>'
        . '</form></div>';
    adminRenderShell('Проверка учебника', $html, true);
}

/** @param array<string,mixed> $report */
function adminImportFlags(array $report): string
{
    $html = '';
    $emptyQuestions = [];
    foreach ($report['paragraphs_without_questions'] ?? [] as $id) {
        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            $emptyQuestions[] = (int)$id;
        }
    }
    $emptyParts = [];
    foreach ($report['paragraphs_without_parts'] ?? [] as $id) {
        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            $emptyParts[] = (int)$id;
        }
    }
    if ($emptyQuestions) {
        $html .= '<p class="flag">Параграфы без вопросов: № ' . adminEscape(implode(', № ', array_map(
            static fn(int $id): string => (string)$id,
            $emptyQuestions
        ))) . '.</p>';
    }
    if ($emptyParts) {
        $html .= '<p class="flag">Параграфы без текста: № ' . adminEscape(implode(', № ', array_map(
            static fn(int $id): string => (string)$id,
            $emptyParts
        ))) . '.</p>';
    }
    $bare = 0;
    foreach ($report['parts_without_text'] ?? [] as $part) {
        if (is_array($part)) {
            $bare++;
        }
    }
    if ($bare > 0) {
        $html .= '<p class="flag">Подзаголовков без текста: ' . $bare . '.</p>';
    }
    return $html;
}
