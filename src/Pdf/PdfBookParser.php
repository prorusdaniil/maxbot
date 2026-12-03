<?php
declare(strict_types=1);

require_once __DIR__ . '/Model.php';

/**
 * Разбор учебника по трём образцам форматирования (заголовок, вопрос, основной текст).
 * Порт Конвертер_PDF_в_CSV.py: стили берутся у найденных образцов, остальные строки
 * классифицируются по сходству стиля.
 */
final class PdfBookParser
{
    /** @var list<PdfLine> */
    private array $lines;
    /** @var list<string> compact()-текст каждой строки, считается один раз */
    private array $compact = [];

    /** @param list<PdfLine> $lines */
    public function __construct(array $lines)
    {
        if ($lines === []) {
            throw new InvalidArgumentException('В выбранных страницах нет извлекаемого текста. Скан без OCR не поддерживается.');
        }
        $this->lines = $lines;
        foreach ($lines as $i => $line) {
            $this->compact[$i] = pdfCompact($line->text());
        }
    }

    /**
     * @return array{paragraphs:list<array{paragraph_id:int,title:string,parts:list<array{title:string,text:string}>,questions:list<string>}>,report:array}
     */
    public function convert(string $titleSample, string $questionSample, string $textSample): array
    {
        $lines = $this->lines;
        $title = $this->makeProfile($titleSample, 'заголовок');
        $question = $this->makeProfile($questionSample, 'вопрос');
        $body = $this->makeProfile($textSample, 'текст параграфа');

        $warnings = [];
        if ($title->style->size <= $body->style->size) {
            $warnings[] = 'Размер заголовка не больше основного текста; проверьте образцы.';
        }
        if ($title->style->equals($body->style) || $question->style->equals($body->style)) {
            throw new InvalidArgumentException('Образцы имеют одинаковый доминирующий стиль; автоматическое разделение невозможно.');
        }

        [$groups, $titleLines] = $this->discoverTitleGroups($title);
        if ($groups === []) {
            throw new InvalidArgumentException('По стилю образца не найден ни один заголовок.');
        }
        $groupByStart = [];
        foreach ($groups as [$start, $end]) {
            $groupByStart[$start] = $end;
        }

        $questionHeading = $this->headingBeforeQuestion($question, $body);
        $questionHeadingCompact = $questionHeading !== null ? pdfCompact($questionHeading) : null;

        /** @var list<array{title:string,parts:list<array{title:string,fragments:list<array{string,bool}>}>,questions:list<string>}> $paragraphs */
        $paragraphs = [];
        $cur = null; // индекс текущего параграфа
        $previousBody = null;
        $inQuestions = false;
        $activeQuestion = null;
        $questionGap = false;

        $flushQuestion = function () use (&$activeQuestion, &$paragraphs, &$cur): void {
            if ($cur !== null && $activeQuestion) {
                $value = self::joinFragments($activeQuestion);
                if ($value !== '') {
                    $paragraphs[$cur]['questions'][] = $value;
                }
            }
            $activeQuestion = null;
        };
        $addFragment = static function (array &$paragraph, string $text, bool $newParagraph): void {
            $text = pdfCleanText($text);
            if ($text !== '') {
                $paragraph['parts'][count($paragraph['parts']) - 1]['fragments'][] = [$text, $newParagraph];
            }
        };
        $newPart = static function (array &$paragraph, string $partTitle, string $initial = '') use ($addFragment): void {
            $first = &$paragraph['parts'][0];
            if (count($paragraph['parts']) === 1 && $first['title'] === '' && $first['fragments'] === []) {
                $first['title'] = $partTitle;
                unset($first);
                if ($initial !== '') {
                    $addFragment($paragraph, $initial, false);
                }
                return;
            }
            unset($first);
            $paragraph['parts'][] = ['title' => $partTitle, 'fragments' => []];
            if ($initial !== '') {
                $addFragment($paragraph, $initial, false);
            }
        };

        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];

            if (isset($groupByStart[$i])) {
                $flushQuestion();
                $end = $groupByStart[$i];
                // Номер § нередко стоит отдельной строкой на той же базовой линии.
                $prefix = [];
                for ($j = max(0, $i - 3); $j < $i; $j++) {
                    $c = $lines[$j];
                    if ($c->page === $line->page
                        && abs($c->y0() - $line->y0()) <= max(8.0, $line->size() * 0.6)
                        && preg_match('/^(?:§\s*\d+|\d+|§)$/u', $c->text()) === 1) {
                        $prefix[] = $c->text();
                    }
                }
                $parts = $prefix;
                for ($j = $i; $j <= $end; $j++) {
                    $parts[] = $lines[$j]->text();
                }
                $paragraphs[] = ['title' => pdfCleanText(implode(' ', $parts)), 'parts' => [['title' => '', 'fragments' => []]], 'questions' => []];
                $cur = count($paragraphs) - 1;
                $previousBody = null;
                $inQuestions = false;
                $i = $end + 1;
                continue;
            }

            if ($cur === null || isset($titleLines[$i])) {
                $i++;
                continue;
            }

            if ($questionHeadingCompact !== null && $this->compact[$i] === $questionHeadingCompact) {
                $flushQuestion();
                $inQuestions = true;
                $questionGap = false;
                $previousBody = null;
                $i++;
                continue;
            }

            if ($inQuestions) {
                if ($question->matches($line, 0.84)) {
                    [$number, $text] = self::splitNumber($line->text());
                    if ($number !== null) {
                        if ($activeQuestion !== null) {
                            $flushQuestion();
                        }
                        $activeQuestion = [[$text, false]];
                        $questionGap = false;
                    } elseif ($activeQuestion === null && !$questionGap) {
                        $activeQuestion = [[$text, false]]; // вопросы без нумерации
                    } elseif ($activeQuestion !== null && !$questionGap) {
                        $activeQuestion[] = [$text, false]; // продолжение вопроса, в том числе на новой странице
                    }
                    $i++;
                    continue;
                }
                if (self::isNoise($line)) {
                    $i++;
                    continue;
                }
                if ($this->endsQuestionZone($line, $body, $title)) {
                    $flushQuestion();
                    $inQuestions = false;
                } else {
                    // Схема или таблица между вопросами: пропускаем, но не склеиваем подпись с вопросом.
                    $questionGap = true;
                    $i++;
                    continue;
                }
            }

            [$partTitle, $remainder] = self::splitInlinePart($line, $body);
            if ($partTitle !== null) {
                $flushQuestion();
                $newPart($paragraphs[$cur], $partTitle, $remainder);
                $previousBody = $remainder !== '' ? $i : null;
                $i++;
                continue;
            }

            if (self::isStandalonePart($line, $body, $title, $question)) {
                $flushQuestion();
                $partLines = [$line->text()];
                $initial = '';
                while (str_ends_with($partLines[count($partLines) - 1], '-') && $i + 1 < $count && $lines[$i + 1]->page === $line->page) {
                    [$extraTitle, $extraBody] = self::splitInlinePart($lines[$i + 1], $body, true);
                    if ($extraTitle === null) {
                        break;
                    }
                    $i++;
                    $partLines[] = $extraTitle;
                    $initial = $extraBody;
                }
                $newPart($paragraphs[$cur], self::joinFragments(array_map(static fn(string $t): array => [$t, false], $partLines)), $initial);
                $previousBody = $initial !== '' ? $i : null;
                $i++;
                continue;
            }

            if ($body->matches($line, 0.86)) {
                $flushQuestion();
                $newParagraph = $this->isBodyIndent($i, $previousBody, $body);
                $addFragment($paragraphs[$cur], $line->text(), $newParagraph);
                $previousBody = $i;
            } elseif (!self::isNoise($line)) {
                $previousBody = null;
            }
            $i++;
        }
        $flushQuestion();

        $result = [];
        foreach ($paragraphs as $n => $paragraph) {
            $parts = [];
            foreach ($paragraph['parts'] as $part) {
                if ($part['title'] !== '' || $part['fragments'] !== []) {
                    $parts[] = ['title' => pdfCleanText($part['title']), 'text' => self::joinFragments($part['fragments'])];
                }
            }
            $result[] = [
                'paragraph_id' => $n + 1,
                'title' => self::normalizeTitle($paragraph['title']),
                'parts' => $parts,
                'questions' => $paragraph['questions'],
            ];
        }

        return ['paragraphs' => $result, 'report' => [
            'styles' => ['title' => $title->style->toArray(), 'question' => $question->style->toArray(), 'body' => $body->style->toArray()],
            'question_section_heading' => $questionHeading,
            'paragraphs' => count($result),
            'parts' => array_sum(array_map(static fn(array $r): int => count($r['parts']), $result)),
            'questions' => array_sum(array_map(static fn(array $r): int => count($r['questions']), $result)),
            'paragraphs_without_questions' => array_values(array_map(
                static fn(array $r): int => $r['paragraph_id'],
                array_filter($result, static fn(array $r): bool => $r['questions'] === [])
            )),
            'warnings' => $warnings,
        ]];
    }

    // --- Образцы и профили стилей -------------------------------------------------

    private function makeProfile(string $sample, string $role): PdfProfile
    {
        [$start, $end] = $this->findSample($sample, $role);
        $spans = [];
        for ($i = $start; $i <= $end; $i++) {
            array_push($spans, ...$this->lines[$i]->spans);
        }
        return new PdfProfile(PdfStyle::dominant($spans), $start, $end);
    }

    /** @return array{int,int} */
    private function findSample(string $sample, string $role): array
    {
        $needle = pdfCompact($sample);
        $needleLen = mb_strlen($needle);
        if ($needleLen < 3) {
            throw new InvalidArgumentException("Образец для роли «{$role}» слишком короткий.");
        }
        $maxLines = 12;
        $total = count($this->lines);
        $limit = max($needleLen * 2.2, $needleLen + 180);

        // Сначала точное вхождение внутри строки или цепочки соседних строк.
        $fuzzyCandidates = [];
        for ($start = 0; $start < $total; $start++) {
            $haystack = '';
            for ($end = $start; $end < min($start + $maxLines, $total); $end++) {
                if ($end > $start && $this->lines[$end]->page - $this->lines[$start]->page > 1) {
                    break;
                }
                $haystack .= $this->compact[$end];
                if ($haystack === '') {
                    continue;
                }
                if (str_contains($haystack, $needle)) {
                    // Окно сужаем до минимального: лишние предыдущие строки исказили бы доминирующий стиль образца.
                    while ($start < $end && str_contains(implode('', array_slice($this->compact, $start + 1, $end - $start)), $needle)) {
                        $start++;
                    }
                    return [$start, $end];
                }
                $len = mb_strlen($haystack);
                if ($len > $limit) {
                    break;
                }
                if (abs($len - $needleLen) <= max(30, $needleLen * 0.35)) {
                    $fuzzyCandidates[] = [$start, $end, $haystack];
                }
            }
        }

        // Нечёткое совпадение — только при небольших различиях (переносы, OCR).
        $best = null;
        $bestScore = 0.0;
        foreach ($fuzzyCandidates as [$start, $end, $haystack]) {
            similar_text($needle, $haystack, $percent);
            if ($percent / 100 >= 0.82 && $percent > $bestScore) {
                $bestScore = $percent;
                $best = [$start, $end];
            }
        }
        if ($best !== null) {
            return $best;
        }
        throw new InvalidArgumentException(
            "Не удалось найти образец ({$role}): «{$sample}». Скопируйте небольшой непрерывный фрагмент именно из этого PDF."
        );
    }

    // --- Заголовки -------------------------------------------------------------------

    /** @return array{list<array{int,int}>,array<int,true>} */
    private function discoverTitleGroups(PdfProfile $profile): array
    {
        $candidates = [];
        foreach ($this->lines as $i => $line) {
            if ($profile->matches($line, 0.88)) {
                $candidates[] = $i;
            }
        }
        $groups = [];
        $consumed = [];
        $i = 0;
        $n = count($candidates);
        while ($i < $n) {
            $start = $candidates[$i];
            if (isset($consumed[$start])) {
                $i++;
                continue;
            }
            $end = $start;
            $j = $i + 1;
            while ($j < $n) {
                $candidate = $candidates[$j];
                $previous = $this->lines[$end];
                $current = $this->lines[$candidate];
                $dy = $current->y0() - $previous->y0();
                $close = $dy >= 0 && $dy <= max(65.0, $previous->size() * 3.5);
                if ($candidate - $end <= 2 && $current->page === $previous->page && $close) {
                    $end = $candidate;
                    $j++;
                } else {
                    break;
                }
            }
            $groups[] = [$start, $end];
            for ($k = $start; $k <= $end; $k++) {
                $consumed[$k] = true;
            }
            $i = $j;
        }
        return [$groups, $consumed];
    }

    private function headingBeforeQuestion(PdfProfile $question, PdfProfile $body): ?string
    {
        $start = $question->start;
        $page = $this->lines[$start]->page;
        for ($i = $start - 1; $i > max(-1, $start - 45); $i--) {
            $line = $this->lines[$i];
            if ($line->page !== $page) {
                break;
            }
            $text = $line->text();
            if ($text === '' || self::isNoise($line) || $question->matches($line, 0.80) || $body->matches($line, 0.80)) {
                continue;
            }
            if (mb_strlen($text) <= 120 && preg_match('/^[\W_\d]+$/u', $text) !== 1) {
                return $text;
            }
        }
        return null;
    }

    private static function normalizeTitle(string $value): string
    {
        $value = trim(pdfCleanText($value));
        return preg_replace('/^§\s*(\d+(?:\s*[–—-]\s*\d+)?)\s*[:]?\s*/u', '§ $1. ', $value) ?? $value;
    }

    // --- Классификация строк -----------------------------------------------------

    /** Колонтитулы и издательские метки не должны разрывать вопросы. */
    private static function isNoise(PdfLine $line): bool
    {
        if ($line->size() < 7.0) {
            return true;
        }
        if ($line->y0() < 55 && preg_match('/[.!?]/u', $line->text()) !== 1) {
            return true;
        }
        return $line->y0() > $line->pageHeight * 0.90;
    }

    /** @return array{?string,string} */
    private static function splitNumber(string $value): array
    {
        if (preg_match('/^\s*(\d{1,3})\s*[.)]?\s+/u', $value, $m) !== 1) {
            return [null, trim($value)];
        }
        return [$m[1], trim(mb_substr($value, mb_strlen($m[0])))];
    }

    private static function hasLetter(string $text): bool
    {
        return preg_match('/\p{L}/u', $text) === 1;
    }

    /**
     * Отделяет жирный подзаголовок в начале строки основного текста.
     * @return array{?string,string}
     */
    private static function splitInlinePart(PdfLine $line, PdfProfile $body, bool $continuation = false): array
    {
        $prefix = '';
        $remainder = '';
        $inRemainder = false;
        $meaningfulBold = '';
        $prefixItalic = false;

        foreach ($line->spans as $span) {
            $bare = pdfCleanText($span->text);
            $sameSize = abs($span->size - $body->style->size) <= max(0.35, $body->style->size * 0.03);
            $numericPrefix = $meaningfulBold === '' && !self::hasLetter($bare);

            if (!$inRemainder && (($span->bold() && ($sameSize || $numericPrefix)) || $bare === '')) {
                $prefix .= $span->text;
                if ($span->bold() && $sameSize) {
                    $meaningfulBold .= $bare;
                    $prefixItalic = $prefixItalic || $span->italic();
                }
                continue;
            }
            if (!$inRemainder && self::hasLetter($bare)) {
                $inRemainder = true;
            }
            if ($inRemainder) {
                $remainder .= $span->text;
            } else {
                $prefix .= $span->text;
            }
        }

        $title = trim(pdfCleanText($prefix), " \t:;—–-");
        $rest = pdfCleanText($remainder);
        $words = array_filter(preg_split('/\s+/u', $title) ?: [], static fn(string $w): bool => self::hasLetter($w));
        $numbered = preg_match('/^\s*\d{1,2}\s+/u', $title) === 1;
        $looksLikeTitle = ($numbered || count($words) >= 2) && mb_strlen($title) <= 180;
        if ($continuation) {
            $looksLikeTitle = $words !== [] && mb_strlen($title) <= 180;
        }
        if ($meaningfulBold !== '' && !$prefixItalic && $rest !== '' && $looksLikeTitle) {
            return [$title, $rest];
        }
        return [null, $line->text()];
    }

    private static function isStandalonePart(PdfLine $line, PdfProfile $body, PdfProfile $title, PdfProfile $question): bool
    {
        if ($title->matches($line, 0.80) || $question->matches($line, 0.80)) {
            return false;
        }
        $style = $line->style();
        $text = $line->text();
        $sameSize = abs($style->size - $body->style->size) <= max(0.35, $body->style->size * 0.03);
        $words = array_filter(preg_split('/\s+/u', $text) ?: [], static fn(string $w): bool => self::hasLetter($w));
        $total = 0;
        $bold = 0;
        foreach ($line->spans as $span) {
            $w = max(1, mb_strlen(pdfCompact($span->text)));
            $total += $w;
            if ($span->bold()) {
                $bold += $w;
            }
        }
        $coverage = $bold / max(1, $total);
        $wordCount = count($words);
        return $style->bold && !$style->italic && $coverage >= 0.80 && $sameSize
            && $wordCount >= 2 && $wordCount <= 30 && mb_strlen($text) <= 180;
    }

    /** Отличает следующий раздел учебника от схемы внутри блока вопросов. */
    private function endsQuestionZone(PdfLine $line, PdfProfile $body, PdfProfile $title): bool
    {
        $text = $line->text();
        if (preg_match('/^(работаем\s+с\b|подвед[её]м\s+итоги\b)/iu', $text) === 1) {
            return true;
        }
        if ($body->matches($line, 0.84)) {
            return true;
        }
        $style = $line->style();
        return mb_strlen($text) <= 140
            && self::fontFamily($style->font) === self::fontFamily($title->style->font)
            && $style->size >= $title->style->size * 0.55;
    }

    private function isBodyIndent(int $index, ?int $previousBody, PdfProfile $body): bool
    {
        if ($previousBody === null) {
            return false;
        }
        $previous = $this->lines[$previousBody];
        $current = $this->lines[$index];
        if ($current->page !== $previous->page) {
            return false;
        }
        return $current->x0() - $previous->x0() > max(7.0, $body->style->size * 0.65)
            || ($current->x0() > 45 && abs($current->x0() - $previous->x0()) < 3
                && $previous->y0() + $previous->size() * 1.8 < $current->y0());
    }

    public static function fontFamily(string $name): string
    {
        $pos = strrpos($name, '+');
        if ($pos !== false) {
            $name = substr($name, $pos + 1);
        }
        return mb_strtolower(preg_replace('/[,_ -]?(bold|italic|regular|roman|oblique)$/i', '', $name) ?? $name);
    }

    // --- Сборка текста ---------------------------------------------------------------

    /** @param list<array{string,bool}> $fragments */
    public static function joinFragments(array $fragments): string
    {
        $result = '';
        foreach ($fragments as [$text, $newParagraph]) {
            if ($result === '') {
                $result = $text;
            } elseif ($newParagraph) {
                $result = rtrim($result) . "\n\n" . $text;
            } elseif ((str_ends_with($result, '-') || str_ends_with($result, '–')) && $text !== '' && preg_match('/^\p{Ll}/u', $text) === 1) {
                $result = mb_substr($result, 0, -1) . $text;
            } else {
                $result = rtrim($result) . ' ' . $text;
            }
        }
        $paragraphs = array_map('pdfCleanText', preg_split('/\n\s*\n/u', $result) ?: []);
        return implode("\n\n", array_filter($paragraphs, static fn(string $p): bool => $p !== ''));
    }
}

/** Образец и его стиль. */
final class PdfProfile
{
    public function __construct(public readonly PdfStyle $style, public readonly int $start, public readonly int $end)
    {
    }

    public function similarity(PdfStyle $other): float
    {
        $score = 0.0;
        if ($this->style->font === $other->font) {
            $score += 0.40;
        } elseif (PdfBookParser::fontFamily($this->style->font) === PdfBookParser::fontFamily($other->font)) {
            $score += 0.32;
        }
        $tolerance = max(0.30, $this->style->size * 0.025);
        $score += 0.35 * max(0.0, 1.0 - abs($this->style->size - $other->size) / $tolerance);
        $score += $this->style->bold === $other->bold ? 0.10 : 0.0;
        $score += $this->style->italic === $other->italic ? 0.05 : 0.0;
        $score += $this->style->color === $other->color ? 0.10 : 0.0;
        return $score;
    }

    public function matches(PdfLine $line, float $threshold = 0.86): bool
    {
        return $this->similarity($line->style()) >= $threshold;
    }
}
