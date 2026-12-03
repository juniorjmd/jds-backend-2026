<?php
declare(strict_types=1);

namespace App\Modules\Personas\Repositories;

use App\Core\Database\BaseRepository;

class PersonasRepository extends BaseRepository
{
    public function getMasterOptions(string $master): array
    {
        return $this->fetchAll(
            'SELECT id, dato, label, descripcion, id_maestro
             FROM vw_maestros
             WHERE id_maestro = :master
             ORDER BY id ASC, dato ASC',
            ['master' => $master]
        );
    }

    public function getPersonTitles(): array
    {
        return $this->fetchAll(
            'SELECT id, label AS display_name FROM vw_maestros WHERE id_maestro = :master ORDER BY id ASC',
            ['master' => 'titulos']
        );
    }

    public function getClientParameters(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $placeholders = [];
        $params = [];

        foreach (array_values($codes) as $index => $code) {
            $key = ':code' . $index;
            $placeholders[] = $key;
            $params[$key] = $code;
        }

        return $this->fetchAll(
            'SELECT cod_parametro, par_id FROM parametros WHERE cod_parametro IN (' . implode(', ', $placeholders) . ')',
            $params
        );
    }

    public function getClientIdTypes(): array
    {
        return $this->fetchAll('SELECT * FROM mst_per_clientes_tipos_id ORDER BY id ASC');
    }

    public function getClientCompanies(): array
    {
        return $this->fetchAll('SELECT * FROM mst_per_clientes WHERE is_empresa = 1 ORDER BY nombreCompleto ASC');
    }

    public function getClientCountries(): array
    {
        return $this->fetchAll('SELECT * FROM mst_per_clientes_paises ORDER BY nombre ASC');
    }

    public function getClientDepartments(): array
    {
        return $this->fetchAll('SELECT * FROM mst_per_clientes_deptos ORDER BY nombre ASC');
    }

    public function getClientCities(): array
    {
        return $this->fetchAll('SELECT * FROM mst_per_clientes_ciudades ORDER BY nombre ASC');
    }

    public function getLegacyIdTypes(): array
    {
        return $this->fetchAll(
            'SELECT id, display_name, name, description, l10n_co_document_code
             FROM mst_per_clientes_tipos_id
             ORDER BY id ASC'
        );
    }

    public function getLegacyCountries(): array
    {
        return $this->fetchAll(
            'SELECT id, cod_pais, nombre AS display_name
             FROM mst_per_clientes_paises
             ORDER BY nombre ASC'
        );
    }

    public function getLegacyDepartments(?int $countryId = null): array
    {
        $sql = 'SELECT id, cod_pais, nombre AS display_name
                FROM mst_per_clientes_deptos';
        $params = [];

        if ($countryId !== null && $countryId > 0) {
            $sql .= ' WHERE cod_pais = :country';
            $params['country'] = $countryId;
        }

        $sql .= ' ORDER BY nombre ASC';

        return $this->fetchAll($sql, $params);
    }

    public function getLegacyCities(?int $departmentId = null): array
    {
        $sql = 'SELECT id, cod_pais, cod_departamento, cod_ciudad AS city_code, nombre AS display_name
                FROM mst_per_clientes_ciudades';
        $params = [];

        if ($departmentId !== null && $departmentId > 0) {
            $sql .= ' WHERE cod_departamento = :department';
            $params['department'] = $departmentId;
        }

        $sql .= ' ORDER BY nombre ASC';

        return $this->fetchAll($sql, $params);
    }

    public function getLegacyCompanies(): array
    {
        return $this->fetchAll(
            "SELECT id, nombreCompleto AS display_name, 'company' AS company_type
             FROM mst_per_clientes
             WHERE is_empresa = 1
             ORDER BY nombreCompleto ASC"
        );
    }

    public function getLegacyProductCategories(): array
    {
        return $this->fetchAll(
            'SELECT id, idPadreCategoria AS parent_id, nombre AS display_name
             FROM vw_inv_categorias
             ORDER BY id ASC'
        );
    }

    public function searchLegacyClients(string $searchType, string $searchValue, int $limit = 10): array
    {
        $limit = max(1, min($limit, 200));
        $params = ['limit' => $limit];
        $sql = 'SELECT *
                FROM mst_per_clientes
                WHERE COALESCE(is_empresa, 0) = 0';

        if ($searchValue !== '') {
            if ($searchType === 'id') {
                $sql .= ' AND numIdentificacion = :value';
                $params['value'] = $searchValue;
            } else {
                $sql .= ' AND nombreCompleto LIKE :value';
                $params['value'] = '%' . $searchValue . '%';
            }
        }

        $sql .= ' ORDER BY nombreCompleto ASC LIMIT :limit';

        return $this->fetchAll($sql, $params);
    }

    public function findClientByIdentification(string $identification): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM mst_per_clientes WHERE numIdentificacion = :identification LIMIT 1',
            ['identification' => $identification]
        );
    }

    public function findClientById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM mst_per_clientes WHERE id = :id LIMIT 1',
            ['id' => $id]
        );
    }

    public function insertClient(array $data): int
    {
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO mst_per_clientes (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', array_map(fn (string $column): string => ':' . $column, $columns))
        );

        $this->execute($sql, $data);

        return (int) $this->db->lastInsertId();
    }

    public function updateClient(int $id, array $data): bool
    {
        if ($data === []) {
            return true;
        }

        $assignments = [];
        foreach (array_keys($data) as $column) {
            $assignments[] = $column . ' = :' . $column;
        }

        $data['id'] = $id;

        return $this->execute(
            'UPDATE mst_per_clientes SET ' . implode(', ', $assignments) . ' WHERE id = :id',
            $data
        );
    }

    public function findDocumentClientByVat(string $identification): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM documentos_clientes WHERE vat = :identification LIMIT 1',
            ['identification' => $identification]
        );
    }

    public function insertDocumentClient(array $data): int
    {
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO documentos_clientes (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', array_map(fn (string $column): string => ':' . $column, $columns))
        );

        $this->execute($sql, $data);

        return (int) $this->db->lastInsertId();
    }

    public function updateDocumentClientByVat(string $identification, array $data): bool
    {
        if ($data === []) {
            return true;
        }

        $existing = $this->findDocumentClientByVat($identification);
        if ($existing === null) {
            return false;
        }

        unset($data['id']);

        $assignments = [];
        foreach (array_keys($data) as $column) {
            $assignments[] = $column . ' = :' . $column;
        }

        $data['id_document_client'] = (int) ($existing['id'] ?? 0);

        return $this->execute(
            'UPDATE documentos_clientes SET ' . implode(', ', $assignments) . ' WHERE id = :id_document_client LIMIT 1',
            $data
        );
    }

    public function assignClientToDocument(int $documentOrder, int $clientId): bool
    {
        return $this->execute(
            'UPDATE documentos
             SET cliente = :client, id_cliente = :client_document
             WHERE orden = :document',
            [
                'client' => $clientId,
                'client_document' => $clientId,
                'document' => $documentOrder,
            ]
        );
    }
}
