<?php
declare(strict_types=1);

namespace App\Modules\Carwash\Repositories;

use App\Core\Database\BaseRepository;
use PDOException;

class CarwashRepository extends BaseRepository
{
    public function openBox(int $userId, int $boxId, float $initialAmount): array
    {
        return $this->callProcedure(
            'CALL abrir_caja(:idCaja, :usuario, :_valor_inicial)',
            [
                'idCaja' => $boxId,
                'usuario' => $userId,
                '_valor_inicial' => $initialAmount,
            ]
        );
    }

    public function closeBox(int $userId, int $boxId): array
    {
        return $this->callProcedureWithoutSafeUpdates(
            'CALL cerrarCaja(:idCaja, :usuario)',
            [
                'idCaja' => $boxId,
                'usuario' => $userId,
            ]
        );
    }

    public function closePartialBox(int $userId, int $boxId): array
    {
        try {
            return $this->callProcedureWithoutSafeUpdates(
                'CALL sp_cerrarCajaParcial(:idCaja, :usuario)',
                [
                    'idCaja' => $boxId,
                    'usuario' => $userId,
                ]
            );
        } catch (PDOException $e) {
            $box = $this->getBoxById($boxId);
            $boxState = (int) ($box['estadoCaja'] ?? 0);

            // Legacy procedure may apply the partial close but then fail while building a
            // summary query. When the box already transitioned to "Pausa", keep the legacy
            // contract and let the service build the summary from the fallback view.
            if ($boxState === 3 && str_contains(strtolower($e->getMessage()), 'subquery returns more than 1 row')) {
                return [[
                    '_result' => 100,
                    'msg' => 'Caja cerrada parcialmente con exito',
                ]];
            }

            throw $e;
        }
    }

    public function getBoxSummary(int $boxId): array
    {
        return $this->callProcedure(
            'CALL resumenCaja(:idCaja)',
            ['idCaja' => $boxId]
        );
    }

    public function getPartialBoxSummary(int $boxId): array
    {
        return $this->callProcedure(
            'CALL resumenCajaParcial(:idCaja)',
            ['idCaja' => $boxId]
        );
    }

    public function getLatestBoxSummaryFallback(int $boxId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM vwcorte_de_caja WHERE id_Caja = :idCaja ORDER BY id DESC LIMIT 1',
            ['idCaja' => $boxId]
        );
    }

    public function getLatestPartialBoxSummaryFallback(int $boxId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM vwcorte_de_caja_parcial WHERE id_Caja = :idCaja ORDER BY id DESC LIMIT 1',
            ['idCaja' => $boxId]
        );
    }

    public function getBoxById(int $boxId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM `vw_cajas` WHERE `id` = :id LIMIT 1',
            ['id' => $boxId]
        );
    }

    private function callProcedureWithoutSafeUpdates(string $sql, array $params = []): array
    {
        $current = $this->fetchOne('SELECT @@SQL_SAFE_UPDATES AS sql_safe_updates');
        $previous = (int) ($current['sql_safe_updates'] ?? 1);

        $this->db->exec('SET SQL_SAFE_UPDATES = 0');

        try {
            return $this->callProcedure($sql, $params);
        } finally {
            $this->db->exec('SET SQL_SAFE_UPDATES = ' . $previous);
        }
    }
}
