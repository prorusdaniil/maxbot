<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/TextbookParser.php';
require_once dirname(__DIR__) . '/src/PdfExtractor.php';
require_once dirname(__DIR__) . '/src/BookImporter.php';
require_once dirname(__DIR__) . '/src/ImportDraft.php';

function runTextbookTests(): void
{
    check(
        'похожесть строк как в difflib',
        abs(TextbookParser::sequenceRatio('древниймир', 'древниймир') - 1.0) < 0.001
        && TextbookParser::sequenceRatio('abc', 'xyz') < 0.2
    );
    check('диапазон страниц', TextbookParser::selectedPages('1,3,5-7', 10) === [0, 2, 4, 5, 6]);
    $badPages = false;
    try {
        TextbookParser::selectedPages('1-99', 3);
    } catch (TextbookParseException) {
        $badPages = true;
    }
    check('диапазон вне PDF', $badPages);
    check('номер параграфа в заголовке', TextbookParser::normalizeTitle('§  11–12 Название') === '§ 11–12. Название');
    check('перенос слова', TextbookParser::joinFragments([['госу-', false], ['дарство', false]]) === 'государство');
    check('абзац не склеивает перенос', TextbookParser::joinFragments([['госу-', false], ['дарство', true]]) === "госу-\n\nдарство");

    $parsed = (new TextbookParser())->convert(textbookLines(), 'Древний мир', 'Что такое путь?', 'В глубокой древности', 4);
    $rows = $parsed['rows'];
    $report = $parsed['report'];
    check('два параграфа и номер книги', count($rows) === 2 && $rows[0]['book_id'] === 4 && $rows[0]['paragraph_id'] === 1 && $rows[1]['paragraph_id'] === 2);
    check('заголовок с номером параграфа', $rows[0]['title'] === '§ 1. Древний мир', $rows[0]['title']);
    check('второй заголовок', $rows[1]['title'] === '§ 2. Новый раздел', $rows[1]['title']);
    $titles = array_column($rows[0]['parts'], 'title');
    check('подзаголовок отдельной строкой и внутри строки', in_array('Путь из варяг', $titles, true) && in_array('1 Первые люди', $titles, true), json_encode($titles, JSON_UNESCAPED_UNICODE));
    $body = implode("\n", array_column($rows[0]['parts'], 'text'));
    check('основной текст и склейка переноса', str_contains($body, 'В глубокой древности') && str_contains($body, 'государство') && !str_contains($body, 'госу-'));
    check('вопросы из своего блока', $rows[0]['questions'] === ['Что такое путь?', 'Кто жил на этой земле?'], json_encode($rows[0]['questions'], JSON_UNESCAPED_UNICODE));
    check('статистика разбора', $report['paragraphs'] === 2 && $report['questions'] === 2 && $report['parts'] >= 2);
    check('блок вопросов распознан', $report['question_section_heading'] === 'Вопросы и задания', (string)$report['question_section_heading']);
    check('бот читает части параграфа', Books::parseParagraph([
        'title' => $rows[0]['title'],
        'parts' => $rows[0]['parts'],
    ])[0] === '§ 1. Древний мир');

    $sameStyle = false;
    try {
        (new TextbookParser())->convert(textbookLines(), 'Древний мир', 'Что такое путь?', 'Древний мир', 1);
    } catch (TextbookParseException $error) {
        $sameStyle = str_contains($error->getMessage(), 'одинаковый');
    }
    check('одинаковый стиль примеров отвергается', $sameStyle);

    $missing = false;
    try {
        (new TextbookParser())->convert(textbookLines(), 'Такого заголовка нет в книге', 'Что такое путь?', 'В глубокой древности', 1);
    } catch (TextbookParseException) {
        $missing = true;
    }
    check('пример не из этого PDF', $missing);

    check('отключённый proc_open не считается доступным', PdfExtractor::commandEnabled('proc_open', 'exec, proc_open, shell_exec') === false);
    check('пустой disable_functions не запрещает proc_open', PdfExtractor::commandEnabled('proc_open', '') === function_exists('proc_open'));

    $phpLines = (new PhpPdfExtractor())->extract(dirname(__DIR__) . '/tests/fixtures/mini-book.pdf', '1');
    check('чистый PHP читает шрифт и кегль', $phpLines !== []
        && $phpLines[0]->text() === 'From antiquity'
        && $phpLines[0]->spans[0]->bold()
        && $phpLines[0]->spans[0]->size >= 17
        && $phpLines[0]->y0 > 0);
    $history = dirname(__DIR__) . '/tests/fixtures/history-sample.pdf';
    if (is_file($history)) {
        $historyLines = (new PhpPdfExtractor())->extract($history);
        $historyParsed = (new TextbookParser())->convert($historyLines, 'Древний мир', 'Что такое путь?', 'В глубокой древности', 9);
        check('чистый PHP находит вопросы и склеивает перенос', $historyParsed['report']['paragraphs'] === 2
            && $historyParsed['report']['questions'] === 2
            && $historyParsed['rows'][0]['questions'] === ['Что такое путь?', 'Кто жил на этой земле?']
            && str_contains($historyParsed['rows'][0]['parts'][0]['text'], 'государство')
            && $historyParsed['rows'][0]['title'] === '§ 1. Древний мир'
            && $historyParsed['rows'][1]['title'] === '§ 2. Новый раздел',
            json_encode($historyParsed['report'], JSON_UNESCAPED_UNICODE));
        $pageOnly = (new PhpPdfExtractor())->extract($history, '2');
        check('диапазон страниц в чистом PHP', count($pageOnly) === 2 && $pageOnly[0]->page === 1 && str_contains($pageOnly[0]->text(), 'Новый раздел'));
    }

    $extractor = new PdfExtractor();
    if ($extractor->mutoolAvailable()) {
        $pdf = dirname(__DIR__) . '/tests/fixtures/mini-book.pdf';
        if (!is_file($pdf)) {
            $pdf = textbookWriteMiniPdf();
        }
        $previousExtractor = getenv('PDF_EXTRACTOR');
        putenv('PDF_EXTRACTOR=mutool');
        $lines = $extractor->extract($pdf, '1');
        putenv($previousExtractor === false ? 'PDF_EXTRACTOR' : 'PDF_EXTRACTOR=' . $previousExtractor);
        $last = $lines[array_key_last($lines)];
        check('mutool достаёт текст, шрифт, кегль и координаты', $lines[0]->text() === 'From antiquity'
            && $lines[0]->page === 0
            && $lines[0]->y0 > 0
            && $lines[0]->spans[0]->bold()
            && $lines[0]->spans[0]->size >= 17
            && $last->spans[0]->italic()
            && str_contains($last->text(), 'What is a church?'));
    } else {
        check('mutool не установлен, разбор файла пропущен', true);
    }

    $pdo = textbookPdo();
    $importer = new BookImporter($pdo);
    $importer->import(4, 'Древний мир', $rows, false);
    $stored = $pdo->query('SELECT book_id, paragraph_id, title, parts, questions, last_paragraph_id FROM paragraphs ORDER BY paragraph_id')->fetchAll();
    $parts = json_decode((string)$stored[0]['parts'], true);
    $questions = json_decode((string)$stored[0]['questions'], true);
    check('книга записана целиком', count($stored) === 2
        && $stored[0]['title'] === '§ 1. Древний мир'
        && (int)$stored[0]['last_paragraph_id'] === 2
        && is_array($parts) && isset($parts[0]['text'], $parts[0]['title'])
        && $questions === $rows[0]['questions']);
    check('бот собирает текст из записанных частей', str_contains(Books::parseParagraph(['title' => $stored[0]['title'], 'parts' => $parts])[1], 'В глубокой древности'));

    $refused = false;
    try {
        $importer->import(4, 'Другое название', $rows, false);
    } catch (BookImportException $error) {
        $refused = str_contains($error->getMessage(), 'уже есть');
    }
    check('повторный номер без замены не пишется', $refused && $pdo->query('SELECT title FROM books WHERE id = 4')->fetchColumn() === 'Древний мир');

    $pdo->prepare('INSERT INTO paragraph_details (book_id, paragraph_id, summary, answers, main_points) VALUES (4, 1, ?, ?, ?)')->execute(['старый пересказ', '[]', '[]']);
    $importer->import(4, 'Древний мир, издание 2', $rows, true);
    check('замена атомарна и стирает старые материалы', $pdo->query('SELECT title FROM books WHERE id = 4')->fetchColumn() === 'Древний мир, издание 2'
        && (int)$pdo->query('SELECT COUNT(*) FROM paragraphs WHERE book_id = 4')->fetchColumn() === 2
        && (int)$pdo->query('SELECT COUNT(*) FROM paragraph_details WHERE book_id = 4')->fetchColumn() === 0);

    $rollback = textbookPdo();
    $rollback->exec('CREATE TRIGGER fail_second BEFORE INSERT ON paragraphs WHEN (SELECT COUNT(*) FROM paragraphs) >= 1 BEGIN SELECT RAISE(ABORT, \'boom\'); END');
    $failed = false;
    try {
        (new BookImporter($rollback))->import(8, 'Сломанная', $rows, false);
    } catch (BookImportException) {
        $failed = true;
    }
    check('сбой на втором параграфе откатывает всю книгу', $failed
        && (int)$rollback->query('SELECT COUNT(*) FROM books')->fetchColumn() === 0
        && (int)$rollback->query('SELECT COUNT(*) FROM paragraphs')->fetchColumn() === 0);

    $token = ImportDraft::store(['book_id' => 4, 'paragraphs' => $rows]);
    $loaded = ImportDraft::load($token);
    check('черновик разбора лежит на диске, не в сессии целиком', is_array($loaded) && ($loaded['book_id'] ?? null) === 4 && ImportDraft::load('../' . $token) === null);
    ImportDraft::delete($token);
    check('черновик удаляется после записи', ImportDraft::load($token) === null);
}

/** @return list<PdfLine> */
function textbookLines(): array
{
    $bold = static fn(string $text, float $size): PdfSpan => new PdfSpan($text, 'Times-Bold', $size, 16, 0);
    $roman = static fn(string $text): PdfSpan => new PdfSpan($text, 'Times-Roman', 12, 0, 0);
    $italic = static fn(string $text): PdfSpan => new PdfSpan($text, 'Times-Italic', 12, 2, 0);
    $line = static fn(int $page, float $x, float $y, array $spans): PdfLine => new PdfLine($page, 0, $x, $y, $x + 200, $y + 14, $spans, 842);
    return [
        $line(0, 40, 80, [$bold('§ 1', 18)]),
        $line(0, 90, 80, [$bold('Древний мир', 18)]),
        $line(0, 72, 120, [$roman('В глубокой древности люди жили общинами и вели общее хозяйство на своей земле у реки очень долго, пока не научились обрабатывать металл и строить укреплённые поселения вдоль торгового пути.')]),
        $line(0, 72, 140, [$roman('Так появилось госу-')]),
        $line(0, 72, 160, [$roman('дарство на реке.')]),
        $line(0, 72, 190, [$bold('Путь из варяг', 12)]),
        $line(0, 72, 210, [$roman('Торговый путь связывал моря.')]),
        $line(0, 72, 240, [$bold('1 Первые люди', 12), $roman(' жили охотой и собирательством.')]),
        $line(0, 72, 300, [$roman(trim(str_repeat('Дальше идёт длинный основной текст параграфа про быт и хозяйство. ', 8)))]),
        $line(0, 72, 400, [$bold('Вопросы и задания', 14)]),
        $line(0, 72, 420, [new PdfSpan(trim(str_repeat('колонтитул ', 30)), 'Times-Roman', 6, 0, 0)]),
        $line(0, 72, 440, [$italic('1. Что такое путь?')]),
        $line(0, 72, 460, [$italic('2. Кто жил на этой земле?')]),
        $line(1, 40, 80, [$bold('§ 2 Новый раздел', 18)]),
        $line(1, 72, 120, [$roman('В глубокой древности здесь был другой край.')]),
    ];
}

function textbookPdo(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE paragraphs (
        id INTEGER PRIMARY KEY,
        book_id INTEGER NOT NULL,
        paragraph_id INTEGER NOT NULL,
        last_paragraph_id INTEGER,
        title TEXT NOT NULL,
        parts TEXT NOT NULL,
        questions TEXT NOT NULL,
        has_video INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE TABLE paragraph_details (
        id INTEGER PRIMARY KEY,
        book_id INTEGER NOT NULL,
        paragraph_id INTEGER NOT NULL,
        summary TEXT,
        answers TEXT,
        main_points TEXT
    )');
    return $pdo;
}

function textbookWriteMiniPdf(): string
{
    $directory = dirname(__DIR__) . '/tests/fixtures';
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
    }
    $path = $directory . '/mini-book.pdf';
    $body = '';
    for ($i = 0; $i < 8; $i++) {
        $body .= ($i === 0 ? "/F3 12 Tf\n0 -28 Td\n" : "0 -16 Td\n") . "(In ancient times the lands existed apart.) Tj\n";
    }
    $stream = "BT\n/F1 18 Tf\n72 760 Td\n(From antiquity) Tj\n" . $body . "/F2 12 Tf\n0 -28 Td\n(1. What is a church?) Tj\nET\n";
    $objects = [
        b'<< /Type /Catalog /Pages 2 0 R >>',
        b'<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
        b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R /F3 7 0 R >> >> >>',
        b'<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
        b'<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold >>',
        b'<< /Type /Font /Subtype /Type1 /BaseFont /Times-Italic >>',
        b'<< /Type /Font /Subtype /Type1 /BaseFont /Times-Roman >>',
    ];
    $out = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $index => $body) {
        $offsets[] = strlen($out);
        $out .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
    }
    $xref = strlen($out);
    $out .= "xref\n0 " . (count($objects) + 1) . "\n";
    $out .= "0000000000 65535 f \n";
    foreach (array_slice($offsets, 1) as $offset) {
        $out .= sprintf("%010d 00000 n \n", $offset);
    }
    $out .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    file_put_contents($path, $out);
    return $path;
}
