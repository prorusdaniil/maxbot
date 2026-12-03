<?php
declare(strict_types=1);

/** Транзакция с поддержкой вложенных вызовов для классов с полем $pdo. */
trait Transactional
{
    /** Выполняет $fn в транзакции (вложенный вызов использует внешнюю). */
    private function transaction(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
