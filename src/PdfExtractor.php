<?php
declare(strict_types=1);

require_once __DIR__ . '/TextbookParser.php';
require_once __DIR__ . '/PhpPdfExtractor.php';

/**
 * Строки PDF: по умолчанию чистый PHP (smalot/pdfparser), без внешних программ.
 * PDF_EXTRACTOR=mutool или auto использует mutool, если proc_open разрешён и программа есть;
 * при любой ошибке остаётся чистый PHP.
 */
final class PdfExtractor
{
    public function __construct(private readonly string $binary = '')
    {
    }

    public function binary(): string
    {
        if ($this->binary !== '') {
            return $this->binary;
        }
        return env('MUTOOL_BIN', 'mutool') ?? 'mutool';
    }

    /** proc_open в списке disable_functions или функции нет — вызывать её нельзя. */
    public static function commandEnabled(string $name, ?string $disabled = null): bool
    {
        if (!function_exists($name)) {
            return false;
        }
        $list = $disabled ?? (string)ini_get('disable_functions');
        if ($list === '') {
            return true;
        }
        foreach (array_map('trim', explode(',', strtolower($list))) as $item) {
            if ($item === strtolower($name)) {
                return false;
            }
        }
        return true;
    }

    public function mutoolAvailable(): bool
    {
        if (!self::commandEnabled('proc_open')) {
            return false;
        }
        $binary = $this->binary();
        if (str_contains($binary, '/')) {
            return is_executable($binary);
        }
        try {
            $result = $this->run([$binary, '-v'], 10);
        } catch (Throwable) {
            return false;
        }
        return $result['code'] === 0 || $result['code'] === 1 || str_contains($result['stderr'] . $result['stdout'], 'mutool');
    }

    /**
     * @return list<PdfLine>
     */
    public function extract(string $pdfPath, ?string $pages = null): array
    {
        $mode = strtolower(env('PDF_EXTRACTOR', 'php') ?? 'php');
        if (($mode === 'mutool' || $mode === 'auto') && $this->mutoolAvailable()) {
            try {
                return $this->extractWithMutool($pdfPath, $pages);
            } catch (TextbookParseException) {
                // На shared-хостинге mutool может отсутствовать или оборваться: остаётся чистый PHP.
            }
        }
        return (new PhpPdfExtractor())->extract($pdfPath, $pages);
    }

    /**
     * @return list<PdfLine>
     */
    private function extractWithMutool(string $pdfPath, ?string $pages): array
    {
        if (!is_file($pdfPath)) {
            throw new TextbookParseException('Файл PDF не найден.');
        }
        $binary = $this->binary();
        $pageCount = $this->pageCount($pdfPath);
        $pageArg = null;
        if ($pages !== null && trim($pages) !== '') {
            TextbookParser::selectedPages($pages, $pageCount);
            $pageArg = $this->mutoolPages($pages);
        }

        $xmlFile = tempnam(sys_get_temp_dir(), 'maxbot-pdf-');
        if ($xmlFile === false) {
            throw new TextbookParseException('Не удалось создать временный файл.');
        }
        $target = $xmlFile . '.xml';
        if (!@rename($xmlFile, $target)) {
            $target = $xmlFile;
        }

        $command = [$binary, 'draw', '-q', '-F', 'stext', '-o', $target, $pdfPath];
        if ($pageArg !== null) {
            $command[] = $pageArg;
        }
        try {
            $result = $this->run($command, 120);
            if (!is_file($target) || (int)filesize($target) === 0 || ($result['code'] !== 0 && $result['code'] !== -1 && !is_file($target))) {
                throw $this->mutoolError($result);
            }
            if ((int)filesize($target) > 80 * 1024 * 1024) {
                throw new TextbookParseException('PDF слишком большой для разбора. Укажите диапазон страниц.');
            }
            $lines = $this->parseXml($target);
        } finally {
            @unlink($target);
            @unlink($xmlFile);
        }
        if (!$lines) {
            throw new TextbookParseException('В выбранных страницах нет извлекаемого текста. Скан без OCR не поддерживается.');
        }
        return $lines;
    }

    /** @param array{code:int,stdout:string,stderr:string} $result */
    private function mutoolError(array $result): TextbookParseException
    {
        $message = trim($result['stderr'] . ' ' . $result['stdout']);
        $lower = strtolower($message);
        if (str_contains($lower, 'password') || str_contains($lower, 'encrypt')) {
            return new TextbookParseException('PDF защищён паролем; сначала снимите защиту.');
        }
        if ($result['code'] === 127 || str_contains($lower, 'not found') || str_contains($lower, 'no such file')) {
            return new TextbookParseException('На сервере не найден mutool. Установите пакет mupdf-tools.');
        }
        $short = preg_replace('/\s+/', ' ', $message) ?? '';
        if (mb_strlen($short) > 240) {
            $short = mb_substr($short, 0, 240) . '…';
        }
        return new TextbookParseException('Не удалось прочитать PDF.' . ($short !== '' ? ' ' . $short : ''));
    }

    private function pageCount(string $pdfPath): int
    {
        $result = $this->run([$this->binary(), 'info', $pdfPath], 30);
        if (preg_match('/Pages:\s*(\d+)/', $result['stdout'] . $result['stderr'], $match)) {
            return max(1, (int)$match[1]);
        }
        return 100000;
    }

    /** Оставляет только цифры, запятые и дефисы, чтобы аргумент mutool не стал командой оболочки. */
    private function mutoolPages(string $expression): string
    {
        $chunks = [];
        foreach (explode(',', $expression) as $chunk) {
            $chunk = trim($chunk);
            if (!preg_match('/^(\d+)(?:\s*-\s*(\d+))?$/', $chunk, $match)) {
                throw new TextbookParseException('Неверный диапазон страниц. Пример: 1,3,5-10');
            }
            $chunks[] = isset($match[2]) && $match[2] !== '' ? $match[1] . '-' . $match[2] : $match[1];
        }
        return implode(',', $chunks);
    }

    /** @return list<PdfLine> */
    private function parseXml(string $path): array
    {
        $reader = new XMLReader();
        if (!$reader->open($path, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new TextbookParseException('Не удалось разобрать текст PDF.');
        }
        $lines = [];
        $page = 0;
        $pageHeight = 842.0;
        $number = 0;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->name === 'page') {
                $id = (string)$reader->getAttribute('id');
                if (preg_match('/(\d+)/', $id, $match)) {
                    $page = (int)$match[1] - 1;
                }
                $height = $reader->getAttribute('height');
                if ($height !== null && $height !== '') {
                    $pageHeight = (float)$height;
                }
                continue;
            }
            if ($reader->name !== 'line') {
                continue;
            }
            $bbox = preg_split('/\s+/', trim((string)$reader->getAttribute('bbox'))) ?: [];
            $spans = $this->spansFromLine($reader->readOuterXml());
            if (!$spans) {
                continue;
            }
            $line = new PdfLine(
                $page,
                $number,
                isset($bbox[0]) ? (float)$bbox[0] : 0.0,
                isset($bbox[1]) ? (float)$bbox[1] : 0.0,
                isset($bbox[2]) ? (float)$bbox[2] : 0.0,
                isset($bbox[3]) ? (float)$bbox[3] : 0.0,
                $spans,
                $pageHeight
            );
            $number++;
            if ($line->text() !== '') {
                $lines[] = $line;
            }
        }
        $reader->close();
        return $lines;
    }

    /** @return list<PdfSpan> */
    private function spansFromLine(string $xml): array
    {
        $document = new DOMDocument();
        $loaded = @$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loaded) {
            return [];
        }
        $spans = [];
        foreach ($document->getElementsByTagName('font') as $font) {
            $name = (string)$font->getAttribute('name');
            $size = (float)$font->getAttribute('size');
            $text = '';
            $color = 0;
            foreach ($font->getElementsByTagName('char') as $char) {
                $text .= (string)$char->getAttribute('c');
                $parsed = self::colorInt((string)$char->getAttribute('color'));
                if ($parsed !== null) {
                    $color = $parsed;
                }
            }
            if ($text === '') {
                continue;
            }
            $flags = 0;
            if (preg_match('/bold|black|heavy|semibold|demi|extrabold/i', $name) === 1) {
                $flags |= 16;
            }
            if (preg_match('/italic|oblique|kursiv/i', $name) === 1) {
                $flags |= 2;
            }
            $spans[] = new PdfSpan($text, $name, $size, $flags, $color);
        }
        return $spans;
    }

    public static function colorInt(string $value): ?int
    {
        $value = trim($value);
        if (preg_match('/^#?([0-9a-fA-F]{6})$/', $value, $match)) {
            return hexdec($match[1]);
        }
        return null;
    }

    /**
     * @param list<string> $command
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function run(array $command, int $timeout): array
    {
        if (!self::commandEnabled('proc_open')) {
            return ['code' => 127, 'stdout' => '', 'stderr' => 'proc_open отключён'];
        }
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['code' => 127, 'stdout' => '', 'stderr' => 'mutool не запустился'];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $status = proc_get_status($process);
            $stdout .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new TextbookParseException('Разбор PDF занял слишком много времени. Укажите диапазон страниц.');
            }
            usleep(100000);
        }
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
