<?php
declare(strict_types=1);

require_once __DIR__ . '/Model.php';
require_once __DIR__ . '/PurePhpSource.php';

/**
 * Источник строк через внешний бинарь: mutool (stext XML) или pdftohtml (-xml).
 * Точнее чистого PHP: цвет, реальные границы строк. Бинарь ищется автоматически.
 */
final class ExternalToolSource implements PdfStyleSource
{
    private const SEARCH_DIRS = ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin', '/bin'];
    private const TIMEOUT_SECONDS = 150;

    private function __construct(private readonly string $tool, private readonly string $binary)
    {
    }

    /** Возвращает источник, если на сервере есть mutool или pdftohtml. */
    public static function detect(): ?self
    {
        foreach (['mutool', 'pdftohtml'] as $tool) {
            $path = self::which($tool);
            if ($path !== null) {
                return new self($tool, $path);
            }
        }
        return null;
    }

    public function name(): string
    {
        return $this->tool . ' (' . $this->binary . ')';
    }

    private static function which(string $tool): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        foreach (self::SEARCH_DIRS as $dir) {
            if (@is_executable("$dir/$tool")) {
                return "$dir/$tool";
            }
        }
        return null;
    }

    public function lines(string $pdfPath, ?string $pages): array
    {
        $dir = sys_get_temp_dir() . '/maxbot_pdf_' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException('Не удалось создать временный каталог.');
        }
        try {
            return $this->tool === 'mutool' ? $this->viaMutool($pdfPath, $pages, $dir) : $this->viaPdftohtml($pdfPath, $pages, $dir);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function viaMutool(string $pdf, ?string $pages, string $dir): array
    {
        $out = "$dir/out.xml";
        $range = $pages !== null && trim($pages) !== '' ? [preg_replace('/\s+/', '', $pages)] : [];
        $this->run([$this->binary, 'convert', '-F', 'stext', '-o', $out, $pdf, ...$range]);
        if (!is_file($out)) {
            throw new InvalidArgumentException('mutool не создал результат: проверьте, что это корректный текстовый PDF.');
        }
        // Номера страниц в stext идут подряд по выбранным; сопоставляем с исходными.
        $selected = $range === [] ? null : $this->expandPages($pages);
        return $this->parseStext($out, $selected);
    }

    private function viaPdftohtml(string $pdf, ?string $pages, string $dir): array
    {
        $args = [$this->binary, '-xml', '-i', '-q', '-nodrm'];
        $selected = null;
        if ($pages !== null && trim($pages) !== '') {
            $selected = $this->expandPages($pages);
            array_push($args, '-f', (string)(min($selected) + 1), '-l', (string)(max($selected) + 1));
        }
        $this->run([...$args, $pdf, "$dir/out"]);
        if (!is_file("$dir/out.xml")) {
            throw new InvalidArgumentException('pdftohtml не создал результат: проверьте, что это корректный текстовый PDF.');
        }
        return $this->parsePdftohtml("$dir/out.xml", $selected);
    }

    /** @return list<int> нулевые номера страниц (без проверки верхней границы — её проверит бинарь) */
    private function expandPages(string $expression): array
    {
        return PdfPages::select($expression, 100000);
    }

    /** @param list<string> $command */
    private function run(array $command): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Не удалось запустить ' . $this->tool);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = time() + self::TIMEOUT_SECONDS;
        $stderr = '';
        while (true) {
            $status = proc_get_status($process);
            $stderr .= (string)stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            if (!$status['running']) {
                break;
            }
            if (time() > $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException('Разбор PDF занял слишком много времени.');
            }
            usleep(50000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 && $code !== -1) {
            throw new InvalidArgumentException('Не удалось прочитать PDF: ' . mb_substr(trim($stderr), 0, 300));
        }
    }

    /** @param ?list<int> $selected */
    private function parseStext(string $file, ?array $selected): array
    {
        $reader = new XMLReader();
        $reader->open($file, null, LIBXML_PARSEHUGE | LIBXML_NONET);
        $lines = [];
        $pageIndex = -1;
        $pageNumber = 0;
        $height = 842.0;
        $bbox = null;
        $spans = [];
        $font = '';
        $size = 0.0;
        $text = '';
        $color = 0;
        $flush = function () use (&$spans, &$text, &$font, &$size, &$color): void {
            if ($text !== '') {
                $spans[] = new PdfSpan($text, $font, $size, 0, $color);
            }
            $text = '';
        };

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->name) {
                    case 'page':
                        $pageIndex++;
                        $pageNumber = $selected[$pageIndex] ?? $pageIndex;
                        $height = (float)($reader->getAttribute('height') ?? 842);
                        break;
                    case 'line':
                        $bbox = array_map('floatval', explode(' ', (string)$reader->getAttribute('bbox')));
                        $spans = [];
                        $text = '';
                        break;
                    case 'font':
                        $flush();
                        $font = (string)$reader->getAttribute('name');
                        $size = (float)$reader->getAttribute('size');
                        break;
                    case 'char':
                        $c = (string)$reader->getAttribute('c');
                        $col = (string)$reader->getAttribute('color');
                        $colorValue = $col !== '' ? (int)hexdec(ltrim($col, '#')) : 0;
                        if ($colorValue !== $color) {
                            $flush();
                            $color = $colorValue;
                        }
                        $text .= $c;
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->name === 'font') {
                    $flush();
                } elseif ($reader->name === 'line' && $bbox !== null && count($bbox) === 4) {
                    $flush();
                    $line = new PdfLine($pageNumber, [$bbox[0], $bbox[1], $bbox[2], $bbox[3]], $spans, $height);
                    if ($line->text() !== '') {
                        $lines[] = $line;
                    }
                    $bbox = null;
                }
            }
        }
        $reader->close();
        return $lines;
    }

    /** @param ?list<int> $selected */
    private function parsePdftohtml(string $file, ?array $selected): array
    {
        $reader = new XMLReader();
        $reader->open($file, null, LIBXML_PARSEHUGE | LIBXML_NONET);
        $fonts = [];
        $lines = [];
        $page = 0;
        $height = 842.0;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->name === 'page') {
                $page = (int)$reader->getAttribute('number') - 1;
                $height = (float)$reader->getAttribute('height');
            } elseif ($reader->name === 'fontspec') {
                $fonts[(string)$reader->getAttribute('id')] = [
                    (string)$reader->getAttribute('family'),
                    (float)$reader->getAttribute('size'),
                    (int)hexdec(ltrim((string)$reader->getAttribute('color'), '#')),
                ];
            } elseif ($reader->name === 'text') {
                if ($selected !== null && !in_array($page, $selected, true)) {
                    continue;
                }
                [$family, $size, $color] = $fonts[(string)$reader->getAttribute('font')] ?? ['', 10.0, 0];
                $top = (float)$reader->getAttribute('top');
                $left = (float)$reader->getAttribute('left');
                $width = (float)$reader->getAttribute('width');
                $lineHeight = (float)$reader->getAttribute('height');
                $inner = $reader->readInnerXml();
                // <b>/<i> внутри строки превращаем в отдельные фрагменты со своими флагами.
                $spans = [];
                preg_match_all('/(<b>|<\/b>|<i>|<\/i>)|([^<]+)|<[^>]+>/u', $inner, $tokens, PREG_SET_ORDER);
                $b = $i = 0;
                foreach ($tokens as $t) {
                    if (($t[1] ?? '') !== '') {
                        match ($t[1]) { '<b>' => $b++, '</b>' => $b = max(0, $b - 1), '<i>' => $i++, default => $i = max(0, $i - 1) };
                    } elseif (($t[2] ?? '') !== '') {
                        $flags = ($b > 0 ? PDF_FLAG_BOLD : 0) | ($i > 0 ? PDF_FLAG_ITALIC : 0);
                        $spans[] = new PdfSpan(html_entity_decode($t[2], ENT_QUOTES | ENT_XML1, 'UTF-8'), $family, $size, $flags, $color);
                    }
                }
                if ($spans !== []) {
                    $line = new PdfLine($page, [$left, $top, $left + $width, $top + $lineHeight], $spans, $height);
                    if ($line->text() !== '') {
                        $lines[] = $line;
                    }
                }
            }
        }
        $reader->close();
        return $lines;
    }
}

/** Выбирает лучший доступный источник стилей. */
final class PdfSources
{
    public static function pick(): PdfStyleSource
    {
        return ExternalToolSource::detect() ?? new PurePhpSource();
    }
}
