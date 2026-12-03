<?php
require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Http\Request;
use App\Modules\Personas\Repositories\PersonasRepository;
use App\Modules\Personas\Services\PersonasService;

class PersonasServiceAuthContextStub
{
    public function __construct(private bool $success = true)
    {
    }

    public function resolve(Request $request): array
    {
        return $this->success ? ['success' => true, 'user_id' => 1] : ['success' => false];
    }
}

class PersonasServiceTest
{
    private int $passCount = 0;
    private int $failCount = 0;

    private function createFakeRepository(): PersonasRepository
    {
        return new class extends PersonasRepository {
            public function __construct()
            {
            }

            public function getPersonTitles(): array
            {
                return [
                    ['id' => 1, 'display_name' => 'Sr.'],
                    ['id' => 2, 'display_name' => 'Sra.'],
                ];
            }

            public function getClientParameters(array $codes): array
            {
                return [
                    ['cod_parametro' => 'ID_PAIS_DEFAULT', 'par_id' => 1],
                    ['cod_parametro' => 'ID_DEP_DEFAULT', 'par_id' => 11],
                    ['cod_parametro' => 'ID_CIUDAD_DEFAULT', 'par_id' => 11001],
                    ['cod_parametro' => 'ID_TIPO_ID_CEDULA', 'par_id' => 1],
                    ['cod_parametro' => 'ID_TIPO_ID_NIT', 'par_id' => 2],
                ];
            }

            public function getClientIdTypes(): array
            {
                return [['id' => 1, 'display_name' => 'Cedula']];
            }

            public function getClientCompanies(): array
            {
                return [['id' => 7, 'nombreCompleto' => 'JDS Principal SAS']];
            }

            public function getClientCountries(): array
            {
                return [['id' => 1, 'nombre' => 'Colombia']];
            }

            public function getClientDepartments(): array
            {
                return [['id' => 11, 'nombre' => 'Bogota D.C.']];
            }

            public function getClientCities(): array
            {
                return [['id' => 11001, 'nombre' => 'Bogota']];
            }

            public function getLegacyIdTypes(): array
            {
                return [['id' => 1, 'display_name' => 'Cedula']];
            }

            public function getLegacyCountries(): array
            {
                return [['id' => 57, 'display_name' => 'Colombia']];
            }

            public function getLegacyDepartments(?int $countryId = null): array
            {
                return [['id' => 11, 'cod_pais' => $countryId ?? 57, 'display_name' => 'Bogota D.C.']];
            }

            public function getLegacyCities(?int $departmentId = null): array
            {
                return [['id' => 11001, 'cod_departamento' => $departmentId ?? 11, 'city_code' => 11001, 'display_name' => 'Bogota']];
            }

            public function getLegacyCompanies(): array
            {
                return [['id' => 7, 'display_name' => 'JDS Principal SAS', 'company_type' => 'company']];
            }

            public function getMasterOptions(string $master): array
            {
                if ($master === 'categorias') {
                    return [[
                        'id' => 1,
                        'dato' => 10,
                        'label' => 'Preferencial',
                        'descripcion' => 'Preferencial',
                        'id_maestro' => 'categorias',
                    ]];
                }

                return [];
            }

            public function getLegacyProductCategories(): array
            {
                return [['id' => 20, 'parent_id' => 0, 'display_name' => 'Accesorios']];
            }

            public function searchLegacyClients(string $searchType, string $searchValue, int $limit = 10): array
            {
                return [[
                    'id' => 9,
                    'tipoIdentificacion' => 1,
                    'numIdentificacion' => '123',
                    'nombreCompleto' => 'Juan Perez',
                    'telefono' => '300',
                    'telefono2' => '601',
                    'email' => 'juan@test.com',
                    'calle' => 'Cra 1',
                    'calle2' => 'Apto 2',
                    'departamento' => 11,
                    'pais' => 57,
                    'categoria' => '10',
                    'titulo' => 'Sr',
                    'is_empresa' => 0,
                    'padre_id' => null,
                ]];
            }

            public function findClientByIdentification(string $identification): ?array
            {
                return $identification === '123'
                    ? [
                        'id' => 9,
                        'tipoIdentificacion' => 1,
                        'numIdentificacion' => '123',
                        'nombre' => 'Juan',
                        'sec_nombre' => '',
                        'apellido' => 'Perez',
                        'sec_apellido' => '',
                        'nombreCompleto' => 'Juan Perez',
                        'telefono' => '300',
                        'telefono2' => '601',
                        'email' => 'juan@test.com',
                        'calle' => 'Cra 1',
                        'calle2' => 'Apto 2',
                        'direccionRecibo' => 'Cra 1',
                        'departamento' => 11,
                        'pais' => 57,
                        'ciudad' => 11001,
                        'cod_postal' => '110111',
                        'puestoTrabajo' => 'Compras',
                        'categoria' => '10',
                        'titulo' => 'Sr',
                        'is_empresa' => 0,
                        'padre_id' => null,
                        'retefuenteCompras' => 0,
                        'retefuentesVentas' => 0,
                    ]
                    : null;
            }

            public function findClientById(int $id): ?array
            {
                if ($id === 9) {
                    return $this->findClientByIdentification('123');
                }

                if ($id === 12) {
                    return [
                        'id' => 12,
                        'tipoIdentificacion' => 1,
                        'numIdentificacion' => '555',
                        'nombre' => 'Nuevo',
                        'sec_nombre' => '',
                        'apellido' => 'Cliente',
                        'sec_apellido' => '',
                        'nombreCompleto' => 'Nuevo Cliente',
                        'telefono' => '',
                        'telefono2' => '',
                        'email' => '',
                        'calle' => '',
                        'calle2' => '',
                        'direccionRecibo' => '',
                        'departamento' => null,
                        'pais' => null,
                        'ciudad' => null,
                        'cod_postal' => '',
                        'puestoTrabajo' => '',
                        'categoria' => '',
                        'titulo' => '',
                        'is_empresa' => 0,
                        'padre_id' => null,
                        'retefuenteCompras' => 0,
                        'retefuentesVentas' => 0,
                    ];
                }

                return null;
            }

            public function insertClient(array $data): int
            {
                return 12;
            }

            public function updateClient(int $id, array $data): bool
            {
                return true;
            }

            public function findDocumentClientByVat(string $identification): ?array
            {
                return null;
            }

            public function insertDocumentClient(array $data): int
            {
                return 33;
            }

            public function updateDocumentClientByVat(string $identification, array $data): bool
            {
                return true;
            }

            public function assignClientToDocument(int $documentOrder, int $clientId): bool
            {
                return true;
            }
        };
    }

    public function run(): void
    {
        echo "\n========== PERSONAS SERVICE TEST ==========\n\n";

        $this->testSearchOdooPersonTitleReturnsArray();
        $this->testGetClientMastersReturnsArray();
        $this->testSearchLegacyCatalogReturnsArray();
        $this->testSearchLegacyClientsReturnsLegacyShape();
        $this->testCreateLegacyClientReturnsLegacyShape();
        $this->testSyncLegacyClientToControlReturnsLegacyShape();
        $this->testServiceRequiresAuthentication();

        $this->printSummary();
        exit($this->failCount === 0 ? 0 : 1);
    }

    private function service(bool $success = true): PersonasService
    {
        return new PersonasService(
            new Request('POST', [], [], [], []),
            new PersonasServiceAuthContextStub($success),
            $this->createFakeRepository()
        );
    }

    private function testSearchOdooPersonTitleReturnsArray(): void
    {
        echo "TEST 1: searchOdooPersonTitle returns data... ";

        try {
            $result = $this->service()->searchOdooPersonTitle();

            if (!is_array($result) || ($result['error'] ?? '') !== 'ok' || !isset($result['data'][0]['display_name'])) {
                throw new \Exception('invalid Odoo title response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testGetClientMastersReturnsArray(): void
    {
        echo "TEST 2: getClientMasters returns data... ";

        try {
            $result = $this->service()->getClientMasters();

            if (($result['error'] ?? '') !== 'ok' || !isset($result['datos']['parametros'], $result['datos']['tipo_id_clientes'], $result['datos']['ciudades'])) {
                throw new \Exception('invalid client masters response');
            }

            if (($result['datos']['parametros']['ID_TIPO_ID_NIT'] ?? null) !== 2) {
                throw new \Exception('missing expected client parameter');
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
        echo "TEST 7: Personas service requires authentication... ";

        try {
            $this->service(false)->getClientMasters();
            throw new \Exception('Expected exception was not thrown');
        } catch (\Exception $e) {
            if ($e->getMessage() !== 'Usuario no autenticado') {
                echo "✗ FAILED: {$e->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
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

    private function testSearchLegacyCatalogReturnsArray(): void
    {
        echo "TEST 3: searchLegacyCatalog returns data... ";

        try {
            $result = $this->service()->searchLegacyCatalog('BUSCAR_ODOO_TIPO_ID');

            if (($result['error'] ?? '') !== 'ok' || ($result['numdata'] ?? 0) < 1) {
                throw new \Exception('invalid legacy catalog response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testSearchLegacyClientsReturnsLegacyShape(): void
    {
        echo "TEST 4: searchLegacyClients returns legacy-compatible data... ";

        try {
            $result = $this->service()->searchLegacyClients([
                '_tipo_busqueda' => 'id',
                '_dato' => '123',
                '_limit' => 1,
            ]);

            if (($result['error'] ?? '') !== 'ok' || ($result['data'][0]['vat'] ?? '') !== '123') {
                throw new \Exception('invalid legacy clients response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreateLegacyClientReturnsLegacyShape(): void
    {
        echo "TEST 5: createLegacyClient returns created client... ";

        try {
            $result = $this->service()->createLegacyClient([
                '_arraydatos' => [
                    'tipoIdentificacion' => 1,
                    'numIdentificacion' => '555',
                    'nombreCompleto' => 'Nuevo Cliente',
                ],
            ]);

            if (($result['error'] ?? '') !== 'ok' || ($result['data'][0]['id'] ?? 0) !== 12) {
                throw new \Exception('invalid create legacy client response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testSyncLegacyClientToControlReturnsLegacyShape(): void
    {
        echo "TEST 6: syncLegacyClientToControl returns legacy-compatible payload... ";

        try {
            $result = $this->service()->syncLegacyClientToControl([
                '_arraydatos' => [
                    'tipoIdentificacion' => 1,
                    'numIdentificacion' => '123',
                    'nombreCompleto' => 'Juan Perez',
                ],
            ], true, 99);

            if (($result['numdata'] ?? 0) !== 1 || !isset($result['data'][0]['display_name'])) {
                throw new \Exception('invalid sync legacy client response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }
}

(new PersonasServiceTest())->run();
