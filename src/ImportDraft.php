<?php
declare(strict_types=1);

/** Разобранная книга между предпросмотром и подтверждением. В сессии хранится только ключ. */
final class ImportDraft
{
    private const TTL = 7200;

    public static function directory(): string
    {
        $directory = sys_get_temp_dir() . '/maxbot-imports';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new TextbookParseException('Не удалось сохранить разбор PDF.');
        }
        return $directory;
    }

    /** @param array<string,mixed> $payload */
    public static function store(array $payload): string
    {
        self::purgeExpired();
        $token = bin2hex(random_bytes(16));
        $payload['created_at'] = time();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents(self::path($token), $json, LOCK_EX) === false) {
            throw new TextbookParseException('Не удалось сохранить разбор PDF.');
        }
        return $token;
    }

    /** @return array<string,mixed>|null */
    public static function load(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $path = self::path($token);
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string)file_get_contents($path), true);
        if (!is_array($decoded) || time() - (int)($decoded['created_at'] ?? 0) > self::TTL) {
            @unlink($path);
            return null;
        }
        return $decoded;
    }

    public static function delete(string $token): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            @unlink(self::path($token));
        }
    }

    private static function path(string $token): string
    {
        return self::directory() . '/' . $token . '.json';
    }

    private static function purgeExpired(): void
    {
        $limit = time() - self::TTL;
        foreach (glob(self::directory() . '/*.json') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $limit) {
                @unlink($file);
            }
        }
    }
}
