<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Modules\Compras\Support\PurchaseTransactionRetry;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function mariaDbError(string $state, int $number): PDOException
{
    $error = new PDOException('Synthetic database error');
    $error->errorInfo = [$state, $number, 'Synthetic database error'];
    return $error;
}

$transactions = [];
$receipt = PurchaseTransactionRetry::run(function () use (&$transactions): array {
    $transactions[] = 'purchase-fixture';
    if (count($transactions) < 3) {
        throw mariaDbError('40001', 1213);
    }
    return ['key' => 'purchase-fixture'];
});
verify($transactions === ['purchase-fixture', 'purchase-fixture', 'purchase-fixture']
    && $receipt === ['key' => 'purchase-fixture'], 'The whole callback and its idempotency key must be reused');

$attempts = 0;
$error = mariaDbError('40001', 1213);
try {
    PurchaseTransactionRetry::run(function () use (&$attempts, $error): array {
        ++$attempts;
        throw $error;
    });
    throw new RuntimeException('Expected exhaustion');
} catch (RuntimeException $failure) {
    verify($attempts === 3 && $failure->getCode() === 409 && $failure->getPrevious() === $error,
        'Exhaustion must end after three attempts and retain the original cause');
}

foreach ([new RuntimeException('Business error', 422), mariaDbError('HY000', 1205), mariaDbError('23000', 1062)] as $error) {
    $attempts = 0;
    try {
        PurchaseTransactionRetry::run(function () use (&$attempts, $error): array {
            ++$attempts;
            throw $error;
        });
        throw new RuntimeException('Expected the original error');
    } catch (RuntimeException $failure) {
        verify($attempts === 1 && $failure === $error, 'Business errors and other database failures must not be retried');
    }
}

echo "Purchase transaction retry: recovery, bounded exhaustion and unchanged business errors passed\n";
