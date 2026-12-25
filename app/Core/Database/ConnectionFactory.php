<?php
declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Tenancy\TenantConfig;
use App\Core\Tenancy\TenantContext;
use PDO;
use PDOException;

final class ConnectionFactory
{
    public function connect(TenantConfig $tenant, bool $purchase = false): TenantContext
    {
        if (!$tenant->isActive()) {
            throw new TenantConnectionException('Inactive tenant cannot open a database connection');
        }
        if ($purchase && $tenant->purchaseUsername() === null) {
            throw new TenantConnectionException('Missing purchase database identity');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $tenant->databaseHost(),
            $tenant->databasePort(),
            $tenant->databaseName(),
            $tenant->charset()
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => $tenant->timeout(),
        ];

        if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET NAMES ' . $tenant->charset();
        }

        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $tenant->sslMode() === 'required';
        }

        if ($tenant->sslCa() !== null && defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $tenant->sslCa();
        }

        try {
            $connection = new PDO(
                $dsn,
                $purchase ? $tenant->purchaseUsername() : $tenant->databaseUsername(),
                $purchase ? $tenant->purchasePassword() : $tenant->databasePassword(),
                $options
            );

            if ($connection->query('SELECT DATABASE()')->fetchColumn() !== $tenant->databaseName()) {
                throw new TenantConnectionException('Tenant database identity verification failed');
            }
            if ($purchase && $connection->query("SELECT SUBSTRING_INDEX(CURRENT_USER(), '@', 1)")->fetchColumn()
                !== $tenant->purchaseUsername()) {
                throw new TenantConnectionException('Purchase database identity verification failed');
            }
        } catch (PDOException $exception) {
            throw new TenantConnectionException('No fue posible conectar la base de datos de la empresa', 0, $exception);
        }

        return new TenantContext($tenant, $connection, purchaseRuntime: $purchase);
    }
}
