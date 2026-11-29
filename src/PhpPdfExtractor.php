<?php
declare(strict_types=1);

require_once __DIR__ . '/TextbookParser.php';

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
}

/**
 * Текст PDF без внешних программ: smalot/pdfparser.
 * У каждого фрагмента есть имя шрифта, кегль и координаты (жирность — по имени шрифта).
 * Цвет заливки библиотека не отдаёт, поэтому он считается чёрным.
 */
final class PhpPdfExtractor
{
    /**
     * @return list<PdfLine>
     */
    public function extract(string $pdfPath, ?string $pages = null): array
    {
        if (!is_file($pdfPath)) {
            throw new TextbookParseException('Файл PDF не найден.');
        }
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new TextbookParseException('Не найден разборщик PDF. Загрузите на хостинг папку vendor.');
        }
        try {
            $config = new \Smalot\PdfParser\Config();
            $config->setDataTmFontInfoHasToBeIncluded(true);
            $document = (new \Smalot\PdfParser\Parser([], $config))->parseFile($pdfPath);
        } catch (Throwable $error) {
            $message = $error->getMessage();
            if (stripos($message, 'encrypt') !== false || stripos($message, 'password') !== false) {
                throw new TextbookParseException('PDF защищён паролем; сначала снимите защиту.');
            }
            throw new TextbookParseException('Не удалось прочитать PDF.');
        }

        $documentPages = $document->getPages();
        $selected = null;
        if ($pages !== null && trim($pages) !== '') {
            $selected = array_flip(TextbookParser::selectedPages($pages, count($documentPages)));
        }

        $lines = [];
        $number = 0;
        foreach ($documentPages as $pageIndex => $page) {
            if ($selected !== null && !isset($selected[$pageIndex])) {
                continue;
            }
            $height = $this->pageHeight($page);
            $fonts = $this->fontNames($page);
            $current = null;
            foreach ($page->getDataTm() as $item) {
                if (!is_array($item) || !isset($item[0], $item[1])) {
                    continue;
                }
                $text = $this->itemText($item[1]);
                if ($text === '') {
                    continue;
                }
                $matrix = $item[0];
                $fontId = isset($item[2]) ? ltrim((string)$item[2], '/') : '';
                $fontSize = isset($item[3]) ? (float)$item[3] : 0.0;
                $scale = abs((float)($matrix[3] ?? 1));
                if ($scale < 0.01) {
                    $scale = abs((float)($matrix[0] ?? 1));
                }
                $size = $fontSize > 0 ? $fontSize * ($scale > 0 ? $scale : 1.0) : $scale;
                $name = $fonts[$fontId] ?? $fontId;
                $y = $height - (float)($matrix[5] ?? 0);
                $chunk = [
                    'x' => (float)($matrix[4] ?? 0),
                    'y' => $y,
                    'text' => $text,
                    'font' => $name !== '' ? $name : 'Unknown',
                    'size' => $size,
                    'flags' => self::flags($name),
                ];
                if (
                    $current === null
                    || abs($chunk['y'] - $current['y']) > max(2.5, $chunk['size'] * 0.35)
                ) {
                    if ($current !== null) {
                        $built = $this->buildLine($pageIndex, $number, $current, $height);
                        if ($built !== null) {
                            $lines[] = $built;
                            $number++;
                        }
                    }
                    $current = ['y' => $chunk['y'], 'spans' => [$chunk]];
                } else {
                    $current['spans'][] = $chunk;
                }
            }
            if ($current !== null) {
                $built = $this->buildLine($pageIndex, $number, $current, $height);
                if ($built !== null) {
                    $lines[] = $built;
                    $number++;
                }
            }
        }
        if (!$lines) {
            throw new TextbookParseException('В выбранных страницах нет извлекаемого текста. Скан без OCR не поддерживается.');
        }
        return $lines;
    }

    /** @return array<string,string> */
    private function fontNames(\Smalot\PdfParser\Page $page): array
    {
        $names = [];
        foreach ($page->getFonts() as $id => $font) {
            $name = $font->getName();
            $names[ltrim((string)$id, '/')] = $name !== '' && $name !== '[Unknown]' ? $name : (string)$id;
        }
        return $names;
    }

    private function pageHeight(\Smalot\PdfParser\Page $page): float
    {
        $box = $page->getDetails()['MediaBox'] ?? null;
        if (is_array($box) && count($box) >= 4) {
            return max(1.0, (float)$box[3] - (float)$box[1]);
        }
        return 842.0;
    }

    private function itemText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }
        $text = '';
        foreach ($value as $part) {
            if (is_string($part)) {
                $text .= $part;
            } elseif (is_array($part) && isset($part['c']) && is_string($part['c'])) {
                $text .= $part['c'];
            }
        }
        return $text;
    }

    /**
     * @param array{y:float,spans:list<array{x:float,y:float,text:string,font:string,size:float,flags:int}>} $current
     */
    private function buildLine(int $page, int $number, array $current, float $height): ?PdfLine
    {
        $spans = [];
        $x0 = null;
        foreach ($current['spans'] as $chunk) {
            if (trim($chunk['text']) === '' && $chunk['text'] !== ' ') {
                continue;
            }
            $spans[] = new PdfSpan($chunk['text'], $chunk['font'], $chunk['size'], $chunk['flags'], 0);
            $x0 = $x0 === null ? $chunk['x'] : min($x0, $chunk['x']);
        }
        if (!$spans) {
            return null;
        }
        $line = new PdfLine($page, $number, $x0 ?? 0.0, $current['y'], ($x0 ?? 0.0) + 10, $current['y'] + 10, $spans, $height);
        return $line->text() !== '' ? $line : null;
    }

    public static function flags(string $name): int
    {
        $flags = 0;
        if (preg_match('/bold|black|heavy|semibold|demi|extrabold/i', $name) === 1) {
            $flags |= 16;
        }
        if (preg_match('/italic|oblique|kursiv/i', $name) === 1) {
            $flags |= 2;
        }
        return $flags;
    }
}
