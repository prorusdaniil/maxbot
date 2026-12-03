<?php
declare(strict_types=1);

/**
 * Разрешён ли запуск раннера миграций: только из консоли.
 * Допускаем и php-cgi, запущенный из шелла: там нет ни одной HTTP-переменной окружения.
 */
function migrationsRunAllowed(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    if (!in_array(PHP_SAPI, ['cgi', 'cgi-fcgi'], true)) {
        return false;
    }
    foreach (['REQUEST_METHOD', 'REMOTE_ADDR', 'HTTP_HOST', 'SERVER_NAME', 'GATEWAY_INTERFACE'] as $key) {
        if (isset($_SERVER[$key]) || getenv($key) !== false) {
            return false;
        }
    }
    return true;
}

/** Применение пронумерованных SQL-файлов (NNNN_name.sql) с учётом в таблице schema_migrations. */
final class Migrator
{
    public function __construct(private readonly PDO $pdo, private readonly string $dir)
    {
    }

    /** Разбивает SQL-текст на отдельные выражения (учитывает кавычки и комментарии; без DELIMITER/триггеров). @return list<string> */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($char === '-' && $next === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n")) {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $current .= "\n";
            } elseif ($char === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $current .= "\n";
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                $current .= ' ';
            } elseif ($char === "'" || $char === '"' || $char === '`') {
                $current .= $char;
                for ($i++; $i < $length; $i++) {
                    $current .= $sql[$i];
                    if ($sql[$i] === '\\' && $char !== '`') {
                        $i++;
                        $current .= $sql[$i] ?? '';
                    } elseif ($sql[$i] === $char) {
                        if (($sql[$i + 1] ?? '') === $char) {
                            $i++;
                            $current .= $char;
                            continue;
                        }
                        break;
                    }
                }
            } elseif ($char === ';') {
                if (trim($current) !== '') {
                    $statements[] = trim($current);
                }
                $current = '';
            } else {
                $current .= $char;
            }
        }
        if (trim($current) !== '') {
            $statements[] = trim($current);
        }
        return $statements;
    }

    /** @return array<string,string> версия => путь к файлу, по возрастанию версии */
    public function files(): array
    {
        $files = [];
        foreach (glob(rtrim($this->dir, '/') . '/*.sql') ?: [] as $path) {
            if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', basename($path), $m)) {
                $files[$m[1] . '_' . substr(basename($path), 5, -4)] = $path;
            }
        }
        ksort($files);
        return $files;
    }

    /**
     * @param callable(string):void $out
     * @return int код выхода: 0 — успех
     */
    public function run(bool $statusOnly, bool $dryRun, callable $out): int
    {
        $locked = (int)$this->pdo->query("SELECT GET_LOCK('maxbot_migrate', 30)")->fetchColumn();
        if ($locked !== 1) {
            $out('Другая миграция уже выполняется.');
            return 1;
        }
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(190) NOT NULL PRIMARY KEY,
                    checksum CHAR(64) NOT NULL,
                    applied_at DATETIME NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $applied = $this->pdo->query('SELECT version, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
            $files = $this->files();

            foreach ($applied as $version => $checksum) {
                if (isset($files[$version]) && !hash_equals($checksum, hash_file('sha256', $files[$version]))) {
                    $out("ОШИБКА: применённая миграция $version изменена. Добавьте новую миграцию вместо правки старой.");
                    return 1;
                }
            }

            $pending = array_diff_key($files, $applied);
            foreach ($files as $version => $_) {
                $out((isset($applied[$version]) ? '[применена] ' : '[ожидает]  ') . $version);
            }
            if ($statusOnly || $dryRun || $pending === []) {
                $out($pending === [] ? 'Схема актуальна.' : count($pending) . ' миграций к применению.');
                return 0;
            }

            foreach ($pending as $version => $path) {
                $out("Применяю $version ...");
                foreach (self::splitStatements((string)file_get_contents($path)) as $statement) {
                    $this->pdo->exec($statement);
                }
                $this->pdo->prepare('INSERT INTO schema_migrations (version, checksum, applied_at) VALUES (?, ?, ?)')
                    ->execute([$version, hash_file('sha256', $path), date('Y-m-d H:i:s')]);
            }
            $out('Готово.');
            return 0;
        } catch (Throwable $e) {
            $out('ОШИБКА миграции: ' . $e->getMessage());
            return 1;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('maxbot_migrate')");
        }
    }
}
