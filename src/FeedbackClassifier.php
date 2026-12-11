<?php
declare(strict_types=1);

/**
 * Пакетная классификация необработанных текстов из feedback_inbox: один вызов LLM на пачку сообщений
 * одного типа. Дубликаты сливаются в существующую запись или в одну новую (вес = число уникальных голосов).
 */
final class FeedbackClassifier
{
    public const BATCH_SIZE = 30;
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly FeedbackItems $feedback,
        private readonly LlmClient $llm,
        private readonly int $batchSize = self::BATCH_SIZE
    ) {
    }

    /**
     * @return array{processed:int,merged:int,created:int,spam:int,opinions:int,failed:int,calls:int}
     */
    public function run(int $limit, bool $dryRun = false, ?callable $log = null): array
    {
        $log ??= static function (string $line): void {
        };
        $stats = ['processed' => 0, 'merged' => 0, 'created' => 0, 'spam' => 0, 'opinions' => 0, 'failed' => 0, 'calls' => 0];

        $groups = [];
        foreach ($this->feedback->pendingInbox($limit) as $row) {
            $groups[$row['kind']][] = $row;
        }

        foreach ($groups as $group => $rows) {
            foreach (array_chunk($rows, max(1, $this->batchSize)) as $chunk) {
                $this->runChunk((string)$group, $chunk, $dryRun, $stats, $log);
            }
        }
        return $stats;
    }

    /**
     * @param list<array{id:int,user_id:int,kind:string,text:string,attempts:int}> $chunk
     * @param array<string,int> $stats
     */
    private function runChunk(string $group, array $chunk, bool $dryRun, array &$stats, callable $log): void
    {
        $candidates = $this->feedback->openItems($group === 'unknown' ? null : $group);
        $payload = json_encode([
            'group' => $group,
            'items' => $candidates,
            'messages' => array_map(fn($r) => ['id' => $r['id'], 'text' => $r['text']], $chunk),
        ], JSON_UNESCAPED_UNICODE);

        try {
            $stats['calls']++;
            $answer = $this->llm->complete(Prompts::get('feedback_classify'), (string)$payload, min(4000, 150 + 120 * count($chunk)));
            $decisions = self::parseAnswer($answer);
        } catch (Throwable $e) {
            logException('Классификация отзывов: сбой LLM или разбора ответа', $e);
            $log('Сбой пачки (' . $group . '): ' . $e->getMessage());
            foreach ($chunk as $row) {
                $this->fail($row, $dryRun, $stats);
            }
            return;
        }

        $knownIds = array_column($candidates, 'id');
        $created = []; // ключ группы => id созданной записи
        foreach ($chunk as $row) {
            $decision = $decisions[(string)$row['id']] ?? null;
            if (!is_array($decision)) {
                $this->fail($row, $dryRun, $stats);
                continue;
            }

            $id = $row['id'];
            if (isset($decision['item']) && in_array((int)$decision['item'], $knownIds, true)) {
                $log("#$id → существующая запись #" . (int)$decision['item']);
                if (!$dryRun) {
                    $this->feedback->attachInbox($id, (int)$decision['item']);
                }
                $stats['merged']++;
            } elseif (isset($decision['new'], $decision['title']) && trim((string)$decision['title']) !== '') {
                $kind = $group === 'unknown' ? (string)($decision['kind'] ?? '') : $group;
                if (!in_array($kind, FeedbackItems::KINDS, true)) {
                    $this->fail($row, $dryRun, $stats);
                    continue;
                }
                $key = $kind . ':' . (string)$decision['new'];
                $log("#$id → новая запись [$kind] " . trim((string)$decision['title']));
                if (!$dryRun) {
                    if (!isset($created[$key])) {
                        $created[$key] = $this->feedback->createItem(
                            $kind,
                            trim((string)$decision['title']),
                            trim((string)($decision['description'] ?? $row['text']))
                        );
                        $stats['created']++;
                    } else {
                        $stats['merged']++;
                    }
                    if ($row['kind'] === 'unknown') {
                        $this->feedback->setInboxKind($id, $kind);
                    }
                    $this->feedback->attachInbox($id, $created[$key]);
                } else {
                    isset($created[$key]) ? $stats['merged']++ : $stats['created']++;
                    $created[$key] = 0;
                }
            } elseif (($decision['spam'] ?? false) === true) {
                $log("#$id → спам");
                if (!$dryRun) {
                    $this->feedback->markInboxProcessed($id);
                }
                $stats['spam']++;
            } elseif ($group === 'unknown' && isset($decision['opinion']) && in_array((int)$decision['opinion'], [1, -1], true)) {
                $log("#$id → мнение " . (int)$decision['opinion']);
                if (!$dryRun) {
                    $this->feedback->addOpinionFromInbox($id, (int)$decision['opinion']);
                }
                $stats['opinions']++;
            } else {
                $this->fail($row, $dryRun, $stats);
                continue;
            }
            $stats['processed']++;
        }
    }

    /** Строка остаётся в очереди; после MAX_ATTEMPTS попыток закрывается без записи (ручной разбор в дашборде). */
    private function fail(array $row, bool $dryRun, array &$stats): void
    {
        $stats['failed']++;
        if (!$dryRun && $this->feedback->bumpAttempts($row['id']) >= self::MAX_ATTEMPTS) {
            $this->feedback->markInboxProcessed($row['id']);
        }
    }

    /** @return array<string,mixed> */
    public static function parseAnswer(string $answer): array
    {
        $clean = trim((string)preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim($answer)));
        $data = json_decode($clean, true);
        if (!is_array($data)) {
            throw new RuntimeException('Ответ LLM не является JSON-объектом');
        }
        return $data;
    }
}
