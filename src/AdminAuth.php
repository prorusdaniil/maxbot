<?php
declare(strict_types=1);

/** Администраторы дашборда: вход с защитой от перебора и смена пароля. */
final class AdminAuth
{
    public const WINDOW_SECONDS = 900;
    public const MAX_FAILS_PER_IP = 10;
    public const MAX_FAILS_PER_LOGIN = 5;
    public const MIN_PASSWORD_LENGTH = 12;
    public const PASSPHRASE_LENGTH = 16;
    public const MAX_PASSWORD_BYTES = 72; // лимит bcrypt: остальное молча отбрасывается

    /** Частые пароли и слова; сравнивается нормализованный вариант (без регистра и знаков). */
    private const COMMON = [
        'password', 'passw0rd', 'p4ssword', 'p4admin', 'padmin', 'admin', 'administrator', 'qwerty', 'qwertyuiop',
        'qazwsx', 'letmein', 'welcome', 'iloveyou', 'monkey', 'dragon', 'master', 'football', 'baseball', 'sunshine',
        'princess', 'trustno1', 'changeme', 'default', 'secret', 'maxbot', 'dashboard', 'parol', 'пароль', 'йцукен',
        'qwertyuiopasdf', 'zaq12wsx', '1q2w3e4r', '1qaz2wsx', 'abc123', 'abcdef', 'mrjohn',
    ];

    public function __construct(private readonly PDO $pdo, private readonly ?int $fixedNow = null)
    {
    }

    private function now(): int
    {
        return $this->fixedNow ?? time();
    }

    private function stamp(int $time): string
    {
        return date('Y-m-d H:i:s', $time);
    }

    /** Заблокирован ли вход для этого IP или логина из-за череды неудач. */
    public function isLocked(string $ip, string $login): bool
    {
        $since = $this->stamp($this->now() - self::WINDOW_SECONDS);
        $byIp = $this->pdo->prepare('SELECT COUNT(*) FROM admin_login_attempts WHERE ip = ? AND created_at >= ?');
        $byIp->execute([$ip, $since]);
        if ((int)$byIp->fetchColumn() >= self::MAX_FAILS_PER_IP) {
            return true;
        }
        $byLogin = $this->pdo->prepare('SELECT COUNT(*) FROM admin_login_attempts WHERE login = ? AND created_at >= ?');
        $byLogin->execute([$login, $since]);
        return (int)$byLogin->fetchColumn() >= self::MAX_FAILS_PER_LOGIN;
    }

    /**
     * Проверяет логин и пароль. Возвращает строку админа или null; при блокировке бросает RuntimeException('locked').
     *
     * @return array{id:int,login:string,must_change_password:int}|null
     */
    public function attempt(string $login, string $password, string $ip): ?array
    {
        $login = mb_substr(trim($login), 0, 64);
        if ($this->isLocked($ip, $login)) {
            throw new RuntimeException('locked');
        }

        $stmt = $this->pdo->prepare('SELECT id, login, password_hash, must_change_password FROM admins WHERE login = ?');
        $stmt->execute([$login]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        // Для несуществующего логина всё равно считаем хеш — одинаковое время ответа.
        $hash = $row !== false ? (string)$row['password_hash'] : '$2y$12$wM/Qouo128k9gvkddePHDuyLDPKXY./Azk7TOpojPVH6WBWetqa5i';
        $ok = password_verify($password, $hash) && $row !== false;

        if (!$ok) {
            $this->pdo->prepare('INSERT INTO admin_login_attempts (ip, login, created_at) VALUES (?, ?, ?)')
                ->execute([$ip, $login, $this->stamp($this->now())]);
            $this->pdo->prepare('DELETE FROM admin_login_attempts WHERE created_at < ?')
                ->execute([$this->stamp($this->now() - 86400)]);
            return null;
        }

        $this->pdo->prepare('DELETE FROM admin_login_attempts WHERE login = ?')->execute([$login]);
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->pdo->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
        }
        return ['id' => (int)$row['id'], 'login' => (string)$row['login'], 'must_change_password' => (int)$row['must_change_password']];
    }

    /** @return array{id:int,login:string,must_change_password:int}|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, login, must_change_password FROM admins WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['id' => (int)$row['id'], 'login' => (string)$row['login'], 'must_change_password' => (int)$row['must_change_password']];
    }

    public const SUPERADMIN = 'mrjohn';

    public static function isSuperAdmin(array $admin): bool
    {
        return $admin['login'] === self::SUPERADMIN;
    }

    /** @return list<array{id:int,login:string,must_change_password:int,created_at:string}> */
    public function listAdmins(): array
    {
        $rows = $this->pdo->query('SELECT id, login, must_change_password, created_at FROM admins ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'login' => (string)$r['login'],
            'must_change_password' => (int)$r['must_change_password'], 'created_at' => (string)$r['created_at'],
        ], $rows);
    }

    /** Создаёт администратора с временным паролем. Возвращает текст ошибки или null. */
    public function createAdmin(string $login, string $password): ?string
    {
        $login = trim($login);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $login)) {
            return 'Логин: 3–64 символа, латиница, цифры и _ . -';
        }
        $error = self::validateNewPassword($password, $login);
        if ($error !== null) {
            return $error;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM admins WHERE login = ?');
        $stmt->execute([$login]);
        if ($stmt->fetchColumn() !== false) {
            return 'Пользователь с таким логином уже существует.';
        }
        $this->pdo->prepare('INSERT INTO admins (login, password_hash, must_change_password, created_at) VALUES (?, ?, 1, ?)')
            ->execute([$login, password_hash($password, PASSWORD_DEFAULT), date('Y-m-d H:i:s', $this->now())]);
        return null;
    }

    /** Задаёт временный пароль (пользователь обязан сменить его при входе). */
    public function resetPassword(int $id, string $password): ?string
    {
        $user = $this->find($id);
        if ($user === null) {
            return 'Пользователь не найден.';
        }
        $error = self::validateNewPassword($password, $user['login']);
        if ($error !== null) {
            return $error;
        }
        $this->pdo->prepare('UPDATE admins SET password_hash = ?, must_change_password = 1 WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        return null;
    }

    public function deleteAdmin(int $id): ?string
    {
        $user = $this->find($id);
        if ($user === null) {
            return 'Пользователь не найден.';
        }
        if ($user['login'] === self::SUPERADMIN) {
            return 'Суперадминистратора удалить нельзя.';
        }
        $this->pdo->prepare('DELETE FROM admins WHERE id = ?')->execute([$id]);
        return null;
    }

    /** Меняет пароль после проверки текущего. Возвращает текст ошибки или null при успехе. */
    public function changePassword(int $id, string $current, string $new, string $repeat): ?string
    {
        $stmt = $this->pdo->prepare('SELECT login, password_hash FROM admins WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !password_verify($current, (string)$row['password_hash'])) {
            return 'Текущий пароль указан неверно.';
        }
        if (!hash_equals($new, $repeat)) {
            return 'Новый пароль и его повтор не совпадают.';
        }
        if (hash_equals($current, $new)) {
            return 'Новый пароль должен отличаться от текущего.';
        }
        $error = self::validateNewPassword($new, (string)$row['login']);
        if ($error !== null) {
            return $error;
        }
        $this->pdo->prepare('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $id]);
        return null;
    }

    /** Правила стойкости пароля. Возвращает текст ошибки или null. */
    public static function validateNewPassword(string $password, string $login): ?string
    {
        $bytes = strlen($password);
        $length = mb_strlen($password, 'UTF-8');
        if ($length < self::MIN_PASSWORD_LENGTH) {
            return 'Пароль слишком короткий: минимум ' . self::MIN_PASSWORD_LENGTH . ' символов.';
        }
        if ($bytes > self::MAX_PASSWORD_BYTES) {
            return 'Пароль слишком длинный: максимум ' . self::MAX_PASSWORD_BYTES . ' байт.';
        }
        $classes = (preg_match('/\p{Ll}/u', $password) ? 1 : 0) + (preg_match('/\p{Lu}/u', $password) ? 1 : 0)
            + (preg_match('/\d/', $password) ? 1 : 0) + (preg_match('/[^\p{L}\d]/u', $password) ? 1 : 0);
        if ($classes < 3 && $length < self::PASSPHRASE_LENGTH) {
            return 'Используйте не менее трёх видов символов (строчные, заглавные, цифры, знаки) или пароль от '
                . self::PASSPHRASE_LENGTH . ' символов.';
        }
        $normalized = mb_strtolower((string)preg_replace('/[^\p{L}\d]/u', '', $password), 'UTF-8');
        if ($login !== '' && str_contains($normalized, mb_strtolower((string)preg_replace('/[^\p{L}\d]/u', '', $login), 'UTF-8'))) {
            return 'Пароль не должен содержать логин.';
        }
        foreach (self::COMMON as $word) {
            if ($normalized === $word || (strlen($word) >= 6 && str_contains($normalized, $word) && mb_strlen($normalized) <= mb_strlen($word) + 4)) {
                return 'Слишком распространённый пароль.';
            }
        }
        if (count(array_unique(mb_str_split($normalized, 1, 'UTF-8'))) < 6) {
            return 'Пароль слишком однообразный.';
        }
        if (self::isSequence($normalized)) {
            return 'Пароль не должен быть последовательностью символов.';
        }
        return null;
    }

    private static function isSequence(string $value): bool
    {
        $chars = mb_str_split($value, 1, 'UTF-8');
        $codes = array_map(static fn(string $c): int => mb_ord($c, 'UTF-8'), $chars);
        $steps = [];
        for ($i = 1; $i < count($codes); $i++) {
            $steps[] = $codes[$i] - $codes[$i - 1];
        }
        if ($steps === []) {
            return false;
        }
        $runs = count(array_filter($steps, static fn(int $d): bool => abs($d) <= 1));
        return $runs / count($steps) >= 0.8;
    }
}

/** Сессия дашборда и CSRF-токены. */
final class AdminSession
{
    public const IDLE_SECONDS = 1800;
    public const ABSOLUTE_SECONDS = 43200;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('maxbot_admin');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
    }

    /** Заголовки безопасности для всех страниц дашборда. */
    public static function sendHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: same-origin');
        header('Cache-Control: no-store, max-age=0');
    }

    /** @param array{id:int,login:string,must_change_password:int} $admin */
    public static function login(array $admin): void
    {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $admin['id'];
        $_SESSION['started'] = time();
        $_SESSION['last'] = time();
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        session_destroy();
    }

    /** Администратор текущей сессии (данные берутся из БД на каждый запрос) или null. */
    public static function current(AdminAuth $auth): ?array
    {
        $id = $_SESSION['admin_id'] ?? null;
        if (!is_int($id)) {
            return null;
        }
        $now = time();
        if ($now - (int)($_SESSION['last'] ?? 0) > self::IDLE_SECONDS || $now - (int)($_SESSION['started'] ?? 0) > self::ABSOLUTE_SECONDS) {
            self::logout();
            self::start();
            return null;
        }
        $admin = $auth->find($id);
        if ($admin === null) {
            self::logout();
            self::start();
            return null;
        }
        $_SESSION['last'] = $now;
        return $admin;
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function csrfValid(?string $token): bool
    {
        return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }
}
