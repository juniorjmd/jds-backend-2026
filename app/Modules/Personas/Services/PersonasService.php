<?php
declare(strict_types=1);

namespace App\Modules\Personas\Services;

use App\Core\Http\Request;
use App\Modules\Personas\Repositories\PersonasRepository;

class PersonasService
{
    public function __construct(
        private Request $request,
        private $authContext,
        private ?PersonasRepository $repository = null
    ) {
    }

    public function searchOdooPersonTitle(): array
    {
        $this->ensureAuthenticated();
        $titles = $this->repository()->getPersonTitles();

        return [
            'error' => 'ok',
            'data' => $titles,
        ];
    }

    public function getClientMasters(): array
    {
        $this->ensureAuthenticated();
        $parameterCodes = [
            'ID_PAIS_DEFAULT',
            'ID_DEP_DEFAULT',
            'ID_CIUDAD_DEFAULT',
            'ID_TIPO_ID_CEDULA',
            'ID_TIPO_ID_NIT',
        ];

        $parameters = [];
        foreach ($this->repository()->getClientParameters($parameterCodes) as $row) {
            $code = (string) ($row['cod_parametro'] ?? '');
            if ($code === '') {
                continue;
            }

            $parameters[$code] = (int) ($row['par_id'] ?? 0);
        }

        return [
            'error' => 'ok',
            'datos' => [
                'parametros' => $parameters,
                'tipo_id_clientes' => $this->repository()->getClientIdTypes(),
                'empresas' => $this->repository()->getClientCompanies(),
                'paises' => $this->repository()->getClientCountries(),
                'departamentos' => $this->repository()->getClientDepartments(),
                'ciudades' => $this->repository()->getClientCities(),
            ],
        ];
    }

    public function searchLegacyCatalog(string $action, array $payload = []): array
    {
        $this->ensureAuthenticated();

        $data = match ($action) {
            'BUSCAR_ODOO_TIPO_ID' => $this->repository()->getLegacyIdTypes(),
            'BUSCAR_ODOO_PAIS' => $this->repository()->getLegacyCountries(),
            'BUSCAR_ODOO_DEP' => $this->repository()->getLegacyDepartments($this->toNullableInt($payload['_id_pais'] ?? null)),
            'BUSCAR_ODOO_CIUDAD' => $this->repository()->getLegacyCities($this->toNullableInt($payload['_state_id'] ?? null)),
            'BUSCAR_ODOO_TIPO_COMPANIA' => $this->repository()->getLegacyCompanies(),
            'BUSCAR_ODOO_CATEGORIAS' => $this->normalizeMasterOptions($this->repository()->getMasterOptions('categorias')),
            'BUSCAR_ODOO_CATEGORIAS_PRD' => $this->repository()->getLegacyProductCategories(),
            default => throw new \Exception('Accion legacy de catalogo no soportada'),
        };

        return [
            'error' => 'ok',
            'data' => $data,
            'numdata' => count($data),
        ];
    }

    public function searchLegacyClients(array $payload = []): array
    {
        $this->ensureAuthenticated();

        $searchType = strtolower(trim((string) ($payload['_tipo_busqueda'] ?? '')));
        $searchType = $searchType === 'nombre' ? 'nombre' : 'id';
        $searchValue = trim((string) ($payload['_dato'] ?? ''));
        $limit = (int) ($payload['_limit'] ?? 10);

        $clients = array_map(
            fn (array $client): array => $this->mapClientToLegacyPayload($client),
            $this->repository()->searchLegacyClients($searchType, $searchValue, $limit)
        );

        return [
            'error' => 'ok',
            'data' => $clients,
            'numdata' => count($clients),
        ];
    }

    public function createLegacyClient(array $payload = []): array
    {
        $this->ensureAuthenticated();
        $client = $this->upsertLocalClient($payload, false);

        return [
            'error' => 'ok',
            'data' => [$this->mapClientToLegacyPayload($client)],
            'numdata' => 1,
        ];
    }

    public function updateLegacyClient(array $payload = []): array
    {
        $this->ensureAuthenticated();
        $client = $this->upsertLocalClient($payload, true);

        return [
            'error' => 'ok',
            'data' => [$this->mapClientToLegacyPayload($client)],
            'numdata' => 1,
        ];
    }

    public function syncLegacyClientToControl(array $payload = [], bool $assignToDocument = false, int $documentOrder = 0): array
    {
        $this->ensureAuthenticated();

        $client = $this->upsertLocalClient($payload, true);
        $documentClientPayload = $this->mapClientToDocumentControlPayload($client);
        $existing = $this->repository()->findDocumentClientByVat((string) ($documentClientPayload['vat'] ?? ''));

        if ($existing === null) {
            $this->repository()->insertDocumentClient($documentClientPayload);
            $documentClientState = 'ok';
        } else {
            $this->repository()->updateDocumentClientByVat((string) $documentClientPayload['vat'], $documentClientPayload);
            $documentClientState = 'ok_ya_existe_control';
        }

        if ($assignToDocument && $documentOrder > 0) {
            $this->repository()->assignClientToDocument($documentOrder, (int) $client['id']);
        }

        return [
            'error' => $documentClientState,
            'data' => [$this->mapClientToLegacyPayload($client)],
            'numdata' => 1,
        ];
    }

    private function ensureAuthenticated(): void
    {
        $authResult = $this->authContext->resolve($this->request);

        if (!($authResult['success'] ?? false)) {
            throw new \Exception('Usuario no autenticado');
        }
    }

    private function repository(): PersonasRepository
    {
        $this->repository ??= new PersonasRepository();
        return $this->repository;
    }

    private function toNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $intValue = (int) $value;
        return $intValue > 0 ? $intValue : null;
    }

    private function normalizeMasterOptions(array $rows): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) ($row['dato'] ?? $row['id'] ?? 0),
                'display_name' => (string) ($row['label'] ?? $row['descripcion'] ?? ''),
                'parent_id' => (int) ($row['id'] ?? 0),
            ],
            $rows
        );
    }

    private function upsertLocalClient(array $payload, bool $allowUpdate): array
    {
        $clientPayload = $this->extractClientPayload($payload);
        $identification = trim((string) ($clientPayload['numIdentificacion'] ?? $clientPayload['vat'] ?? ''));

        if ($identification === '') {
            throw new \Exception('Identificacion del cliente requerida');
        }

        $existing = null;
        $clientId = (int) ($clientPayload['id'] ?? 0);
        if ($clientId > 0) {
            $existing = $this->repository()->findClientById($clientId);
        }

        $existing ??= $this->repository()->findClientByIdentification($identification);

        $normalized = $this->normalizeClientPersistencePayload($clientPayload, $existing);

        if ($existing === null) {
            $id = $this->repository()->insertClient($normalized);
            $created = $this->repository()->findClientById($id);

            if ($created === null) {
                throw new \Exception('No fue posible crear el cliente');
            }

            return $created;
        }

        if (!$allowUpdate) {
            return $existing;
        }

        $this->repository()->updateClient((int) $existing['id'], $normalized);
        $updated = $this->repository()->findClientById((int) $existing['id']);

        if ($updated === null) {
            throw new \Exception('No fue posible actualizar el cliente');
        }

        return $updated;
    }

    private function extractClientPayload(array $payload): array
    {
        $source = $payload['_arraydatos'] ?? $payload['_datos_insert'] ?? [];

        if (!is_array($source)) {
            throw new \Exception('Payload de cliente invalido');
        }

        return $source;
    }

    private function normalizeClientPersistencePayload(array $payload, ?array $existing = null): array
    {
        $isCompany = $payload['is_empresa'] ?? $payload['company_type'] ?? false;
        $isCompany = is_string($isCompany)
            ? in_array(strtolower($isCompany), ['1', 'true', 'company', 'si', 'yes'], true)
            : (bool) $isCompany;

        $firstName = trim((string) ($payload['nombre'] ?? $payload['name'] ?? $existing['nombre'] ?? ''));
        $secondName = trim((string) ($payload['sec_nombre'] ?? $existing['sec_nombre'] ?? ''));
        $lastName = trim((string) ($payload['apellido'] ?? $existing['apellido'] ?? ''));
        $secondLastName = trim((string) ($payload['sec_apellido'] ?? $existing['sec_apellido'] ?? ''));
        $fullName = trim((string) ($payload['nombreCompleto'] ?? $payload['display_name'] ?? ''));

        if ($fullName === '') {
            $fullName = trim(implode(' ', array_filter([$firstName, $secondName, $lastName, $secondLastName], fn ($value): bool => $value !== '')));
        }

        if ($fullName === '') {
            $fullName = trim((string) ($payload['numIdentificacion'] ?? $payload['vat'] ?? 'Cliente sin nombre'));
        }

        return [
            'tipoIdentificacion' => (int) ($payload['tipoIdentificacion'] ?? $payload['l10n_latam_identification_type_id'] ?? $existing['tipoIdentificacion'] ?? 0),
            'numIdentificacion' => trim((string) ($payload['numIdentificacion'] ?? $payload['vat'] ?? $existing['numIdentificacion'] ?? '')),
            'nombre' => $firstName,
            'sec_nombre' => $secondName,
            'apellido' => $lastName,
            'sec_apellido' => $secondLastName,
            'nombreCompleto' => $fullName,
            'direccionRecibo' => trim((string) ($payload['direccionRecibo'] ?? $payload['street'] ?? $existing['direccionRecibo'] ?? '')),
            'telefono' => trim((string) ($payload['telefono'] ?? $payload['mobile'] ?? $existing['telefono'] ?? '')),
            'email' => trim((string) ($payload['email'] ?? $existing['email'] ?? '')),
            'tipDieccion' => $this->toNullableInt($payload['tipDieccion'] ?? $existing['tipDieccion'] ?? null),
            'calle' => trim((string) ($payload['calle'] ?? $payload['street'] ?? $existing['calle'] ?? '')),
            'calle2' => trim((string) ($payload['calle2'] ?? $payload['street2'] ?? $existing['calle2'] ?? '')),
            'barrio' => trim((string) ($payload['barrio'] ?? $existing['barrio'] ?? '')),
            'pais' => $this->toNullableInt($payload['pais'] ?? $payload['country_id'] ?? $existing['pais'] ?? null),
            'departamento' => $this->toNullableInt($payload['departamento'] ?? $payload['state_id'] ?? $existing['departamento'] ?? null),
            'ciudad' => $this->toNullableInt($payload['ciudad'] ?? $existing['ciudad'] ?? null),
            'cod_postal' => trim((string) ($payload['cod_postal'] ?? $payload['zip'] ?? $existing['cod_postal'] ?? '')),
            'nif' => trim((string) ($payload['nif'] ?? $existing['nif'] ?? '')),
            'puestoTrabajo' => trim((string) ($payload['puestoTrabajo'] ?? $payload['function'] ?? $existing['puestoTrabajo'] ?? '')),
            'telefono2' => trim((string) ($payload['telefono2'] ?? $payload['phone'] ?? $existing['telefono2'] ?? '')),
            'pagina' => trim((string) ($payload['pagina'] ?? $existing['pagina'] ?? '')),
            'titulo' => trim((string) ($payload['titulo'] ?? $payload['title'] ?? $existing['titulo'] ?? '')),
            'categoria' => trim((string) ($payload['categoria'] ?? $payload['category_id'] ?? $existing['categoria'] ?? '')),
            'is_empresa' => $isCompany ? 1 : 0,
            'padre_id' => $this->toNullableInt($payload['padre_id'] ?? $payload['parent_id'] ?? $existing['padre_id'] ?? null),
            'retefuenteCompras' => (int) (($payload['retefuenteCompras'] ?? $existing['retefuenteCompras'] ?? false) ? 1 : 0),
            'retefuentesVentas' => (int) (($payload['retefuentesVentas'] ?? $existing['retefuentesVentas'] ?? false) ? 1 : 0),
        ];
    }

    private function mapClientToLegacyPayload(array $client): array
    {
        return [
            'id' => (int) ($client['id'] ?? 0),
            'name' => (string) ($client['nombreCompleto'] ?? ''),
            'parent_id' => isset($client['padre_id']) && $client['padre_id'] !== null ? (int) $client['padre_id'] : false,
            'display_name' => (string) ($client['nombreCompleto'] ?? ''),
            'company_type' => !empty($client['is_empresa']) ? 'company' : 'person',
            'is_company' => !empty($client['is_empresa']),
            'email' => (string) ($client['email'] ?? ''),
            'mobile' => (string) ($client['telefono'] ?? ''),
            'phone' => (string) ($client['telefono2'] ?? ''),
            'type' => '',
            'vat' => (string) ($client['numIdentificacion'] ?? ''),
            'lang' => 'es_CO',
            'street' => (string) ($client['calle'] ?? $client['direccionRecibo'] ?? ''),
            'city' => (string) ($client['ciudad'] ?? ''),
            'street2' => (string) ($client['calle2'] ?? ''),
            'state_id' => $this->toNullableInt($client['departamento'] ?? null) ?? false,
            'zip' => (string) ($client['cod_postal'] ?? ''),
            'country_id' => $this->toNullableInt($client['pais'] ?? null) ?? false,
            'function' => (string) ($client['puestoTrabajo'] ?? ''),
            'category_id' => (string) ($client['categoria'] ?? ''),
            'title' => (string) ($client['titulo'] ?? ''),
            'l10n_latam_identification_type_id' => $this->toNullableInt($client['tipoIdentificacion'] ?? null) ?? false,
            'tipoIdentificacion' => $this->toNullableInt($client['tipoIdentificacion'] ?? null),
            'numIdentificacion' => (string) ($client['numIdentificacion'] ?? ''),
            'nombreCompleto' => (string) ($client['nombreCompleto'] ?? ''),
        ];
    }

    private function mapClientToDocumentControlPayload(array $client): array
    {
        return [
            'id' => (int) ($client['id'] ?? 0),
            'name' => (string) ($client['nombreCompleto'] ?? ''),
            'parent_id' => $this->toNullableInt($client['padre_id'] ?? null),
            'display_name' => (string) ($client['nombreCompleto'] ?? ''),
            'company_type' => !empty($client['is_empresa']) ? 'company' : 'person',
            'is_company' => !empty($client['is_empresa']) ? '1' : '0',
            'email' => (string) ($client['email'] ?? ''),
            'mobile' => (string) ($client['telefono'] ?? ''),
            'phone' => (string) ($client['telefono2'] ?? ''),
            'type' => '',
            'vat' => (string) ($client['numIdentificacion'] ?? ''),
            'lang' => 'es_CO',
            'street' => (string) ($client['calle'] ?? $client['direccionRecibo'] ?? ''),
            'city' => (string) ($client['ciudad'] ?? ''),
            'street2' => (string) ($client['calle2'] ?? ''),
            'state_id' => $this->toNullableInt($client['departamento'] ?? null),
            'zip' => (string) ($client['cod_postal'] ?? ''),
            'country_id' => $this->toNullableInt($client['pais'] ?? null),
            'function' => (string) ($client['puestoTrabajo'] ?? ''),
            'category_id' => $this->toNullableInt($client['categoria'] ?? null),
            'title' => (string) ($client['titulo'] ?? ''),
            'l10n_latam_identification_type_id' => $this->toNullableInt($client['tipoIdentificacion'] ?? null),
            'nombre_pais' => '',
            'nombre_estado' => '',
            'active' => 1,
        ];
    }
}
