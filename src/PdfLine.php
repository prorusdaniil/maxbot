<?php
declare(strict_types=1);

/** Фрагмент строки PDF: шрифт, кегль, флаги начертания и цвет. */
final class PdfSpan
{
    public function __construct(
        public readonly string $text,
        public readonly string $font,
        public readonly float $size,
        public readonly int $flags,
        public readonly int $color
    ) {
    }

    public function bold(): bool
    {
        return ($this->flags & 16) !== 0 || preg_match('/bold|black|heavy|semibold|demi|extrabold/i', $this->font) === 1;
    }

    public function italic(): bool
    {
        return ($this->flags & 2) !== 0 || preg_match('/italic|oblique|kursiv/i', $this->font) === 1;
    }
}

/** Строка PDF с координатами и фрагментами разного начертания. */
final class PdfLine
{
    /** @param list<PdfSpan> $spans */
    public function __construct(
        public readonly int $page,
        public readonly int $number,
        public readonly float $x0,
        public readonly float $y0,
        public readonly float $x1,
        public readonly float $y1,
        public readonly array $spans,
        public readonly float $pageHeight
    ) {
    }

    public function text(): string
    {
        $raw = '';
        foreach ($this->spans as $span) {
            $raw .= $span->text;
        }
        return TextbookParser::cleanText($raw);
    }

    public function size(): float
    {
        return TextbookParser::dominantStyle($this->spans)->size;
    }
}
