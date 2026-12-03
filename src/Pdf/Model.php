<?php
declare(strict_types=1);

/** Общие структуры для разбора PDF: фрагмент текста, строка, стиль и источник строк. */

const PDF_FLAG_ITALIC = 2;
const PDF_FLAG_BOLD = 16;

/** Нормализует текст: убирает служебные символы и схлопывает пробелы. */
function pdfCleanText(string $value): string
{
    if (class_exists('Normalizer')) {
        $value = Normalizer::normalize($value, Normalizer::FORM_KC) ?: $value;
    }
    $value = preg_replace('/\x{00AD}(?=\s*$)/u', '-', $value) ?? $value;
    $value = str_replace(["\u{00AD}", "\u{200B}"], '', $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

/** Форма для поиска: без пробелов и пунктуации, без различий регистра и ё/е. */
function pdfCompact(string $value): string
{
    if (class_exists('Normalizer')) {
        $value = Normalizer::normalize($value, Normalizer::FORM_KC) ?: $value;
    }
    $value = str_replace('ё', 'е', mb_strtolower($value));
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
}

final class PdfSpan
{
    public function __construct(
        public readonly string $text,
        public readonly string $font,
        public readonly float $size,
        public readonly int $flags = 0,
        public readonly int $color = 0,
    ) {
    }

    public function bold(): bool
    {
        return ($this->flags & PDF_FLAG_BOLD) !== 0 || preg_match('/bold|black|heavy|semibold|demi|extrabold/i', $this->font) === 1;
    }

    public function italic(): bool
    {
        return ($this->flags & PDF_FLAG_ITALIC) !== 0 || preg_match('/italic|oblique|kursiv/i', $this->font) === 1;
    }
}

final class PdfStyle
{
    public function __construct(
        public readonly string $font,
        public readonly float $size,
        public readonly bool $bold,
        public readonly bool $italic,
        public readonly int $color,
    ) {
    }

    public function key(): string
    {
        return implode('|', [$this->font, $this->size, (int)$this->bold, (int)$this->italic, $this->color]);
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }

    public function toArray(): array
    {
        return ['font' => $this->font, 'size' => round($this->size, 2), 'bold' => $this->bold, 'italic' => $this->italic, 'color' => $this->color];
    }

    /** Стиль, которым набрано больше всего символов (при равенстве — встретившийся первым). */
    public static function dominant(array $spans): self
    {
        $weights = [];
        $styles = [];
        foreach ($spans as $span) {
            $style = new self($span->font, round($span->size, 2), $span->bold(), $span->italic(), $span->color);
            $key = $style->key();
            $styles[$key] ??= $style;
            $weights[$key] = ($weights[$key] ?? 0) + max(1, mb_strlen(pdfCompact($span->text)));
        }
        arsort($weights, SORT_NUMERIC);
        return $styles[array_key_first($weights)];
    }
}

final class PdfLine
{
    private ?string $text = null;
    private ?PdfStyle $style = null;

    /** @param list<PdfSpan> $spans  @param array{float,float,float,float} $bbox */
    public function __construct(
        public readonly int $page,
        public readonly array $bbox,
        public readonly array $spans,
        public readonly float $pageHeight,
    ) {
    }

    public function text(): string
    {
        return $this->text ??= pdfCleanText(implode('', array_map(static fn(PdfSpan $s): string => $s->text, $this->spans)));
    }

    public function x0(): float
    {
        return $this->bbox[0];
    }

    public function y0(): float
    {
        return $this->bbox[1];
    }

    public function style(): PdfStyle
    {
        return $this->style ??= PdfStyle::dominant($this->spans);
    }

    public function size(): float
    {
        return $this->style()->size;
    }
}

/** Источник строк с текстом и стилями из PDF. */
interface PdfStyleSource
{
    public function name(): string;

    /** @return list<PdfLine> только строки с непустым текстом */
    public function lines(string $pdfPath, ?string $pages): array;
}

/** Выбор страниц по выражению вида «1,3,5-10». */
final class PdfPages
{
    /** @return list<int> нулевые номера страниц по возрастанию */
    public static function select(?string $expression, int $pageCount): array
    {
        if ($expression === null || trim($expression) === '') {
            return $pageCount > 0 ? range(0, $pageCount - 1) : [];
        }
        $selected = [];
        foreach (explode(',', $expression) as $chunk) {
            $chunk = trim($chunk);
            if (!preg_match('/^(\d+)(?:\s*-\s*(\d+))?$/', $chunk, $m)) {
                throw new InvalidArgumentException('Неверный диапазон страниц. Пример: 1,3,5-10');
            }
            $first = (int)$m[1];
            $last = (int)($m[2] ?? $first);
            if ($first < 1 || $last < $first || $last > $pageCount) {
                throw new InvalidArgumentException("Диапазон страниц вне PDF: $chunk; всего страниц: $pageCount");
            }
            for ($p = $first - 1; $p < $last; $p++) {
                $selected[$p] = $p;
            }
        }
        ksort($selected);
        return array_values($selected);
    }
}
