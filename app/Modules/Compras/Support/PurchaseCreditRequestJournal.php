<?php
declare(strict_types=1);

namespace App\Modules\Compras\Support;

trait PurchaseCreditRequestJournal
{
    public function claimPurchaseCreditRequest(string $requestKey, string $fingerprint): ?array
    {
        $inserted = true;
        try {
            $this->prepare(
                'INSERT INTO documentos_compra_ediciones (request_key, fingerprint) VALUES (:request_key, :fingerprint)'
            )->execute(['request_key' => $requestKey, 'fingerprint' => $fingerprint]);
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? $error->getCode()) !== '23000'
                || (int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
            $inserted = false;
        }
        $reservationOnly = $this->purchaseRuntime ? ' AND receipt_for IS NULL' : '';
        $entry = $this->fetchOne(
            'SELECT fingerprint, response_json FROM documentos_compra_ediciones
             WHERE request_key = :request_key' . $reservationOnly . ' FOR UPDATE',
            ['request_key' => $requestKey]
        );
        if ($entry === null || $entry['fingerprint'] !== $fingerprint) {
            throw new \RuntimeException('El request_id ya fue usado con otro documento o contenido', 409);
        }

        if ($this->purchaseRuntime && $entry['response_json'] === null && !$inserted) {
            $receipt = $this->fetchOne(
                'SELECT response_json FROM documentos_compra_ediciones WHERE receipt_for = :request_key FOR UPDATE',
                ['request_key' => $requestKey]
            );
            $entry['response_json'] = $receipt['response_json'] ?? null;
        }
        return $entry['response_json'] === null
            ? null
            : json_decode($entry['response_json'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function savePurchaseCreditResponse(string $requestKey, array $response): void
    {
        $json = json_encode($response, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (!$this->purchaseRuntime) {
            $this->execute(
                'UPDATE documentos_compra_ediciones SET response_json = :response
                 WHERE request_key = :request_key AND response_json IS NULL',
                ['request_key' => $requestKey, 'response' => $json]
            );
            return;
        }
        $statement = $this->prepare(
            'INSERT INTO documentos_compra_ediciones (request_key, fingerprint, receipt_for, response_json)
             SELECT :receipt_key, fingerprint, request_key, :response
             FROM documentos_compra_ediciones
             WHERE request_key = :request_key AND receipt_for IS NULL AND response_json IS NULL'
        );
        $statement->execute(
            [
                'receipt_key' => hash('sha256', 'recibo_compra:' . $requestKey),
                'request_key' => $requestKey,
                'response' => $json,
            ]
        );
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('No se encontró una reserva vigente para el recibo', 409);
        }
    }
}
