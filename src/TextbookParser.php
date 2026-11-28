<?php
declare(strict_types=1);

require_once __DIR__ . '/TextbookParseException.php';
require_once __DIR__ . '/PdfLine.php';

/**
 * Разбор учебника по трём примерам форматирования.
 * Логика повторяет pdf_to_csv.py: стили, склейка §, подзаголовки, блок вопросов, переносы.
 */
final class TextbookParser
{
    /**
     * @param list<PdfLine> $lines
     * @return array{rows:list<array<string,mixed>>,report:array<string,mixed>}
     */
    public function convert(array $lines, string $titleSample, string $questionSample, string $textSample, int $bookId): array
    {
        $titleProfile = $this->makeProfile($lines, $titleSample, 'заголовок');
        $questionProfile = $this->makeProfile($lines, $questionSample, 'вопрос');
        $bodyProfile = $this->makeProfile($lines, $textSample, 'текст параграфа');

        $warnings = [];
        if ($titleProfile->style->size <= $bodyProfile->style->size) {
            $warnings[] = 'Размер заголовка не больше основного текста; проверьте примеры.';
        }
        if ($titleProfile->style->equals($bodyProfile->style) || $questionProfile->style->equals($bodyProfile->style)) {
            throw new TextbookParseException('Примеры имеют одинаковый доминирующий стиль; автоматическое разделение невозможно.');
        }

        [$titleGroups, $titleLines] = $this->discoverTitleGroups($lines, $titleProfile);
        if (!$titleGroups) {
            throw new TextbookParseException('По стилю примера не найден ни один заголовок.');
        }
        $titleGroupByStart = [];
        foreach ($titleGroups as [$start, $end]) {
            $titleGroupByStart[$start] = $end;
        }

        $questionHeading = $this->headingBeforeQuestion($lines, $questionProfile, $bodyProfile);
        $questionHeadingCompact = $questionHeading !== null ? self::compact($questionHeading) : null;

        $paragraphs = [];
        $current = null;
        $previousBody = null;
        $inQuestions = false;
        $activeQuestion = null;
        $questionGap = false;

        $flushQuestion = function () use (&$current, &$activeQuestion): void {
            if ($current !== null && $activeQuestion) {
                $value = self::joinFragments($activeQuestion);
                if ($value !== '') {
                    $current->questions[] = $value;
                }
            }
            $activeQuestion = null;
        };

        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];
            if (isset($titleGroupByStart[$i])) {
                $flushQuestion();
                $end = $titleGroupByStart[$i];
                $prefix = [];
                for ($j = max(0, $i - 3); $j < $i; $j++) {
                    $candidate = $lines[$j];
                    if (
                        $candidate->page === $line->page
                        && abs($candidate->y0 - $line->y0) <= max(8.0, $line->size() * 0.6)
                        && preg_match('/^(?:§\s*\d+|\d+|§)$/u', $candidate->text()) === 1
                    ) {
                        $prefix[] = $candidate->text();
                    }
                }
                $parts = $prefix;
                for ($j = $i; $j <= $end; $j++) {
                    $parts[] = $lines[$j]->text();
                }
                $current = new TextbookParagraph(self::cleanText(implode(' ', $parts)));
                $paragraphs[] = $current;
                $previousBody = null;
                $inQuestions = false;
                $i = $end + 1;
                continue;
            }

            if ($current === null || isset($titleLines[$i])) {
                $i++;
                continue;
            }

            if ($questionHeadingCompact !== null && self::compact($line->text()) === $questionHeadingCompact) {
                $flushQuestion();
                $inQuestions = true;
                $questionGap = false;
                $previousBody = null;
                $i++;
                continue;
            }

            if ($inQuestions) {
                if ($questionProfile->matches($line, 0.84)) {
                    [$number, $text] = self::splitNumber($line->text());
                    if ($number !== null) {
                        if ($activeQuestion !== null) {
                            $flushQuestion();
                        }
                        $activeQuestion = [[$text, false]];
                        $questionGap = false;
                    } elseif ($activeQuestion === null && !$questionGap) {
                        $activeQuestion = [[$text, false]];
                        $questionGap = false;
                    } elseif ($activeQuestion !== null && !$questionGap) {
                        $activeQuestion[] = [$text, false];
                        $questionGap = false;
                    }
                    $i++;
                    continue;
                }
                if (self::isNoise($line)) {
                    $i++;
                    continue;
                }
                if ($this->endsQuestionZone($line, $bodyProfile, $titleProfile)) {
                    $flushQuestion();
                    $inQuestions = false;
                } else {
                    $questionGap = true;
                    $i++;
                    continue;
                }
            }

            [$partTitle, $remainder] = $this->splitInlinePart($line, $bodyProfile);
            if ($partTitle !== null) {
                $flushQuestion();
                $current->newPart($partTitle, $remainder);
                $previousBody = $remainder !== '' ? $i : null;
                $i++;
                continue;
            }

            if ($this->isStandalonePart($line, $bodyProfile, $titleProfile, $questionProfile)) {
                $flushQuestion();
                $partLines = [$line->text()];
                $initialText = '';
                while (
                    str_ends_with($partLines[array_key_last($partLines)], '-')
                    && $i + 1 < $count
                    && $lines[$i + 1]->page === $line->page
                ) {
                    [$extraTitle, $extraBody] = $this->splitInlinePart($lines[$i + 1], $bodyProfile, true);
                    if ($extraTitle === null) {
                        break;
                    }
                    $i++;
                    $partLines[] = $extraTitle;
                    $initialText = $extraBody;
                }
                $joined = self::joinFragments(array_map(fn(string $text): array => [$text, false], $partLines));
                $current->newPart($joined, $initialText);
                $previousBody = $initialText !== '' ? $i : null;
                $i++;
                continue;
            }

            if ($bodyProfile->matches($line, 0.86)) {
                $flushQuestion();
                $newParagraph = $this->isBodyIndent($lines, $i, $previousBody, $bodyProfile);
                $current->currentPart()->add($line->text(), $newParagraph);
                $previousBody = $i;
            } elseif (!self::isNoise($line)) {
                $previousBody = null;
            }
            $i++;
        }
        $flushQuestion();

        $rows = [];
        foreach ($paragraphs as $index => $paragraph) {
            $rows[] = $paragraph->value($bookId, $index + 1);
        }
        $withoutQuestions = [];
        $withoutParts = [];
        $partsWithoutText = [];
        $partCount = 0;
        $questionCount = 0;
        foreach ($rows as $row) {
            $partCount += count($row['parts']);
            $questionCount += count($row['questions']);
            if (!$row['questions']) {
                $withoutQuestions[] = $row['paragraph_id'];
            }
            if (!$row['parts']) {
                $withoutParts[] = $row['paragraph_id'];
            }
            foreach ($row['parts'] as $part) {
                if (trim((string)$part['text']) === '') {
                    $partsWithoutText[] = [
                        'paragraph_id' => $row['paragraph_id'],
                        'title' => (string)$part['title'],
                    ];
                }
            }
        }

        return [
            'rows' => $rows,
            'report' => [
                'styles' => [
                    'title' => $titleProfile->style->public(),
                    'question' => $questionProfile->style->public(),
                    'body' => $bodyProfile->style->public(),
                ],
                'question_section_heading' => $questionHeading,
                'paragraphs' => count($rows),
                'parts' => $partCount,
                'questions' => $questionCount,
                'paragraphs_without_questions' => $withoutQuestions,
                'paragraphs_without_parts' => $withoutParts,
                'parts_without_text' => $partsWithoutText,
                'warnings' => $warnings,
            ],
        ];
    }

    /**
     * Нулевые номера страниц для выражения «1,3,5-10».
     *
     * @return list<int>
     */
    public static function selectedPages(?string $expression, int $pageCount): array
    {
        if ($expression === null || trim($expression) === '') {
            return range(0, max(0, $pageCount - 1));
        }
        $selected = [];
        foreach (explode(',', $expression) as $chunk) {
            $chunk = trim($chunk);
            if (!preg_match('/^(\d+)(?:\s*-\s*(\d+))?$/', $chunk, $match)) {
                throw new TextbookParseException('Неверный диапазон страниц. Пример: 1,3,5-10');
            }
            $first = (int)$match[1];
            $last = isset($match[2]) && $match[2] !== '' ? (int)$match[2] : $first;
            if ($first < 1 || $last < $first || $last > $pageCount) {
                throw new TextbookParseException("Диапазон страниц вне PDF: $chunk; всего страниц: $pageCount");
            }
            for ($page = $first - 1; $page < $last; $page++) {
                $selected[$page] = $page;
            }
        }
        $pages = array_values($selected);
        sort($pages);
        return $pages;
    }

    public static function cleanText(string $value): string
    {
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        }
        $value = preg_replace('/\x{00AD}(?=\s*$)/u', '-', $value) ?? $value;
        $value = str_replace(["\u{00AD}", "\u{200B}"], '', $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return trim($value);
    }

    public static function compact(string $value): string
    {
        $value = self::cleanText($value);
        $value = mb_strtolower($value);
        $value = str_replace('ё', 'е', $value);
        $value = preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
        return $value;
    }

    public static function fontFamily(string $name): string
    {
        $pieces = explode('+', $name);
        $name = (string)end($pieces);
        $name = preg_replace('/[,_ -]?(bold|italic|regular|roman|oblique)$/i', '', $name) ?? $name;
        return strtolower($name);
    }

    /** @param list<PdfSpan> $spans */
    public static function dominantStyle(array $spans): TextbookStyle
    {
        $weights = [];
        $order = [];
        foreach ($spans as $span) {
            $weight = max(1, mb_strlen(self::compact($span->text)));
            $style = new TextbookStyle(
                $span->font,
                round($span->size, 2),
                $span->bold(),
                $span->italic(),
                $span->color
            );
            $key = $style->key();
            if (!isset($weights[$key])) {
                $weights[$key] = 0;
                $order[$key] = $style;
            }
            $weights[$key] += $weight;
        }
        if (!$order) {
            return new TextbookStyle('', 0.0, false, false, 0);
        }
        arsort($weights);
        return $order[(string)array_key_first($weights)];
    }

    /**
     * @param list<PdfLine> $lines
     */
    private function makeProfile(array $lines, string $sample, string $role): TextbookProfile
    {
        $match = $this->findSample($lines, $sample, $role);
        $spans = [];
        for ($i = $match['start']; $i <= $match['end']; $i++) {
            foreach ($lines[$i]->spans as $span) {
                $spans[] = $span;
            }
        }
        return new TextbookProfile($role, self::dominantStyle($spans), $sample, $match['start'], $match['end']);
    }

    /**
     * @param list<PdfLine> $lines
     * @return array{start:int,end:int,exact:bool,score:float}
     */
    private function findSample(array $lines, string $sample, string $role): array
    {
        $needle = self::compact($sample);
        if (mb_strlen($needle) < 3) {
            throw new TextbookParseException("Пример для роли «{$role}» слишком короткий.");
        }
        $bestFuzzy = null;
        $maxLines = 12;
        $total = count($lines);
        for ($start = 0; $start < $total; $start++) {
            $pieces = [];
            $last = min($start + $maxLines, $total);
            for ($end = $start; $end < $last; $end++) {
                if ($end > $start && $lines[$end]->page - $lines[$start]->page > 1) {
                    break;
                }
                $pieces[] = self::compact($lines[$end]->text());
                $haystack = implode('', $pieces);
                if ($haystack === '') {
                    continue;
                }
                if (str_contains($haystack, $needle)) {
                    return ['start' => $start, 'end' => $end, 'exact' => true, 'score' => 1.0];
                }
                $hayLength = mb_strlen($haystack);
                $needleLength = mb_strlen($needle);
                if ($hayLength > max((int)($needleLength * 2.2), $needleLength + 180)) {
                    break;
                }
                if (abs($hayLength - $needleLength) <= max(30, (int)($needleLength * 0.35))) {
                    $score = self::sequenceRatio($needle, $haystack);
                    if ($score >= 0.82 && ($bestFuzzy === null || $score > $bestFuzzy['score'])) {
                        $bestFuzzy = ['start' => $start, 'end' => $end, 'exact' => false, 'score' => $score];
                    }
                }
            }
        }
        if ($bestFuzzy !== null) {
            return $bestFuzzy;
        }
        throw new TextbookParseException(
            "Не удалось найти пример ({$role}): «{$sample}». Скопируйте небольшой непрерывный фрагмент именно из этого PDF."
        );
    }

    /**
     * @param list<PdfLine> $lines
     * @return array{0:list<array{0:int,1:int}>,1:array<int,true>}
     */
    private function discoverTitleGroups(array $lines, TextbookProfile $profile): array
    {
        $candidates = [];
        foreach ($lines as $index => $line) {
            if ($profile->matches($line, 0.88)) {
                $candidates[] = $index;
            }
        }
        $groups = [];
        $consumed = [];
        $i = 0;
        $total = count($candidates);
        while ($i < $total) {
            $start = $candidates[$i];
            if (isset($consumed[$start])) {
                $i++;
                continue;
            }
            $end = $start;
            $j = $i + 1;
            while ($j < $total) {
                $candidate = $candidates[$j];
                $previous = $lines[$end];
                $current = $lines[$candidate];
                $between = $candidate - $end;
                $samePage = $current->page === $previous->page;
                $close = $current->y0 - $previous->y0 >= 0 && $current->y0 - $previous->y0 <= max(65, $previous->size() * 3.5);
                if ($between <= 2 && $samePage && $close) {
                    $end = $candidate;
                    $j++;
                } else {
                    break;
                }
            }
            $groups[] = [$start, $end];
            for ($index = $start; $index <= $end; $index++) {
                $consumed[$index] = true;
            }
            $i = $j;
        }
        return [$groups, $consumed];
    }

    /** @param list<PdfLine> $lines */
    private function headingBeforeQuestion(array $lines, TextbookProfile $profile, TextbookProfile $body): ?string
    {
        $start = $profile->start;
        $page = $lines[$start]->page;
        for ($i = $start - 1; $i > max(-1, $start - 45); $i--) {
            $line = $lines[$i];
            if ($line->page !== $page || $start - $i > 45) {
                break;
            }
            $text = $line->text();
            if ($text === '' || self::isNoise($line) || $profile->matches($line, 0.80) || $body->matches($line, 0.80)) {
                continue;
            }
            if (mb_strlen($text) <= 120 && preg_match('/^[\W_\d]+$/u', $text) !== 1) {
                return $text;
            }
        }
        return null;
    }

    /** @return array{0:?string,1:string} */
    public static function splitNumber(string $value): array
    {
        if (preg_match('/^\s*(\d{1,3})\s*[.)]?\s+/u', $value, $match) !== 1) {
            return [null, trim($value)];
        }
        $rest = trim(mb_substr($value, mb_strlen($match[0])));
        return [$match[1], $rest];
    }

    /** @return array{0:?string,1:string} */
    private function splitInlinePart(PdfLine $line, TextbookProfile $body, bool $continuation = false): array
    {
        $prefix = [];
        $remainder = [];
        $inRemainder = false;
        $meaningfulBold = '';
        $prefixItalic = false;
        foreach ($line->spans as $span) {
            $text = $span->text;
            $bare = self::cleanText($text);
            $sameSize = abs($span->size - $body->style->size) <= max(0.35, $body->style->size * 0.03);
            $numericPrefix = $meaningfulBold === '' && preg_match('/[^\W\d_]/u', $bare) !== 1;
            if (!$inRemainder && (($span->bold() && ($sameSize || $numericPrefix)) || $bare === '')) {
                $prefix[] = $text;
                if ($span->bold() && $sameSize) {
                    $meaningfulBold .= $bare;
                    $prefixItalic = $prefixItalic || $span->italic();
                }
                continue;
            }
            if (!$inRemainder && preg_match('/[^\W\d_]/u', $bare) === 1) {
                $inRemainder = true;
            }
            if ($inRemainder) {
                $remainder[] = $text;
            } else {
                $prefix[] = $text;
            }
        }
        $title = trim(self::cleanText(implode('', $prefix)), " \t:;—–-");
        $rest = self::cleanText(implode('', $remainder));
        $words = [];
        foreach (preg_split('/\s+/u', $title) ?: [] as $word) {
            if ($word !== '' && preg_match('/[^\W\d_]/u', $word) === 1) {
                $words[] = $word;
            }
        }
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

    private function isStandalonePart(PdfLine $line, TextbookProfile $body, TextbookProfile $title, TextbookProfile $question): bool
    {
        $style = self::dominantStyle($line->spans);
        $text = $line->text();
        if ($title->matches($line, 0.80) || $question->matches($line, 0.80)) {
            return false;
        }
        $sameSize = abs($style->size - $body->style->size) <= max(0.35, $body->style->size * 0.03);
        $words = [];
        foreach (preg_split('/\s+/u', $text) ?: [] as $word) {
            if ($word !== '' && preg_match('/[^\W\d_]/u', $word) === 1) {
                $words[] = $word;
            }
        }
        $total = 0;
        $bold = 0;
        foreach ($line->spans as $span) {
            $weight = max(1, mb_strlen(self::compact($span->text)));
            $total += $weight;
            if ($span->bold()) {
                $bold += $weight;
            }
        }
        $coverage = $bold / max(1, $total);
        return $style->bold
            && !$style->italic
            && $coverage >= 0.80
            && $sameSize
            && count($words) >= 2
            && count($words) <= 30
            && mb_strlen($text) <= 180;
    }

    private function endsQuestionZone(PdfLine $line, TextbookProfile $body, TextbookProfile $title): bool
    {
        $text = $line->text();
        if (preg_match('/^(работаем\s+с\b|подвед[её]м\s+итоги\b)/ui', $text) === 1) {
            return true;
        }
        if ($body->matches($line, 0.84)) {
            return true;
        }
        $style = self::dominantStyle($line->spans);
        if (
            mb_strlen($text) <= 140
            && self::fontFamily($style->font) === self::fontFamily($title->style->font)
            && $style->size >= $title->style->size * 0.55
        ) {
            return true;
        }
        return false;
    }

    /** @param list<PdfLine> $lines */
    private function isBodyIndent(array $lines, int $index, ?int $previousBody, TextbookProfile $body): bool
    {
        if ($previousBody === null) {
            return false;
        }
        $previous = $lines[$previousBody];
        $current = $lines[$index];
        if ($current->page !== $previous->page) {
            return false;
        }
        return $current->x0 - $previous->x0 > max(7.0, $body->style->size * 0.65)
            || (
                $current->x0 > 45
                && abs($current->x0 - $previous->x0) < 3
                && $previous->y0 + $previous->size() * 1.8 < $current->y0
            );
    }

    public static function isNoise(PdfLine $line): bool
    {
        if ($line->size() < 7.0) {
            return true;
        }
        if ($line->y0 < 55 && preg_match('/[.!?]/u', $line->text()) !== 1) {
            return true;
        }
        if ($line->y0 > $line->pageHeight * 0.90) {
            return true;
        }
        return false;
    }

    public static function normalizeTitle(string $value): string
    {
        $value = trim(self::cleanText($value), " \t");
        $replaced = preg_replace('/^§\s*(\d+(?:\s*[–—-]\s*\d+)?)\s*:?\s*/u', '§ $1. ', $value);
        return $replaced ?? $value;
    }

    /**
     * @param list<array{0:string,1:bool}> $fragments
     */
    public static function joinFragments(array $fragments): string
    {
        $result = '';
        foreach ($fragments as [$text, $newParagraph]) {
            $text = self::cleanText($text);
            if ($text === '') {
                continue;
            }
            if ($result === '') {
                $result = $text;
            } elseif ($newParagraph) {
                $result = rtrim($result) . "\n\n" . $text;
            } elseif ((str_ends_with($result, '-') || str_ends_with($result, "\u{2013}")) && self::startsLower($text)) {
                $result = mb_substr($result, 0, -1) . $text;
            } else {
                $result = rtrim($result) . ' ' . $text;
            }
        }
        return self::cleanMultiline($result);
    }

    public static function cleanMultiline(string $value): string
    {
        $parts = preg_split('/\n\s*\n/u', $value) ?: [];
        $clean = [];
        foreach ($parts as $part) {
            $part = self::cleanText($part);
            if ($part !== '') {
                $clean[] = $part;
            }
        }
        return implode("\n\n", $clean);
    }

    /** Отношение difflib.SequenceMatcher.ratio без отбрасывания частых символов. */
    public static function sequenceRatio(string $left, string $right): float
    {
        $leftChars = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rightChars = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $leftLength = count($leftChars);
        $rightLength = count($rightChars);
        if ($leftLength === 0 && $rightLength === 0) {
            return 1.0;
        }
        if ($leftLength === 0 || $rightLength === 0) {
            return 0.0;
        }
        $matches = self::matchingCharacters($leftChars, $rightChars, 0, $leftLength, 0, $rightLength);
        return 2.0 * $matches / ($leftLength + $rightLength);
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function matchingCharacters(array $left, array $right, int $leftFrom, int $leftTo, int $rightFrom, int $rightTo): int
    {
        $bestLeft = $leftFrom;
        $bestRight = $rightFrom;
        $best = 0;
        $previous = [];
        for ($i = $leftFrom; $i < $leftTo; $i++) {
            $current = [];
            $char = $left[$i];
            for ($j = $rightFrom; $j < $rightTo; $j++) {
                if ($char === $right[$j]) {
                    $length = ($previous[$j - 1] ?? 0) + 1;
                    $current[$j] = $length;
                    if ($length > $best) {
                        $bestLeft = $i - $length + 1;
                        $bestRight = $j - $length + 1;
                        $best = $length;
                    }
                }
            }
            $previous = $current;
        }
        if ($best === 0) {
            return 0;
        }
        return self::matchingCharacters($left, $right, $leftFrom, $bestLeft, $rightFrom, $bestRight)
            + $best
            + self::matchingCharacters($left, $right, $bestLeft + $best, $leftTo, $bestRight + $best, $rightTo);
    }

    private static function startsLower(string $text): bool
    {
        $char = mb_substr($text, 0, 1);
        return $char !== '' && preg_match('/^\p{Ll}/u', $char) === 1;
    }
}

final class TextbookStyle
{
    public function __construct(
        public readonly string $font,
        public readonly float $size,
        public readonly bool $bold,
        public readonly bool $italic,
        public readonly int $color
    ) {
    }

    public function key(): string
    {
        return $this->font . '|' . $this->size . '|' . (int)$this->bold . '|' . (int)$this->italic . '|' . $this->color;
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }

    /** @return array{font:string,size:float,bold:bool,italic:bool,color:int} */
    public function public(): array
    {
        return [
            'font' => $this->font,
            'size' => round($this->size, 2),
            'bold' => $this->bold,
            'italic' => $this->italic,
            'color' => $this->color,
        ];
    }
}

final class TextbookProfile
{
    public function __construct(
        public readonly string $role,
        public readonly TextbookStyle $style,
        public readonly string $sample,
        public readonly int $start,
        public readonly int $end
    ) {
    }

    public function similarity(TextbookStyle $other): float
    {
        $score = 0.0;
        if ($this->style->font === $other->font) {
            $score += 0.40;
        } elseif (TextbookParser::fontFamily($this->style->font) === TextbookParser::fontFamily($other->font)) {
            $score += 0.32;
        }
        $tolerance = max(0.30, $this->style->size * 0.025);
        $difference = abs($this->style->size - $other->size);
        $score += 0.35 * max(0.0, 1.0 - $difference / $tolerance);
        $score += $this->style->bold === $other->bold ? 0.10 : 0.0;
        $score += $this->style->italic === $other->italic ? 0.05 : 0.0;
        $score += $this->style->color === $other->color ? 0.10 : 0.0;
        return $score;
    }

    public function matches(PdfLine $line, float $threshold = 0.86): bool
    {
        return $this->similarity(TextbookParser::dominantStyle($line->spans)) >= $threshold;
    }
}

final class TextbookPart
{
    /** @var list<array{0:string,1:bool}> */
    public array $fragments = [];

    public function __construct(public string $title = '')
    {
    }

    public function add(string $text, bool $newParagraph = false): void
    {
        $text = TextbookParser::cleanText($text);
        if ($text !== '') {
            $this->fragments[] = [$text, $newParagraph];
        }
    }

    /** @return array{title:string,text:string} */
    public function value(): array
    {
        return [
            'title' => TextbookParser::cleanText($this->title),
            'text' => TextbookParser::joinFragments($this->fragments),
        ];
    }
}

final class TextbookParagraph
{
    /** @var list<TextbookPart> */
    public array $parts;
    /** @var list<string> */
    public array $questions = [];

    public function __construct(public string $title)
    {
        $this->parts = [new TextbookPart()];
    }

    public function currentPart(): TextbookPart
    {
        return $this->parts[array_key_last($this->parts)];
    }

    public function newPart(string $title, string $initialText = ''): void
    {
        if (count($this->parts) === 1 && $this->parts[0]->title === '' && !$this->parts[0]->fragments) {
            $this->parts[0]->title = $title;
            if ($initialText !== '') {
                $this->parts[0]->add($initialText);
            }
            return;
        }
        $part = new TextbookPart($title);
        if ($initialText !== '') {
            $part->add($initialText);
        }
        $this->parts[] = $part;
    }

    /** @return array{book_id:int,paragraph_id:int,title:string,parts:list<array{title:string,text:string}>,questions:list<string>} */
    public function value(int $bookId, int $paragraphId): array
    {
        $parts = [];
        foreach ($this->parts as $part) {
            if ($part->title !== '' || $part->fragments) {
                $parts[] = $part->value();
            }
        }
        return [
            'book_id' => $bookId,
            'paragraph_id' => $paragraphId,
            'title' => TextbookParser::normalizeTitle($this->title),
            'parts' => $parts,
            'questions' => $this->questions,
        ];
    }
}
