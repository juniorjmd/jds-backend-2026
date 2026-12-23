<?php
declare(strict_types=1);

namespace App\Modules\Compras\Support;

trait PurchaseCreditRequestJournal
{
    public function claimPurchaseCreditRequest(string $requestKey, string $fingerprint): ?array
    {
        $this->execute(
            'INSERT INTO documentos_compra_ediciones (request_key, fingerprint)
             VALUES (:request_key, :fingerprint)
             ON DUPLICATE KEY UPDATE request_key = VALUES(request_key)',
            ['request_key' => $requestKey, 'fingerprint' => $fingerprint]
        );
        $entry = $this->fetchOne(
            'SELECT fingerprint, response_json FROM documentos_compra_ediciones
             WHERE request_key = :request_key FOR UPDATE',
            ['request_key' => $requestKey]
        );
        if ($entry === null || $entry['fingerprint'] !== $fingerprint) {
            throw new \RuntimeException('El request_id ya fue usado con otro documento o contenido', 409);
        }

        return $entry['response_json'] === null
            ? null
            : json_decode($entry['response_json'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function savePurchaseCreditResponse(string $requestKey, array $response): void
    {
        $this->execute(
            'UPDATE documentos_compra_ediciones SET response_json = :response
             WHERE request_key = :request_key',
            ['request_key' => $requestKey, 'response' => json_encode($response, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]
        );
    }
}
