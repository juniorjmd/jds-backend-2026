<?php
declare(strict_types=1);

namespace App\Core\Routing;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Database\ConnectionFactory;
use App\Core\Tenancy\TenantContext;
use App\Modules\Admin\AdminController;
use App\Modules\Admin\Services\AdminService;
use App\Modules\Auth\AuthController;
use App\Modules\Auth\AuthContext;
use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Carwash\CarwashController;
use App\Modules\Carwash\Repositories\CarwashRepository;
use App\Modules\Carwash\Services\CarwashService;
use App\Modules\Documentos\DocumentosController;
use App\Modules\Documentos\Repositories\DocumentosRepository;
use App\Modules\Documentos\Services\DocumentosService;
use App\Modules\DatosIniciales\DatosInicialesController;
use App\Modules\DatosIniciales\Repositories\DatosInicialesRepository;
use App\Modules\DatosIniciales\Services\DatosInicialesService;
use App\Modules\Inventario\InventarioController;
use App\Modules\Inventario\Repositories\InventarioRepository;
use App\Modules\Inventario\Services\InventarioService;
use App\Modules\Personas\PersonasController;
use App\Modules\Personas\Repositories\PersonasRepository;
use App\Modules\Personas\Services\PersonasService;
use App\Modules\Ventas\VentasController;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;
use App\Modules\Vehiculos\VehiculosController;
use App\Modules\Vehiculos\Repositories\VehiculosRepository;
use App\Modules\Vehiculos\Services\VehiculosService;

final class Router
{
    private AuthRepository $authRepository;
    private AuthContext $authContext;

    public function __construct(
        private array $actionMap,
        private TenantContext $tenantContext
    ) {
        $this->authRepository = new AuthRepository($tenantContext);
        $this->authContext = new AuthContext($this->authRepository);
    }

    public function dispatch(Request $request): mixed
    {
        $path = parse_url(
            (string) $request->serverValue('REQUEST_URI', $_SERVER['REQUEST_URI'] ?? ''),
            PHP_URL_PATH
        );

        if (!$path) {
            Response::fail('INVALID_ROUTE', 'Ruta inválida', 404);
        }

        $path = '/' . trim(strtolower($path), '/');
        if ($path === '') {
            $path = '/';
        }
        $this->authorizeRequest($request, $path);
        $segments = explode('/', trim($path, '/'));
        $apiIndex = array_search('api', $segments, true);
        if ($apiIndex === false) {
            return $this->dispatchLegacyAction($request);
        }

        $segments = array_slice($segments, $apiIndex);

        if (count($segments) > 3) {
            Response::fail(
                'INVALID_ROUTE',
                'Demasiados segmentos en la ruta',
                400
            );
        }

        $module = $segments[1] ?? null;
        $method = $segments[2] ?? null;

        /*
        |--------------------------------------------------------------------------
        | Endpoint Router
        |--------------------------------------------------------------------------
        */

        if ($module && $method) {

            $controllerClass = $this->resolveControllerClass($module);

            if (!class_exists($controllerClass)) {
                Response::fail(
                    'MODULE_NOT_FOUND',
                    "Módulo {$module} no existe",
                    404
                );
            }

            $controller = $this->createController($controllerClass, $request, $method);

            if (!method_exists($controller, $method)) {
                Response::fail(
                    'METHOD_NOT_FOUND',
                    "Método {$method} no existe",
                    404
                );
            }

            return $controller->$method($request);
        }

        /*
        |--------------------------------------------------------------------------
        | Module root (ej: /api/health)
        |--------------------------------------------------------------------------
        */

        if ($module && !$method) {

            $controllerClass = $this->resolveControllerClass($module);

            if (class_exists($controllerClass)) {

                $controller = $this->createController($controllerClass, $request);

                if (method_exists($controller, 'index')) {
                    return $controller->index($request);
                }
            }
        }

        // Si llega aquí, ir a legacy action router
        return $this->dispatchLegacyAction($request);
    }

    private function authorizeRequest(Request $request, string $path): void
    {
        $action = $request->action();
        $isLogin = $request->method() === 'POST'
            && $path === '/api/login'
            && $action === 'ef2e1d89937fba9f888516293ab1e19e7ed789a5';

        if ($isLogin && !$this->authContext->hasCredential($request)) {
            return;
        }

        $isPrincipalBranchBranding = $request->method() === 'POST'
            && $path === '/api/datosiniciales'
            && $action === 'GET_SUCURSAL_PRINCIPAL_DATA';

        if ($isPrincipalBranchBranding && !$this->authContext->hasCredential($request)) {
            return;
        }

        $context = $this->authContext->authenticateSession($request);
        if (($context['success'] ?? false) === false) {
            Response::fail(
                $context['code'] ?? 'AUTHENTICATION_REQUIRED',
                $context['message'] ?? 'Debe enviar una credencial de sesión válida',
                $context['status'] ?? 401
            );
        }

        $isPasswordRecovery = $action === 'RESETEAR_USUARIO_PASS'
            || $path === '/api/auth/resetpassword';
        if ($isPasswordRecovery) {
            Response::fail(
                'PASSWORD_RECOVERY_UNAVAILABLE',
                'La recuperación de contraseña requiere un flujo de un solo uso aprobado',
                403
            );
        }
    }

    private function dispatchLegacyAction(Request $request): mixed
    {
        $action = $request->action();

        if (!$action) {
            Response::fail(
                'MISSING_ACTION',
                'No se envió action',
                400
            );
        }

        $handler = $this->actionMap[$action] ?? null;

        if (!$handler) {
            Response::fail(
                'ACTION_NOT_FOUND',
                "Acción no registrada: {$action}",
                404
            );
        }

        if (is_array($handler)) {
            return $this->instantiateAndCall($handler, $request);
        }

        return $handler($request, $this->tenantContext);
    }

    private function instantiateAndCall(array $handler, Request $request): mixed
    {
        [$class, $method] = $handler;

        $instance = match ($class) {
            AuthController::class => $this->createAuthController(),
            AdminController::class => $this->createAdminController($request),
            CarwashController::class => $this->createCarwashController($request),
            InventarioController::class => $this->createInventarioController($request),
            DocumentosController::class => $this->createDocumentosController($request, $method),
            VentasController::class => $this->createVentasController($request, $method),
            PersonasController::class => $this->createPersonasController($request),
            DatosInicialesController::class => $this->createDatosInicialesController($request),
            VehiculosController::class => $this->createVehiculosController($request),
            default => throw new \Exception("No factory for {$class}"),
        };

        return $instance instanceof AuthController
            ? $instance->$method($request)
            : $instance->$method();
    }

    private function createAuthController(): AuthController
    {
        $service = new AuthService($this->authRepository, $this->authContext, $this->tenantContext);

        return new AuthController($service);
    }

    private function createAdminController(Request $request): AdminController
    {
        $service = new AdminService($request, $this->authContext);
        return new AdminController($request, $service);
    }

    private function createCarwashController(Request $request): CarwashController
    {
        $service = new CarwashService($request, $this->authContext, new CarwashRepository($this->tenantContext));
        return new CarwashController($request, $service);
    }

    private function createInventarioController(Request $request): InventarioController
    {
        $service = new InventarioService($request, $this->authContext, new InventarioRepository($this->tenantContext));
        return new InventarioController($request, $service);
    }

    private function createController(string $controllerClass, Request $request, string $method = ''): object
    {
        return match ($controllerClass) {
            AuthController::class => $this->createAuthController(),
            AdminController::class => $this->createAdminController($request),
            CarwashController::class => $this->createCarwashController($request),
            InventarioController::class => $this->createInventarioController($request),
            DocumentosController::class => $this->createDocumentosController($request, $method),
            VentasController::class => $this->createVentasController($request, $method),
            PersonasController::class => $this->createPersonasController($request),
            DatosInicialesController::class => $this->createDatosInicialesController($request),
            VehiculosController::class => $this->createVehiculosController($request),
            default => throw new \RuntimeException('No tenant-aware factory is registered for this module'),
        };
    }

    private function createDocumentosController(Request $request, string $method): DocumentosController
    {
        $method = strtolower($method);
        $purchase = $method === 'createnotadebitodocument';
        if ($method === 'closeinvoicedocument' && $this->tenantContext->tenant()->purchaseUsername() !== null) {
            $documentOrder = (int) $request->input('_documento', 0);
            $purchase = (new DocumentosRepository($this->tenantContext))->isPurchaseDraftDocument($documentOrder);
        }
        [$context, $auth] = $this->purchaseContext($purchase, $request);
        $service = new DocumentosService($request, $auth, new DocumentosRepository($context));

        return new DocumentosController($request, $service);
    }

    private function createVentasController(Request $request, string $method): VentasController
    {
        [$context, $auth] = $this->purchaseContext(in_array(strtolower($method), [
            'assignpurchasecreditpayments', 'updatepurchasecreditpayments',
        ], true), $request);
        $service = new VentasService($request, $auth, new VentasRepository($context));

        return new VentasController($request, $service);
    }

    private function purchaseContext(bool $purchase, Request $request): array
    {
        $tenant = $this->tenantContext->tenant();
        if (!$purchase || $tenant->purchaseUsername() === null) {
            return [$this->tenantContext, $this->authContext];
        }
        $identity = $this->authContext->authenticateSession($request);
        if (($identity['success'] ?? false) !== true || empty($identity['token'])) {
            throw new \RuntimeException('Falta una sesión vigente para compras', 401);
        }
        $context = (new ConnectionFactory())->connect($tenant, purchase: true);
        $context->connection()->prepare('SET @jds_purchase_session_token = ?')->execute([$identity['token']]);
        return [$context, $this->authContext->withWarehouseRepository(new AuthRepository($context))];
    }

    private function createPersonasController(Request $request): PersonasController
    {
        $service = new PersonasService(
            $request,
            $this->authContext,
            new PersonasRepository($this->tenantContext)
        );

        return new PersonasController($request, $service);
    }

    private function createDatosInicialesController(Request $request): DatosInicialesController
    {
        $service = new DatosInicialesService(new DatosInicialesRepository($this->tenantContext));

        return new DatosInicialesController($request, $service, $this->authContext);
    }

    private function createVehiculosController(Request $request): VehiculosController
    {
        $service = new VehiculosService(
            $request,
            $this->authContext,
            new VehiculosRepository($this->tenantContext)
        );

        return new VehiculosController($request, $service);
    }

    private function resolveControllerClass(string $module): string
    {
        return match (strtolower($module)) {
            'admin' => AdminController::class,
            'carwash' => CarwashController::class,
            'inventario' => InventarioController::class,
            'documentos' => DocumentosController::class,
            'ventas' => VentasController::class,
            'personas' => PersonasController::class,
            'datosiniciales', 'datos-iniciales' => DatosInicialesController::class,
            'vehiculos' => VehiculosController::class,
            default => "App\\Modules\\" . ucfirst($module) . "\\" . ucfirst($module) . "Controller",
        };
    }
}
