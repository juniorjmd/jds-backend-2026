<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use PDOStatement;
use Throwable;

abstract class BaseRepository
{
    protected PDO $db;

    public function __construct()
    {
        $this->db = Connection::get();
    }

    protected function prepare(string $sql): PDOStatement
    {
        try {
            return $this->db->prepare($sql);
        } catch (Throwable $e) {
            $this->logDatabaseFailure('prepare', $sql, [], $e);
            throw $e;
        }
    }

    protected function fetchOne(string $sql, array $params = []): ?array
    {
        try {
            $stmt = $this->prepare($sql);
            $stmt->execute($params);

            $result = $stmt->fetch();

            return $result !== false ? $result : null;
        } catch (Throwable $e) {
            $this->logDatabaseFailure('fetchOne', $sql, $params, $e);
            throw $e;
        }
    }

    protected function fetchAll(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll();
        } catch (Throwable $e) {
            $this->logDatabaseFailure('fetchAll', $sql, $params, $e);
            throw $e;
        }
    }

    protected function execute(string $sql, array $params = []): bool
    {
        try {
            $stmt = $this->prepare($sql);
            return $stmt->execute($params);
        } catch (Throwable $e) {
            $this->logDatabaseFailure('execute', $sql, $params, $e);
            throw $e;
        }
    }

    protected function callProcedure(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->prepare($sql);
            $stmt->execute($params);

            $result = $stmt->fetchAll();
            $stmt->closeCursor();

            return $result;
        } catch (Throwable $e) {
            $this->logDatabaseFailure('callProcedure', $sql, $params, $e);
            throw $e;
        }
    }

    protected function beginTransaction(): bool
    {
        return $this->db->beginTransaction();
    }

    protected function commit(): bool
    {
        return $this->db->commit();
    }

    protected function rollBack(): bool
    {
        return $this->db->rollBack();
    }

    private function logDatabaseFailure(string $operation, string $sql, array $params, Throwable $e): void
    {
        $logDirectory = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        $logFile = $logDirectory . DIRECTORY_SEPARATOR . 'database.log';

        if (!is_dir($logDirectory)) {
            @mkdir($logDirectory, 0777, true);
        }

        $payload = [
            'timestamp' => date('Y-m-d H:i:s'),
            'operation' => $operation,
            'repository' => static::class,
            'sql' => $sql,
            'params' => $this->normalizeParamsForLog($params),
            'error' => [
                'message' => $e->getMessage(),
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ],
        ];

        @file_put_contents(
            $logFile,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND
        );
    }

    private function normalizeParamsForLog(array $params): array
    {
        $normalized = [];

        foreach ($params as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $normalized[$key] = $value;
                continue;
            }

            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $normalized[$key] = $encoded !== false ? $encoded : gettype($value);
        }

        return $normalized;
    }
}
