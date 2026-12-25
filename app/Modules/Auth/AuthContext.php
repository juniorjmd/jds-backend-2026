<?php
declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Http\Request;
use App\Modules\Auth\Repositories\AuthRepository;

final class AuthContext
{
    private ?array $authenticatedContext = null;
    private ?AuthRepository $warehouseRepository = null;

    public function __construct(
        private AuthRepository $repository
    ) {}

    public function hasCredential(Request $request): bool
    {
        return $this->resolveToken($request)['present'];
    }

    public function authenticateSession(Request $request): array
    {
        $credential = $this->resolveToken($request);
        $token = $credential['token'];

        if ($token === null) {
            if ($credential['present']) {
                return $this->fail(
                    'INVALID_SESSION_CREDENTIAL',
                    'La credencial de sesión está vacía, malformada o es contradictoria',
                    401
                );
            }

            return $this->fail(
                'AUTHENTICATION_REQUIRED',
                'Debe enviar una credencial de sesión válida',
                401
            );
        }

        if ($this->authenticatedContext !== null) {
            if (!hash_equals($this->authenticatedContext['token'], $token)) {
                return $this->fail(
                    'AUTHENTICATION_CONTEXT_MISMATCH',
                    'La credencial de sesión no coincide con el contexto autenticado',
                    401
                );
            }

            if ($this->warehouseRepository === null) {
                return $this->authenticatedContext;
            }
            // Operations with a dedicated connection must recheck the session
            // before accessing a receipt or sending the operator to the trigger.
            $this->authenticatedContext = null;
        }

        $session = $this->repository->findSessionByToken($token);
        if ($session === null) {
            return $this->fail(
                'TOKEN_NOT_FOUND',
                'La llave de sesión no es válida',
                401
            );
        }

        if (($session['estado'] ?? null) !== 'A') {
            return $this->fail(
                'SESSION_EXPIRED',
                'La sesión ha expirado',
                401
            );
        }

        $userId = (int) ($session['usuario'] ?? 0);
        if ($userId <= 0) {
            return $this->fail(
                'SESSION_USER_NOT_FOUND',
                'La sesión no tiene un usuario válido asociado',
                401
            );
        }

        $user = $this->repository->findUserById($userId);
        if ($user === null) {
            return $this->fail(
                'USER_NOT_FOUND',
                'La sesión no tiene un usuario válido asociado',
                401
            );
        }

        $this->authenticatedContext = [
            'success' => true,
            'status' => 200,
            'token' => $token,
            'session' => $session,
            'user' => $user,
        ];

        return $this->authenticatedContext;
    }

    public function isAuthenticated(): bool
    {
        return $this->authenticatedContext !== null;
    }

    public function resolve(
        Request $request,
        bool $useRequestInvoker = true,
        ?string $requiredResource = null
    ): array
    {
        $authenticatedContext = $this->authenticateSession($request);
        if (($authenticatedContext['success'] ?? false) === false) {
            return $authenticatedContext;
        }

        $token = $authenticatedContext['token'];
        $session = $authenticatedContext['session'];
        $user = $authenticatedContext['user'];

        $invoker = $useRequestInvoker
            ? trim((string) $request->input('invoker', ''))
            : '';
        $permissionRows = $this->repository->getPerfilRecursos(
            (int) ($user['id_perfil'] ?? 0),
            $invoker !== '' ? $invoker : null
        );

        if ($permissionRows === []) {
            return $this->fail(
                'USER_WITHOUT_PERMISSIONS',
                'Usuario sin permisos asignados',
                403
            );
        }

        if ($requiredResource !== null && !$this->hasResourcePermission($permissionRows, $requiredResource)) {
            return $this->fail(
                'RESOURCE_PERMISSION_REQUIRED',
                'El usuario no tiene permisos para este recurso',
                403
            );
        }

        $compactUser = [
            'id' => $user['ID'] ?? null,
            'nombre' => $user['nombreCompleto'] ?? null,
            'descripcion' => $user['descripcion'] ?? null,
            'img' => $user['img'] ?? null,
            'id_perfil' => $user['id_perfil'] ?? null,
            'nombre_perfil' => $user['Perf_Nombre'] ?? null,
            'change_pass' => $user['change_pass'] ?? null,
            'key_registro' => $token,
            'permisos' => $this->buildPermissionTree($permissionRows, 0),
        ];

        $fullUser = $user;
        $fullUser['key_registro'] = $token;
        $fullUser['permisos'] = $compactUser['permisos'];

        return [
            'success' => true,
            'status' => 200,
            'token' => $token,
            'session' => $session,
            'compact_user' => $compactUser,
            'full_user' => $fullUser,
        ];
    }

    public function withWarehouseRepository(AuthRepository $repository): self
    {
        $context = clone $this;
        $context->warehouseRepository = $repository;
        return $context;
    }

    public function getUserWarehouseScopes(int $userId, bool $lock = false): array
    {
        return ($this->warehouseRepository ?? $this->repository)->getUserWarehouseScopes($userId, $lock);
    }

    public function getUserSalesWarehouseScopes(int $userId, bool $lock = false): array
    {
        return ($this->warehouseRepository ?? $this->repository)->getUserSalesWarehouseScopes($userId, $lock);
    }

    private function hasResourcePermission(array $permissionRows, string $resource): bool
    {
        $resource = strtolower(trim($resource, " \t\n\r\0\x0B/"));
        if ($resource === '') {
            return false;
        }

        foreach ($permissionRows as $row) {
            $name = strtolower((string) ($row['nombre_recurso'] ?? ''));
            $displayName = strtolower((string) ($row['display_nombre'] ?? ''));
            $paths = array_map(
                static fn (string $path): string => strtolower(trim($path, " \t\n\r\0\x0B/")),
                explode(',', (string) ($row['arrayDir'] ?? ''))
            );
            if ($name === $resource
                || $displayName === $resource
                || in_array($resource, $paths, true)) {
                return true;
            }
        }

        return false;
    }

    private function resolveToken(Request $request): array
    {
        $candidates = [];
        $present = false;

        foreach (['key_registro', '_key_registro', '_llaveSession', '__llaveSession'] as $key) {
            foreach ([$request->body(), $request->query()] as $source) {
                if (!array_key_exists($key, $source)) {
                    continue;
                }

                $present = true;
                $candidate = $source[$key];
                if (!is_string($candidate) && !is_int($candidate)) {
                    return ['present' => true, 'token' => null];
                }

                $value = trim((string) $candidate);
                if ($value === '') {
                    return ['present' => true, 'token' => null];
                }

                $candidates[] = $value;
            }
        }

        foreach ($request->headerValues('x-session-token') as $headerValue) {
            $present = true;
            foreach (explode(',', $headerValue) as $candidate) {
                $value = trim($candidate);
                if ($value === '') {
                    return ['present' => true, 'token' => null];
                }

                $candidates[] = $value;
            }
        }

        foreach ($request->headerValues('authorization') as $headerValue) {
            $present = true;
            foreach (explode(',', $headerValue) as $authorization) {
                if (preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $matches) !== 1) {
                    return ['present' => true, 'token' => null];
                }

                $candidates[] = $matches[1];
            }
        }

        if (!$present || $candidates === []) {
            return ['present' => $present, 'token' => null];
        }

        $token = $candidates[0];
        foreach (array_slice($candidates, 1) as $candidate) {
            if (!hash_equals($token, $candidate)) {
                return ['present' => true, 'token' => null];
            }
        }

        return ['present' => true, 'token' => $token];
    }

    private function buildPermissionTree(array $permissionRows, int $parentId): array
    {
        $children = [];

        foreach ($permissionRows as $row) {
            if ((int) ($row['padreId'] ?? 0) !== $parentId) {
                continue;
            }

            $resourceId = (int) ($row['idRecurso'] ?? 0);

            $children[] = [
                'id' => $row['idRecurso'] ?? null,
                'nombre_recurso' => $row['nombre_recurso'] ?? null,
                'display_nombre' => $row['display_nombre'] ?? null,
                'img' => $row['img'] ?? null,
                'idtipo' => $row['idtipo'] ?? null,
                'tipo' => $row['tipo'] ?? null,
                'estado' => $row['estado'] ?? null,
                'recursosHijos' => $this->buildPermissionTree($permissionRows, $resourceId),
                'direccion' => $this->splitArrayDir($row['arrayDir'] ?? null),
            ];
        }

        return array_values($children);
    }

    private function splitArrayDir(mixed $value): array
    {
        $stringValue = trim((string) $value);

        if ($stringValue === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $stringValue))));
    }

    private function fail(string $code, string $message, int $status): array
    {
        return [
            'success' => false,
            'code' => $code,
            'message' => $message,
            'status' => $status,
        ];
    }
}
