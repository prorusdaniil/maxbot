<?php
declare(strict_types=1);

/** Вход в админку не настроен или пароль не совпал. */
class AdminAuthError extends RuntimeException
{
}

/**
 * Вход учителя в admin.php.
 * Логин — ADMIN_LOGIN. Пароль — ADMIN_PASSWORD_HASH (password_hash, можно с префиксом base64:)
 * либо ADMIN_PASSWORD (сравнение через hash_equals). Секреты только в окружении, не в репозитории.
 */
final class AdminAuth
{
    private const MAX_FAILURES = 8;
    private const LOCK_SECONDS = 300;
    private const MAX_LOGIN_LENGTH = 100;
    private const MAX_PASSWORD_LENGTH = 200;

    public function __construct(
        private readonly string $login,
        private readonly ?string $passwordHash,
        private readonly ?string $passwordPlain
    ) {
    }

    public static function fromEnv(): self
    {
        return new self(
            trim((string)env('ADMIN_LOGIN', '')),
            env('ADMIN_PASSWORD_HASH'),
            env('ADMIN_PASSWORD')
        );
    }

    /** Хеш задан и распознаётся password_verify, либо задан пароль для hash_equals. */
    public function isConfigured(): bool
    {
        if ($this->login === '') {
            return false;
        }
        if ($this->hashConfigured()) {
            return $this->resolvedHash() !== null;
        }
        return $this->passwordPlain !== null && $this->passwordPlain !== '';
    }

    public function verify(string $login, string $password): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        if (strlen($login) > self::MAX_LOGIN_LENGTH || strlen($password) > self::MAX_PASSWORD_LENGTH) {
            return false;
        }
        $loginOk = hash_equals($this->login, $login);
        $hash = $this->resolvedHash();
        if ($hash !== null) {
            $passwordOk = password_verify($password, $hash);
        } else {
            $passwordOk = hash_equals((string)$this->passwordPlain, $password);
        }
        return $loginOk && $passwordOk;
    }

    /**
     * Проверяет логин и ведёт счётчик неудач в переданном массиве сессии.
     * После 8 ошибок вход блокируется на 5 минут.
     */
    public function attempt(array &$session, string $login, string $password, int $now): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        $lockedUntil = (int)($session['admin_locked_until'] ?? 0);
        if ($lockedUntil > $now) {
            return false;
        }
        if ($this->verify($login, $password)) {
            $session['admin_failures'] = 0;
            unset($session['admin_locked_until']);
            return true;
        }
        $failures = (int)($session['admin_failures'] ?? 0) + 1;
        if ($failures >= self::MAX_FAILURES) {
            $session['admin_failures'] = 0;
            $session['admin_locked_until'] = $now + self::LOCK_SECONDS;
        } else {
            $session['admin_failures'] = $failures;
        }
        return false;
    }

    public function isLocked(array $session, int $now): bool
    {
        return (int)($session['admin_locked_until'] ?? 0) > $now;
    }

    /** Токен CSRF живёт в сессии и не меняется, пока его не сбросят. */
    public static function csrfToken(array &$session): string
    {
        $token = $session['csrf'] ?? '';
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $session['csrf'] = $token;
        }
        return $token;
    }

    public static function csrfCheck(array $session, mixed $token): bool
    {
        $expected = $session['csrf'] ?? '';
        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    public static function rotateCsrf(array &$session): void
    {
        $session['csrf'] = bin2hex(random_bytes(32));
    }

    private function hashConfigured(): bool
    {
        return $this->passwordHash !== null && $this->passwordHash !== '';
    }

    /** bcrypt/argon из ADMIN_PASSWORD_HASH. Префикс base64: нужен, чтобы символ $ не ломал Docker Compose. */
    private function resolvedHash(): ?string
    {
        if (!$this->hashConfigured()) {
            return null;
        }
        $hash = (string)$this->passwordHash;
        if (str_starts_with($hash, 'base64:')) {
            $decoded = base64_decode(substr($hash, 7), true);
            if ($decoded === false) {
                return null;
            }
            $hash = $decoded;
        }
        $info = password_get_info($hash);
        if (($info['algo'] ?? 0) === 0) {
            return null;
        }
        return $hash;
    }
}

function adminEscape(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
