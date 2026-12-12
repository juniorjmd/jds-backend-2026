<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;
use App\Core\Database\ConnectionFactory;
use App\Core\Database\TenantConnectionException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Routing\Router;
use App\Core\Tenancy\TenantRegistry;
use App\Core\Tenancy\TenantResolutionException;
use App\Core\Tenancy\TenantResolver;
use App\Bootstrap\Routes; 



try {
    $dotenv = Dotenv::createImmutable(dirname(__DIR__));
    $dotenv->safeLoad();
    $request = Request::fromGlobals();
    $tenantConfig = (new TenantResolver(TenantRegistry::fromEnvironment()))->resolve($request);

    $origin = $request->header('origin');
    if ($origin !== null) {
        header('Access-Control-Allow-Origin: ' . $origin);
    }

    if ($request->method() === 'OPTIONS') {
        $requestedMethod = strtoupper((string) $request->header('access-control-request-method'));
        if ($requestedMethod !== '' && !in_array($requestedMethod, ['GET', 'POST'], true)) {
            Response::fail('CORS_METHOD_NOT_ALLOWED', 'Método no autorizado', 403);
        }

        $allowedHeaders = ['accept', 'authorization', 'content-type', 'x-session-token'];
        $requestedHeaders = array_filter(array_map(
            static fn (string $header): string => strtolower(trim($header)),
            explode(',', (string) $request->header('access-control-request-headers'))
        ));
        if (array_diff($requestedHeaders, $allowedHeaders) !== []) {
            Response::fail('CORS_HEADER_NOT_ALLOWED', 'Cabecera no autorizada', 403);
        }

        Response::noContent();
        return;
    }

    $tenantContext = (new ConnectionFactory())->connect($tenantConfig);
    $router = new Router(Routes::map(), $tenantContext);
    $result = $router->dispatch($request);

    Response::ok($result);

} catch (TenantResolutionException $e) {
    Response::fail($e->errorCode, $e->getMessage(), $e->httpStatus);
} catch (TenantConnectionException $e) {
    error_log('Tenant database connection failed');
    Response::fail('TENANT_DATABASE_UNAVAILABLE', 'No fue posible acceder a la base de datos de la empresa', 503);
} catch (Throwable $e) {
    error_log('Unhandled backend exception (' . get_class($e) . ')');
    Response::fail(
        'INTERNAL_ERROR',
        'Error interno del servidor',
        500
    );
}