<?php
declare(strict_types=1);

namespace App\Modules\Compras\Support;

use PDOException;
use RuntimeException;

final class PurchaseTransactionRetry
{
    public static function run(callable $transaction): array
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $transaction();
            } catch (PDOException $error) {
                if (($error->errorInfo[0] ?? $error->getCode()) !== '40001'
                    || (int) ($error->errorInfo[1] ?? 0) !== 1213) {
                    throw $error;
                }
                if ($attempt === 3) {
                    throw new RuntimeException('La compra está ocupada. Reintente con la misma clave de solicitud.', 409, $error);
                }
                usleep(random_int(10000, 25000) * $attempt);
            }
        }
    }
}
