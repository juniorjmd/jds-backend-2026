<?php
declare(strict_types=1);

namespace App\Modules\Carwash\Services;

use App\Core\Http\Request;
use App\Modules\Carwash\Repositories\CarwashRepository;

class CarwashService
{
    private Request $request;
    private object $authContext;
    private ?CarwashRepository $repository;

    public function __construct(Request $request, object $authContext, ?CarwashRepository $repository = null)
    {
        $this->request = $request;
        $this->authContext = $authContext;
        $this->repository = $repository;
    }

    /**
     * Abre una caja para transacciones
     * 
     * @param string $motivo Razón de apertura (ej: "Apertura de jornada")
     * @param float $initialAmount Monto inicial en caja
     * @return array Estado de la caja
     * @throws \Exception Si hay error en la apertura
     */
    public function openBox(string $motivo = '', float $initialAmount = 0): array
    {
        $usuario = $this->resolveCompactUser();
        $requestedBoxId = $this->resolveRequestedBoxId();
        $this->requireValidBoxId($requestedBoxId);

        $rows = $this->repository()->openBox((int) ($usuario['id'] ?? 0), $requestedBoxId, $initialAmount);
        $firstRow = $this->assertProcedureSuccess($rows, 'abrir_caja');
        $box = $this->repository()->getBoxById($requestedBoxId);

        return [
            'message' => $this->procedureMessage($firstRow, 'Caja abierta correctamente'),
            'box' => [
                'caja_id' => $requestedBoxId,
                'requested_caja_id' => $requestedBoxId,
                'usuario' => (string) ($box['nombreUsuarioEstadoCaja'] ?? $usuario['nombre'] ?? 'anonymous'),
                'estado' => (string) ($box['nombreEstado'] ?? 'ABIERTA'),
                'fecha_hora_apertura' => (string) ($box['fechaEstadoCaja'] ?? date('Y-m-d H:i:s')),
                'monto_inicial' => $initialAmount,
                'motivo' => $motivo,
            ],
        ];
    }

    /**
     * Cierra la caja activa
     * 
     * @return array Resumen de cierre
     * @throws \Exception Si hay error en el cierre
     */
    public function closeBox(): array
    {
        $usuario = $this->resolveCompactUser();
        $requestedBoxId = $this->resolveRequestedBoxId();
        $this->requireValidBoxId($requestedBoxId);
        $rows = $this->repository()->closeBox((int) ($usuario['id'] ?? 0), $requestedBoxId);
        $firstRow = $this->assertProcedureSuccess($rows, 'cerrarCaja');

        return [
            'message' => $this->procedureMessage($firstRow, 'Caja cerrada correctamente'),
            'summary' => $this->fetchSummary($requestedBoxId, false),
        ];
    }

    /**
     * Cierra parcialmente la caja
     * 
     * @return array Estado de cierre parcial
     * @throws \Exception Si hay error
     */
    public function closePartialBox(): array
    {
        $usuario = $this->resolveCompactUser();
        $requestedBoxId = $this->resolveRequestedBoxId();
        $this->requireValidBoxId($requestedBoxId);
        $rows = $this->repository()->closePartialBox((int) ($usuario['id'] ?? 0), $requestedBoxId);
        $firstRow = $this->assertProcedureSuccess($rows, 'sp_cerrarCajaParcial');

        return [
            'message' => $this->procedureMessage($firstRow, 'Caja cerrada parcialmente'),
            'summary' => $this->fetchSummary($requestedBoxId, true),
        ];
    }

    /**
     * Obtiene resumen de la caja
     * 
     * @return array Resumen con movimientos
     * @throws \Exception Si hay error
     */
    public function getBoxSummary(): array
    {
        $this->resolveCompactUser();
        $requestedBoxId = $this->resolveRequestedBoxId();
        $this->requireValidBoxId($requestedBoxId);

        return [
            'summary' => $this->fetchSummary($requestedBoxId, false),
        ];
    }

    private function resolveCompactUser(): array
    {
        $authResult = $this->authContext->resolve($this->request);

        if (!($authResult['success'] ?? false)) {
            throw new \Exception($authResult['message'] ?? 'Usuario no autenticado');
        }

        return $authResult['compact_user'] ?? [];
    }

    private function resolveRequestedBoxId(): ?int
    {
        $legacyParams = $this->request->input('_parametro', []);

        if (!is_array($legacyParams)) {
            return null;
        }

        $boxId = (int) ($legacyParams['idCaja'] ?? 0);

        return $boxId > 0 ? $boxId : null;
    }

    private function fetchSummary(int $boxId, bool $partial): array
    {
        $rows = $partial
            ? $this->repository()->getPartialBoxSummary($boxId)
            : $this->repository()->getBoxSummary($boxId);

        if ($rows === []) {
            $fallbackRow = $partial
                ? $this->repository()->getLatestPartialBoxSummaryFallback($boxId)
                : $this->repository()->getLatestBoxSummaryFallback($boxId);

            if ($fallbackRow !== null) {
                $rows = [$fallbackRow];
            }
        }

        if ($rows === []) {
            throw new \RuntimeException('Error al obtener el resumen de la caja', 500);
        }

        $summary = [];
        foreach ($rows as $row) {
            if (!isset($row['OBJ'])) {
                continue;
            }

            $decoded = json_decode((string) $row['OBJ'], true);
            if (is_array($decoded)) {
                $summary = $this->normalizeSummaryRow($decoded, $row, $partial);
                break;
            }
        }

        if ($summary === []) {
            throw new \RuntimeException('Error al decodificar el resumen de la caja', 500);
        }

        return $summary;
    }

    private function normalizeSummaryRow(array $decoded, array $row, bool $partial): array
    {
        $boxId = (int) ($decoded['caja_id'] ?? $decoded['caja']['id'] ?? $row['id_Caja'] ?? 0);

        if (!isset($decoded['caja_id']) && $boxId > 0) {
            $decoded['caja_id'] = $boxId;
        }

        if (!isset($decoded['estado'])) {
            $estadoCaja = (int) ($row['estadoCaja'] ?? 0);
            $decoded['estado'] = $partial
                ? ($estadoCaja === 3 ? 'PARCIALMENTE_CERRADA' : ($estadoCaja === 1 ? 'ABIERTA' : 'CERRADA'))
                : ($estadoCaja === 1 ? 'ABIERTA' : 'CERRADA');
        }

        if (!isset($decoded['usuario'])) {
            $decoded['usuario'] = (string) ($row['NusuarioApertura'] ?? $row['nombreUsuarioApertura'] ?? '');
        }

        if (!isset($decoded['arrPagos']) || !is_array($decoded['arrPagos'])) {
            $decoded['arrPagos'] = [];
        }

        return $decoded;
    }

    private function assertProcedureSuccess(array $rows, string $procedureName): array
    {
        if ($rows === []) {
            throw new \RuntimeException("Error de datos, Procedimiento: {$procedureName} sin respuesta", 500);
        }

        $firstRow = $rows[0];
        $procedureResult = isset($firstRow['_result']) ? (int) $firstRow['_result'] : 100;

        if ($procedureResult !== 100) {
            $message = trim((string) ($firstRow['msg'] ?? ''));
            if ($message === '') {
                $message = "Error de datos, Procedimiento: {$procedureName}";
            }

            throw new \RuntimeException($message, 400);
        }

        return $firstRow;
    }

    private function procedureMessage(array $row, string $defaultMessage): string
    {
        $message = trim((string) ($row['msg'] ?? ''));
        return $message !== '' ? $message : $defaultMessage;
    }

    private function requireValidBoxId(?int $boxId): void
    {
        if ($boxId === null || $boxId <= 0) {
            throw new \RuntimeException('Error de datos, faltan uno o más valores para la consulta', 422);
        }
    }

    private function repository(): CarwashRepository
    {
        $this->repository ??= new CarwashRepository();
        return $this->repository;
    }
}
