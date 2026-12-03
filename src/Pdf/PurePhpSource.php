<?php
declare(strict_types=1);

require_once __DIR__ . '/Model.php';

/**
 * Источник строк на чистом PHP (lib/pdfparser, без внешних бинарей).
 * Берёт у smalot/pdfparser позицию, шрифт и кегль каждого текстового фрагмента и собирает из них строки.
 * Ограничения: цвет текста не определяется (всегда 0), положение по вертикали приблизительное.
 */
final class PurePhpSource implements PdfStyleSource
{
    /** Средняя ширина символа в долях кегля — для оценки пробела между фрагментами. */
    private const AVG_CHAR_WIDTH = 0.5;

    public function name(): string
    {
        return 'PHP (smalot/pdfparser)';
    }

    public static function register(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, 'Smalot\\PdfParser\\')) {
                $file = dirname(__DIR__, 2) . '/lib/pdfparser/src/' . str_replace('\\', '/', $class) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }

    public function lines(string $pdfPath, ?string $pages): array
    {
        self::register();
        $config = new \Smalot\PdfParser\Config();
        $config->setDataTmFontInfoHasToBeIncluded(true);
        $config->setRetainImageContent(false);
        try {
            $document = (new \Smalot\PdfParser\Parser([], $config))->parseFile($pdfPath);
            $allPages = $document->getPages();
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Не удалось прочитать PDF: ' . $e->getMessage(), 0, $e);
        }

        $lines = [];
        foreach (PdfPages::select($pages, count($allPages)) as $pageIndex) {
            $page = $allPages[$pageIndex];
            try {
                $height = self::pageHeight($page);
                $entries = $page->getDataTm();
            } catch (\Throwable) {
                continue; // повреждённая страница не должна ронять весь разбор
            }
            $fonts = [];
            $current = null; // ['y'=>float, 'size'=>float, 'x0'=>float, 'spans'=>[], 'end'=>float]
            foreach ($entries as $entry) {
                [$tm, $text] = $entry;
                $fontId = ltrim((string)($entry[2] ?? ''), '/');
                $fontSize = (float)($entry[3] ?? 1);
                $text = (string)$text;
                if (trim($text) === '') {
                    continue;
                }
                $vScale = abs((float)($tm[3] ?? 1)) ?: hypot((float)($tm[0] ?? 1), (float)($tm[1] ?? 0));
                $size = round(abs($fontSize) * $vScale, 2);
                if ($size <= 0) {
                    continue;
                }
                $x = (float)($tm[4] ?? 0);
                $y = (float)($tm[5] ?? 0);
                $fonts[$fontId] ??= self::fontInfo($page, $fontId);
                [$name, $flags] = $fonts[$fontId];

                $sameLine = $current !== null && abs($current['y'] - $y) <= max(1.5, $size * 0.35);
                if (!$sameLine) {
                    if ($current !== null) {
                        $lines[] = self::buildLine($pageIndex, $current, $height);
                    }
                    $current = ['y' => $y, 'size' => $size, 'x0' => $x, 'spans' => [], 'end' => $x];
                } elseif ($x - $current['end'] > $size * 0.2 && !str_starts_with($text, ' ')) {
                    $text = ' ' . $text; // фрагменты разнесены по горизонтали — между ними пробел
                }
                $current['spans'][] = new PdfSpan($text, $name, $size, $flags, 0);
                $current['size'] = max($current['size'], $size);
                $current['end'] = $x + mb_strlen($text) * $size * self::AVG_CHAR_WIDTH;
            }
            if ($current !== null) {
                $lines[] = self::buildLine($pageIndex, $current, $height);
            }
        }
        return array_values(array_filter($lines, static fn(PdfLine $l): bool => $l->text() !== ''));
    }

    private static function buildLine(int $page, array $line, float $pageHeight): PdfLine
    {
        $top = $pageHeight - ($line['y'] + $line['size'] * 0.8); // PDF считает от нижнего края, парсер — от верхнего
        $width = max(1.0, $line['end'] - $line['x0']);
        return new PdfLine($page, [$line['x0'], $top, $line['x0'] + $width, $top + $line['size']], $line['spans'], $pageHeight);
    }

    private static function pageHeight(\Smalot\PdfParser\Page $page): float
    {
        $box = $page->get('MediaBox');
        $values = method_exists($box, 'getContent') ? $box->getContent() : [];
        if (is_array($values) && count($values) === 4) {
            $nums = array_map(static fn($v): float => (float)(is_object($v) ? $v->getContent() : $v), $values);
            return abs($nums[3] - $nums[1]) ?: 842.0;
        }
        return 842.0;
    }

    /** @return array{string,int} имя шрифта и флаги в семантике PyMuPDF (16 — жирный, 2 — курсив) */
    private static function fontInfo(\Smalot\PdfParser\Page $page, string $fontId): array
    {
        $name = $fontId;
        $flags = 0;
        try {
            $font = $page->getFont($fontId);
            if ($font === null) {
                return [$name, $flags];
            }
            $name = ltrim((string)$font->getName(), '/') ?: $fontId;
            $descriptor = $font->get('FontDescriptor');
            if (!method_exists($descriptor, 'get') && method_exists($font, 'get')) {
                $descendants = $font->get('DescendantFonts');
                $descriptor = method_exists($descendants, 'get') ? $descendants->get('FontDescriptor') : null;
            }
            if ($descriptor !== null && method_exists($descriptor, 'get')) {
                $pdfFlags = (int)self::value($descriptor->get('Flags'));
                $weight = (int)self::value($descriptor->get('FontWeight'));
                $angle = (float)self::value($descriptor->get('ItalicAngle'));
                if (($pdfFlags & 0x40000) !== 0 || $weight >= 600) {
                    $flags |= PDF_FLAG_BOLD;
                }
                if (($pdfFlags & 0x40) !== 0 || $angle !== 0.0) {
                    $flags |= PDF_FLAG_ITALIC;
                }
            }
        } catch (\Throwable) {
            // стиль определится по имени шрифта
        }
        return [$name, $flags];
    }

    private static function value(mixed $element): mixed
    {
        return is_object($element) && method_exists($element, 'getContent') ? $element->getContent() : $element;
    }
}
