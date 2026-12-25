<?php
declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Tenancy\TenantContext;
use LogicException;
use PDO;
use PDOStatement;
use Throwable;

abstract class BaseRepository
{
    protected ?PDO $db = null;
    protected bool $purchaseRuntime = false;
    private ?string $tenantId = null;

    public function __construct(?TenantContext $context = null)
    {
        if ($context !== null) {
            $this->db = $context->connection();
            $this->tenantId = $context->tenantId();
            $this->purchaseRuntime = $context->usesPurchaseRuntime();
        }
    }

    protected function prepare(string $sql): PDOStatement
    {
        try {
            return $this->connection()->prepare($sql);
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
        return $this->connection()->beginTransaction();
    }

    protected function commit(): bool
    {
        return $this->connection()->commit();
    }

    protected function rollBack(): bool
    {
        return $this->connection()->rollBack();
    }

    private function logDatabaseFailure(string $operation, string $sql, array $params, Throwable $e): void
    {
        if ($this->tenantId === null) {
            error_log('Database operation attempted without tenant context');
            return;
        }

        $logDirectory = dirname(__DIR__, 3)
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'logs'
            . DIRECTORY_SEPARATOR . $this->tenantId;
        $logFile = $logDirectory . DIRECTORY_SEPARATOR . 'database.log';

        if (!is_dir($logDirectory) && !mkdir($logDirectory, 0700, true) && !is_dir($logDirectory)) {
            error_log('Could not create tenant database log directory');
            return;
        }

        $payload = [
            'timestamp' => date('Y-m-d H:i:s'),
            'operation' => $operation,
            'repository' => static::class,
            'sql_sha256' => hash('sha256', $sql),
            'parameter_types' => $this->parameterTypesForLog($params),
            'error' => [
                'type' => get_class($e),
                'code' => $e->getCode(),
            ],
        ];

        $written = file_put_contents(
            $logFile,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
        if ($written === false) {
            error_log('Could not write tenant database log');
        }
    }

    private function parameterTypesForLog(array $params): array
    {
        $normalized = [];

        foreach ($params as $key => $value) {
            $normalized[$key] = get_debug_type($value);
        }

        return $normalized;
    }

    protected function connection(): PDO
    {
        if ($this->db === null) {
            throw new LogicException('A resolved tenant context is required for database access');
        }

        return $this->db;
    }
}
