<?php
/**
 * tests/Unit/CarwashServiceTest.php
 * 
 * Tests que validan:
 * 1. CarwashService existe con métodos correctos
 * 2. Respuestas tienen estructura JSON esperada
 * 3. Manejo de errores
 */

require_once __DIR__ . '/../../vendor/autoload.php';

class CarwashServiceTest
{
    private int $passCount = 0;
    private int $failCount = 0;

    private function createFakeRepository(): \App\Modules\Carwash\Repositories\CarwashRepository
    {
        return new class extends \App\Modules\Carwash\Repositories\CarwashRepository {
            public function __construct()
            {
            }

            public function openBox(int $userId, int $boxId, float $initialAmount): array
            {
                return [['_result' => 100, 'msg' => 'Caja abierta correctamente']];
            }

            public function closeBox(int $userId, int $boxId): array
            {
                return [['_result' => 100, 'msg' => 'Caja cerrada correctamente']];
            }

            public function closePartialBox(int $userId, int $boxId): array
            {
                return [['_result' => 100, 'msg' => 'Caja cerrada parcialmente']];
            }

            public function getBoxSummary(int $boxId): array
            {
                return [[
                    'OBJ' => json_encode([
                        'id' => $boxId,
                        'caja_id' => $boxId,
                        'estado' => 'CERRADA',
                        'usuario' => 'test_user',
                        'usuario_apertura' => 1,
                        'usuario_cierre' => 1,
                        'fecha_apertura' => '2026-04-07 08:00:00',
                        'fecha_cierre' => '2026-04-07 18:00:00',
                        'base' => 250000,
                        'sub_total_venta' => 100000,
                        'total_iva' => 19000,
                        'total_descuento' => 0,
                        'total_venta' => 119000,
                        'efectivo' => 119000,
                        'pagos' => 119000,
                        'creditos' => 0,
                        'recaudos' => 0,
                        'total_gastos' => 0,
                        'id_cierre_total' => 77,
                        'ingresoEfectivo' => 119000,
                        'recaudos_externos' => 0,
                        'arrPagos' => [['nombrepago' => 'Efectivo', 'total' => 119000]],
                    ]),
                ]];
            }

            public function getLatestBoxSummaryFallback(int $boxId): ?array
            {
                return [
                    'OBJ' => json_encode([
                        'id' => 901,
                        'caja_id' => $boxId,
                        'estado' => 'ABIERTA',
                        'usuario' => 'fallback_user',
                        'usuario_apertura' => 1,
                        'usuario_cierre' => 0,
                        'fecha_apertura' => '2026-04-08 08:00:00',
                        'fecha_cierre' => null,
                        'base' => 0,
                        'sub_total_venta' => 0,
                        'total_iva' => 0,
                        'total_descuento' => 0,
                        'total_venta' => 0,
                        'efectivo' => 0,
                        'pagos' => 0,
                        'creditos' => 0,
                        'recaudos' => 0,
                        'total_gastos' => 0,
                        'id_cierre_total' => 0,
                        'ingresoEfectivo' => 0,
                        'recaudos_externos' => 0,
                        'arrPagos' => [],
                    ]),
                ];
            }

            public function getPartialBoxSummary(int $boxId): array
            {
                return [[
                    'OBJ' => json_encode([
                        'id' => $boxId,
                        'caja_id' => $boxId,
                        'estado' => 'PARCIALMENTE_CERRADA',
                        'usuario' => 'test_user',
                        'usuario_apertura' => 1,
                        'usuario_cierre' => 1,
                        'fecha_apertura' => '2026-04-07 08:00:00',
                        'fecha_cierre' => '2026-04-07 12:00:00',
                        'base' => 250000,
                        'sub_total_venta' => 50000,
                        'total_iva' => 9500,
                        'total_descuento' => 0,
                        'total_venta' => 59500,
                        'efectivo' => 59500,
                        'pagos' => 59500,
                        'creditos' => 0,
                        'recaudos' => 0,
                        'total_gastos' => 0,
                        'id_cierre_total' => 78,
                        'ingresoEfectivo' => 59500,
                        'recaudos_externos' => 0,
                        'arrPagos' => [['nombrepago' => 'Efectivo', 'total' => 59500]],
                    ]),
                ]];
            }

            public function getLatestPartialBoxSummaryFallback(int $boxId): ?array
            {
                return [
                    'OBJ' => json_encode([
                        'id' => 902,
                        'caja_id' => $boxId,
                        'estado' => 'PARCIALMENTE_CERRADA',
                        'usuario' => 'fallback_user',
                        'usuario_apertura' => 1,
                        'usuario_cierre' => 1,
                        'fecha_apertura' => '2026-04-08 08:00:00',
                        'fecha_cierre' => '2026-04-08 12:00:00',
                        'base' => 0,
                        'sub_total_venta' => 0,
                        'total_iva' => 0,
                        'total_descuento' => 0,
                        'total_venta' => 0,
                        'efectivo' => 0,
                        'pagos' => 0,
                        'creditos' => 0,
                        'recaudos' => 0,
                        'total_gastos' => 0,
                        'id_cierre_total' => 901,
                        'ingresoEfectivo' => 0,
                        'recaudos_externos' => 0,
                        'arrPagos' => [],
                    ]),
                ];
            }

            public function getBoxById(int $boxId): ?array
            {
                return [
                    'id' => $boxId,
                    'nombreEstado' => 'Abierta',
                    'fechaEstadoCaja' => '2026-04-07 08:00:00',
                    'nombreUsuarioEstadoCaja' => 'test_user',
                ];
            }
        };
    }

    /**
     * Crea un mock de AuthContext compatible con resolve()
     */
    private function createMockAuthContext(?array $user): object
    {
        return new class($user) {
            private $userData;

            public function __construct($data)
            {
                $this->userData = $data;
            }

            public function resolve($request): array
            {
                return $this->userData === null
                    ? ['success' => false, 'message' => 'Usuario no autenticado']
                    : [
                        'success' => true,
                        'compact_user' => [
                            'id' => $this->userData['ID'] ?? 1,
                            'nombre' => $this->userData['USUARIO'] ?? 'admin',
                        ],
                    ];
            }
        };
    }

    public function run()
    {
        echo "\n========== CARWASH SERVICE TEST ==========\n\n";

        $this->testCarwashServiceExists();
        $this->testResponseStructureSuccess();
        $this->testResponseStructureError();
        $this->testOpenBoxReturnType();
        $this->testFallbackSummaryWhenProcedureReturnsEmpty();
        $this->testServiceRequiresAuthentication();

        $this->printSummary();

        exit($this->failCount === 0 ? 0 : 1);
    }

    private function testCarwashServiceExists(): void
    {
        echo "TEST 1: CarwashService exists and has methods... ";

        try {
            $service = \App\Modules\Carwash\Services\CarwashService::class;

            $methods = ['openBox', 'closeBox', 'closePartialBox', 'getBoxSummary'];

            foreach ($methods as $method) {
                if (!method_exists($service, $method)) {
                    throw new \Exception("Method $method not found in CarwashService");
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testResponseStructureSuccess(): void
    {
        echo "TEST 2: Response has correct JSON structure (success)... ";

        try {
            $body = ['action' => 'ABRIR_CAJA_ACTIVA', '_parametro' => ['idCaja' => 5], 'caja_motivo' => 'Test'];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            // Mock AuthContext usando un proxy
            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'test_user']);

            $service = new \App\Modules\Carwash\Services\CarwashService($request, $mockAuthContext, $this->createFakeRepository());
            $result = $service->openBox('Test motivo', 500000);

            if (!is_array($result)) {
                throw new \Exception("openBox did not return array");
            }

            if (!array_key_exists('message', $result)) {
                throw new \Exception("Response missing message");
            }

            if (!array_key_exists('box', $result)) {
                throw new \Exception("Response missing box");
            }

            if (!array_key_exists('caja_id', $result['box'])) {
                throw new \Exception("Response box missing caja_id");
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testResponseStructureError(): void
    {
        echo "TEST 3: Error response has correct structure... ";

        try {
            $body = ['_parametro' => ['idCaja' => 5]];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(null); // Sin usuario

            $service = new \App\Modules\Carwash\Services\CarwashService($request, $mockAuthContext, $this->createFakeRepository());

            try {
                $service->openBox();
                throw new \Exception("Expected exception for unauthenticated user");
            } catch (\Exception $e) {
                if (strpos($e->getMessage(), 'Usuario no autenticado') === false) {
                    throw new \Exception("Wrong error message: {$e->getMessage()}");
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testOpenBoxReturnType(): void
    {
        echo "TEST 4: openBox returns correct data types... ";

        try {
            $body = ['action' => 'ABRIR_CAJA_ACTIVA', '_parametro' => ['idCaja' => 8]];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'admin', 'ID' => 99]);

            $service = new \App\Modules\Carwash\Services\CarwashService($request, $mockAuthContext, $this->createFakeRepository());
            $result = $service->openBox('Test', 500000);

            if (!is_int($result['box']['caja_id'])) {
                throw new \Exception("caja_id must be int");
            }

            if (!is_string($result['box']['usuario'])) {
                throw new \Exception("usuario must be string");
            }

            if (!is_string($result['box']['estado'])) {
                throw new \Exception("estado must be string");
            }

            if (!is_numeric($result['box']['monto_inicial'])) {
                throw new \Exception("monto_inicial must be numeric");
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testFallbackSummaryWhenProcedureReturnsEmpty(): void
    {
        echo "TEST 5: getBoxSummary uses fallback when procedure returns empty... ";

        try {
            $request = new \App\Core\Http\Request('POST', [], ['_parametro' => ['idCaja' => 12]], [], []);
            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'admin', 'ID' => 2]);

            $repository = new class extends \App\Modules\Carwash\Repositories\CarwashRepository {
                public function __construct()
                {
                }

                public function getBoxSummary(int $boxId): array
                {
                    return [];
                }

                public function getLatestBoxSummaryFallback(int $boxId): ?array
                {
                    return [
                        'OBJ' => json_encode([
                            'id' => 13,
                            'caja_id' => $boxId,
                            'estado' => 'ABIERTA',
                            'usuario' => 'jose de jesus dominguez',
                            'fecha_apertura' => '2025-01-22 21:05:33',
                            'arrPagos' => [],
                        ]),
                    ];
                }
            };

            $service = new \App\Modules\Carwash\Services\CarwashService($request, $mockAuthContext, $repository);
            $result = $service->getBoxSummary();

            if (($result['summary']['caja_id'] ?? null) !== 12) {
                throw new \Exception('Fallback summary did not return expected caja_id');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testServiceRequiresAuthentication(): void
    {
        echo "TEST 6: All methods require authentication... ";

        try {
            $body = ['_parametro' => ['idCaja' => 9]];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(null);

            $service = new \App\Modules\Carwash\Services\CarwashService($request, $mockAuthContext, $this->createFakeRepository());

            $methods = ['openBox', 'closeBox', 'closePartialBox', 'getBoxSummary'];

            foreach ($methods as $method) {
                try {
                    $service->$method();
                    throw new \Exception("$method did not throw exception for unauthenticated user");
                } catch (\Exception $e) {
                    if (strpos($e->getMessage(), 'Usuario no autenticado') === false) {
                        throw $e;
                    }
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function printSummary(): void
    {
        $total = $this->passCount + $this->failCount;
        echo "\n========== RESULT ==========\n";
        echo "PASSED: {$this->passCount}/{$total}\n";
        echo "FAILED: {$this->failCount}/{$total}\n";
        echo "===========================\n\n";
    }
}

$test = new CarwashServiceTest();
$test->run();
