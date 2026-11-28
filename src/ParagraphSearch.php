<?php
declare(strict_types=1);

/**
 * Нечёткий поиск параграфа по теме без нейросети.
 * Учитывает регистр, «ё/е», окончания русских слов, мелкие опечатки
 * и совпадения в названии (важнее) и в тексте параграфа.
 */
final class ParagraphSearch
{
    public const LIMIT = 5;

    /** Ниже этого итог не показываем: случайные похожие куски текста. */
    private const MIN_SCORE = 0.7;

    /** Совпадение в названии важнее, чем такое же слово в тексте. */
    private const TITLE_WEIGHT = 3.0;

    /** Сколько разных слов текста сравнивать — начало параграфа обычно называет тему. */
    private const MAX_TEXT_TOKENS = 800;

    private const MAX_QUERY_TOKENS = 8;

    /** Служебные слова и команды, которые не должны решать, нашёлся ли параграф. */
    private const STOP_WORDS = [
        'и', 'в', 'во', 'на', 'но', 'а', 'о', 'об', 'обо', 'от', 'до', 'по', 'под', 'при', 'про',
        'для', 'без', 'из', 'изо', 'к', 'ко', 'с', 'со', 'у', 'за', 'над', 'не', 'ни', 'же', 'ли',
        'бы', 'то', 'это', 'как', 'что', 'чтобы', 'или', 'если', 'где', 'когда', 'еще', 'ещё',
        'он', 'она', 'оно', 'они', 'мы', 'вы', 'ты', 'я', 'его', 'ее', 'её', 'их', 'мне', 'меня',
        'нам', 'нас', 'вам', 'вас', 'уже', 'так', 'очень', 'тоже', 'только', 'более', 'менее',
        'самый', 'самая', 'самое', 'самые', 'свой', 'своя', 'свои', 'этот', 'эта', 'эти', 'тот',
        'та', 'те', 'быть', 'был', 'была', 'были', 'есть', 'параграф', 'параграфа', 'параграфе',
        'параграфы', 'параграфов', 'тему', 'теме', 'тема', 'темы', 'найди', 'найти', 'поиск',
        'ищу', 'хочу', 'пожалуйста', 'расскажи', 'расскажите', 'покажи', 'покажите', 'книгу',
        'учебник', 'класс', 'классе',
    ];

    /**
     * Окончания — от длинных к коротким не сортируем здесь: suffixes() упорядочит.
     * Срезается одно окончание, если основа остаётся не короче 4 букв.
     */
    private const SUFFIXES = [
        'ского', 'скому', 'скими', 'иями', 'ение', 'ание', 'ость', 'есть', 'ство', 'ства',
        'ский', 'ская', 'ское', 'ские', 'ного', 'ному', 'ными', 'ями', 'ами', 'ого', 'ему',
        'ому', 'ыми', 'ими', 'ный', 'ная', 'ное', 'ные', 'ией', 'ая', 'яя', 'ое', 'ее', 'ые',
        'ие', 'ой', 'ый', 'ий', 'ую', 'юю', 'ом', 'ем', 'ах', 'ях', 'ов', 'ев', 'ам', 'ям',
        'ия', 'ья', 'ию', 'ью', 'ии', 'ей', 'ье', 'ою', 'ею', 'а', 'я', 'ы', 'и', 'о', 'е',
        'у', 'ю', 'ь',
    ];

    /**
     * @param list<array{id:int,title:string,text?:string}> $paragraphs
     * @return list<array{id:int,title:string,score:float}>
     */
    public static function search(string $query, array $paragraphs, int $limit = self::LIMIT): array
    {
        $tokens = array_slice(self::contentTokens($query), 0, self::MAX_QUERY_TOKENS);
        if ($tokens === []) {
            return [];
        }
        $phrase = implode(' ', $tokens);
        $scored = [];
        foreach ($paragraphs as $paragraph) {
            $title = trim((string)($paragraph['title'] ?? ''));
            $id = (int)($paragraph['id'] ?? 0);
            if ($id <= 0 || $title === '') {
                continue;
            }
            $prepared = self::prepare($title, (string)($paragraph['text'] ?? ''));
            $score = self::score($tokens, $phrase, $prepared);
            if ($score >= self::MIN_SCORE) {
                $scored[] = ['id' => $id, 'title' => $title, 'score' => $score];
            }
        }
        usort($scored, fn(array $a, array $b): int => $b['score'] <=> $a['score'] ?: $a['id'] <=> $b['id']);
        if ($scored === []) {
            return [];
        }

        // Если есть очень точное название, слабые «похоже на текст» не показываем.
        $cutoff = max(self::MIN_SCORE, $scored[0]['score'] * 0.45);
        $result = [];
        foreach ($scored as $row) {
            if ($row['score'] < $cutoff) {
                break;
            }
            $result[] = $row;
            if (count($result) >= $limit) {
                break;
            }
        }
        return $result;
    }

    /** Есть ли в запросе хоть одно слово, по которому стоит искать. */
    public static function hasQuery(string $query): bool
    {
        return self::contentTokens($query) !== [];
    }

    /** @param list<string> $tokens @param array{titleNorm:string,titleWords:list<string>,textWords:list<string>,titleSet:array<string,true>,textSet:array<string,true>,titleStems:array<string,true>,textStems:array<string,true>} $prepared */
    private static function score(array $tokens, string $phrase, array $prepared): float
    {
        $raw = 0.0;
        $matched = 0;
        foreach ($tokens as $token) {
            $titleScore = self::bestAgainst($token, $prepared['titleWords'], $prepared['titleSet'], $prepared['titleStems'], true);
            $titlePoints = $titleScore * self::TITLE_WEIGHT;
            if ($titlePoints >= 1.0) {
                $part = $titlePoints;
            } else {
                $textScore = self::bestAgainst($token, $prepared['textWords'], $prepared['textSet'], $prepared['textStems'], false);
                $part = max($titlePoints, $textScore);
            }
            if ($part >= 0.62) {
                $matched++;
                $raw += $part;
            }
        }
        if ($matched === 0) {
            return 0.0;
        }
        $score = $raw * ($matched / count($tokens));
        if (count($tokens) >= 2 && mb_strlen($phrase) >= 5 && str_contains($prepared['titleNorm'], $phrase)) {
            $score += 1.5;
        }
        return $score;
    }

    /** @return array{titleNorm:string,titleWords:list<string>,textWords:list<string>,titleSet:array<string,true>,textSet:array<string,true>,titleStems:array<string,true>,textStems:array<string,true>} */
    private static function prepare(string $title, string $text): array
    {
        $titleNorm = self::normalize($title);
        $titleWords = self::contentTokens($titleNorm, true);
        $textWords = array_slice(self::contentTokens(self::normalize(mb_substr($text, 0, 20000)), true), 0, self::MAX_TEXT_TOKENS);
        return [
            'titleNorm' => $titleNorm,
            'titleWords' => $titleWords,
            'textWords' => $textWords,
            'titleSet' => array_fill_keys($titleWords, true),
            'textSet' => array_fill_keys($textWords, true),
            'titleStems' => array_fill_keys(array_map(self::stem(...), $titleWords), true),
            'textStems' => array_fill_keys(array_map(self::stem(...), $textWords), true),
        ];
    }

    /**
     * @param list<string> $words
     * @param array<string,true> $set
     * @param array<string,true> $stems
     */
    private static function bestAgainst(string $query, array $words, array $set, array $stems, bool $fullFuzzy): float
    {
        if (isset($set[$query])) {
            return 1.0;
        }
        $queryStem = self::stem($query);
        if (isset($stems[$queryStem])) {
            return 0.95;
        }
        $best = 0.0;
        $queryInitial = mb_substr($queryStem, 0, 1);
        foreach ($words as $word) {
            $wordStem = self::stem($word);
            $morph = self::morphologyScore($queryStem, $wordStem);
            if ($morph > $best) {
                $best = $morph;
            }
            $sameStart = $queryInitial !== '' && $queryInitial === mb_substr($wordStem, 0, 1);
            if ($fullFuzzy || $sameStart) {
                $maxDistance = self::maxDistance($queryStem, $wordStem);
                if ($maxDistance > 0) {
                    $distance = self::levenshteinLimited($queryStem, $wordStem, $maxDistance);
                    if ($distance <= $maxDistance) {
                        $levScore = $distance === 1 ? 0.74 : 0.62;
                        if ($levScore > $best) {
                            $best = $levScore;
                        }
                    }
                }
            }
            if (mb_strlen($queryStem) >= 5 && mb_strlen($wordStem) >= 5
                && (str_contains($wordStem, $queryStem) || str_contains($queryStem, $wordStem))
                && $best < 0.78
            ) {
                $best = 0.78;
            }
            if ($fullFuzzy && $best < 0.74 && mb_strlen($query) >= 5 && mb_strlen($word) >= 5) {
                $jaccard = self::trigramJaccard($queryStem, $wordStem);
                if ($jaccard >= 0.5 && $jaccard * 0.6 > $best) {
                    $best = $jaccard * 0.6;
                }
            }
        }
        return $best;
    }

    /** Общая основа: «крестовые»/«крестовый», «византия»/«византии». */
    private static function morphologyScore(string $a, string $b): float
    {
        if ($a === $b) {
            return 0.95;
        }
        $aLen = mb_strlen($a);
        $bLen = mb_strlen($b);
        $short = $aLen <= $bLen ? $a : $b;
        $long = $short === $a ? $b : $a;
        $shortLen = min($aLen, $bLen);
        $longLen = max($aLen, $bLen);
        if ($shortLen < 3 || $longLen === $shortLen || !str_starts_with($long, $short)) {
            return 0.0;
        }
        $extra = $longLen - $shortLen;
        if ($extra > 4 || $shortLen / $longLen < 0.6) {
            return 0.0;
        }
        return 0.84;
    }

    private static function maxDistance(string $a, string $b): int
    {
        $min = min(mb_strlen($a), mb_strlen($b));
        $diff = abs(mb_strlen($a) - mb_strlen($b));
        if ($min < 5 || $diff > 2) {
            return 0;
        }
        // Две правки — только у длинных слов («византе» ~ «византий»), иначе слишком много случайных совпадений.
        return $min >= 7 ? 2 : 1;
    }

    /** Расстояние Левенштейна по буквам, а не по байтам; бросает подсчёт, если уже хуже лимита. */
    private static function levenshteinLimited(string $a, string $b, int $max): int
    {
        $aChars = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $bChars = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $n = count($aChars);
        $m = count($bChars);
        if (abs($n - $m) > $max) {
            return $max + 1;
        }
        $prev = range(0, $m);
        for ($i = 1; $i <= $n; $i++) {
            $cur = [$i];
            $rowMin = $i;
            for ($j = 1; $j <= $m; $j++) {
                $cost = $aChars[$i - 1] === $bChars[$j - 1] ? 0 : 1;
                $cur[$j] = min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + $cost);
                if ($cur[$j] < $rowMin) {
                    $rowMin = $cur[$j];
                }
            }
            if ($rowMin > $max) {
                return $max + 1;
            }
            $prev = $cur;
        }
        return $prev[$m];
    }

    private static function trigramJaccard(string $a, string $b): float
    {
        $aGrams = self::trigrams($a);
        $bGrams = self::trigrams($b);
        if ($aGrams === [] || $bGrams === []) {
            return 0.0;
        }
        $intersection = 0;
        $aTotal = 0;
        $bTotal = 0;
        foreach ($aGrams as $count) {
            $aTotal += $count;
        }
        foreach ($bGrams as $gram => $count) {
            $bTotal += $count;
            if (isset($aGrams[$gram])) {
                $intersection += min($count, $aGrams[$gram]);
            }
        }
        $union = $aTotal + $bTotal - $intersection;
        return $union > 0 ? $intersection / $union : 0.0;
    }

    /** @return array<string,int> */
    private static function trigrams(string $word): array
    {
        $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($chars);
        if ($count < 3) {
            return [];
        }
        $grams = [];
        for ($i = 0; $i <= $count - 3; $i++) {
            $gram = $chars[$i] . $chars[$i + 1] . $chars[$i + 2];
            $grams[$gram] = ($grams[$gram] ?? 0) + 1;
        }
        return $grams;
    }

    /** @return list<string> */
    private static function contentTokens(string $text, bool $alreadyNormalized = false): array
    {
        $normalized = $alreadyNormalized ? $text : self::normalize($text);
        if ($normalized === '') {
            return [];
        }
        $stop = array_fill_keys(array_map(self::normalize(...), self::STOP_WORDS), true);
        $tokens = [];
        foreach (explode(' ', $normalized) as $word) {
            if ($word === '' || isset($stop[$word])) {
                continue;
            }
            if (mb_strlen($word) >= 3 || preg_match('/^\d{3,}$/', $word) === 1) {
                $tokens[] = $word;
            }
        }
        return $tokens;
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace('ё', 'е', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        return $text;
    }

    private static function stem(string $word): string
    {
        if (preg_match('/^\d+$/', $word) === 1 || mb_strlen($word) < 5) {
            return $word;
        }
        foreach (self::suffixes() as $suffix) {
            $suffixLen = mb_strlen($suffix);
            if (mb_strlen($word) - $suffixLen >= 4 && mb_substr($word, -$suffixLen) === $suffix) {
                return mb_substr($word, 0, mb_strlen($word) - $suffixLen);
            }
        }
        return $word;
    }

    /** @return list<string> */
    private static function suffixes(): array
    {
        static $sorted = null;
        if ($sorted === null) {
            $sorted = self::SUFFIXES;
            usort($sorted, fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        }
        return $sorted;
    }
}
