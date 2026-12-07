<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Http\Request;
use App\Core\Routing\Router;
use App\Core\Tenancy\TenantConfig;
use App\Core\Tenancy\TenantContext;
use App\Modules\Auth\AuthContext;
use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\DatosIniciales\Repositories\DatosInicialesRepository;
use App\Modules\DatosIniciales\Services\DatosInicialesService;

function authenticationBoundaryContext(
    PDO $connection,
    string $tenantId = 'empresa-funcional',
    string $databaseName = 'jds_carwash_test'
): TenantContext
{
    $tenant = new TenantConfig(
        $tenantId,
        true,
        [$tenantId === 'empresa-ux' ? 'jds-carwash-ux.test' : 'jds-carwash.test'],
        [$tenantId === 'empresa-ux' ? 'http://jds-carwash-ux.test' : 'http://jds-carwash.test'],
        '127.0.0.1',
        3307,
        $databaseName,
        'test_user',
        'test_password'
    );

    return new TenantContext($tenant, $connection);
}

function authenticationBoundaryCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function runAuthenticationBoundaryProbe(string $probe): never
{
    register_shutdown_function(static function (): void {
        echo "\nAUTH_HTTP_STATUS=" . http_response_code();
    });

    $connection = new PDO('sqlite::memory:');
    if (in_array(
        $probe,
        [
            'invalid-branding-token',
            'invalid-branding-bearer',
            'malformed-branding-bearer',
            'conflicting-branding-credentials',
            'login-invalid-credential',
            'password-recovery',
            'password-recovery-path',
            'password-recovery-path-get',
        ],
        true
    )) {
        $connection->exec('CREATE TABLE vw_session (`key` TEXT, estado TEXT, usuario INTEGER)');
        $connection->exec('CREATE TABLE vw_usuario_response_ok (ID INTEGER)');
    }
    if (in_array(
        $probe,
        ['password-recovery', 'password-recovery-path', 'password-recovery-path-get'],
        true
    )) {
        $connection->exec(
            "INSERT INTO vw_session (`key`, estado, usuario) VALUES ('valid-session', 'A', 7)"
        );
        $connection->exec('INSERT INTO vw_usuario_response_ok (ID) VALUES (7)');
    }

    $actionMap = [
        'PROTECTED_ACTION' => static fn (): array => ['called' => true],
        'GET_SUCURSAL_PRINCIPAL_DATA' => static fn (): array => ['called' => true],
    ];
    $router = new Router($actionMap, authenticationBoundaryContext($connection));
    $request = match ($probe) {
        'protected-route' => new Request(
            'POST',
            [],
            ['action' => 'PROTECTED_ACTION'],
            [],
            ['REQUEST_URI' => '/api/action/']
        ),
        'invalid-branding-token' => new Request(
            'POST',
            [],
            [
                'action' => 'GET_SUCURSAL_PRINCIPAL_DATA',
                '_llaveSession' => 'invalid-token',
            ],
            [],
            ['REQUEST_URI' => '/api/datosiniciales/']
        ),
        'invalid-branding-bearer' => new Request(
            'POST',
            ['authorization' => 'Bearer invalid-token'],
            ['action' => 'GET_SUCURSAL_PRINCIPAL_DATA'],
            [],
            ['REQUEST_URI' => '/api/datosiniciales/']
        ),
        'malformed-branding-bearer' => new Request(
            'POST',
            ['authorization' => 'Basic invalid-token'],
            ['action' => 'GET_SUCURSAL_PRINCIPAL_DATA'],
            [],
            ['REQUEST_URI' => '/api/datosiniciales/']
        ),
        'conflicting-branding-credentials' => new Request(
            'POST',
            [
                'authorization' => 'Bearer bearer-token',
                'x-session-token' => 'legacy-token',
            ],
            ['action' => 'GET_SUCURSAL_PRINCIPAL_DATA'],
            [],
            ['REQUEST_URI' => '/api/datosiniciales/']
        ),
        'login-invalid-credential' => new Request(
            'POST',
            ['authorization' => 'Bearer invalid-token'],
            ['action' => 'ef2e1d89937fba9f888516293ab1e19e7ed789a5'],
            [],
            ['REQUEST_URI' => '/api/login/']
        ),
        'empty-credential-with-bearer' => new Request(
            'POST',
            ['authorization' => 'Bearer valid-session'],
            [
                'action' => 'GET_SUCURSAL_PRINCIPAL_DATA',
                '_llaveSession' => '',
            ],
            [],
            ['REQUEST_URI' => '/api/datosiniciales/']
        ),
        'password-recovery' => new Request(
            'POST',
            [],
            [
                'action' => 'RESETEAR_USUARIO_PASS',
                '_llaveSession' => 'valid-session',
            ],
            [],
            ['REQUEST_URI' => '/api/login/']
        ),
        'password-recovery-anonymous' => new Request(
            'POST',
            [],
            ['action' => 'RESETEAR_USUARIO_PASS'],
            [],
            ['REQUEST_URI' => '/api/login/']
        ),
        'password-recovery-path' => new Request(
            'POST',
            [],
            ['_llaveSession' => 'valid-session'],
            [],
            ['REQUEST_URI' => '/api/auth/resetpassword/']
        ),
        'password-recovery-path-get' => new Request(
            'GET',
            [],
            ['_llaveSession' => 'valid-session'],
            [],
            ['REQUEST_URI' => '/api/auth/resetpassword/']
        ),
        'login-wrong-path' => new Request(
            'POST',
            [],
            ['action' => 'ef2e1d89937fba9f888516293ab1e19e7ed789a5'],
            [],
            ['REQUEST_URI' => '/api/action/']
        ),
        'login-wrong-method' => new Request(
            'GET',
            [],
            ['action' => 'ef2e1d89937fba9f888516293ab1e19e7ed789a5'],
            [],
            ['REQUEST_URI' => '/api/login/']
        ),
        default => throw new InvalidArgumentException('Unknown authentication probe'),
    };

    $router->dispatch($request);
    throw new RuntimeException('The expected authentication rejection did not occur');
}

if (($argv[1] ?? '') === '--probe') {
    runAuthenticationBoundaryProbe((string) ($argv[2] ?? ''));
}

$actionMap = [
    'ef2e1d89937fba9f888516293ab1e19e7ed789a5' => static fn (): array => ['route' => 'login'],
    'GET_SUCURSAL_PRINCIPAL_DATA' => static fn (): array => ['route' => 'branding'],
];
$context = authenticationBoundaryContext(new PDO('sqlite::memory:'));
$router = new Router($actionMap, $context);

$loginResponse = $router->dispatch(new Request(
    'POST',
    [],
    ['action' => 'ef2e1d89937fba9f888516293ab1e19e7ed789a5'],
    [],
    ['REQUEST_URI' => '/api/login/']
));
authenticationBoundaryCheck(($loginResponse['route'] ?? null) === 'login', 'The approved login route must remain public');

$brandingResponse = $router->dispatch(new Request(
    'POST',
    [],
    ['action' => 'GET_SUCURSAL_PRINCIPAL_DATA'],
    [],
    ['REQUEST_URI' => '/api/datosiniciales/']
));
authenticationBoundaryCheck(($brandingResponse['route'] ?? null) === 'branding', 'Anonymous branding must remain public');

$brandingRepository = new class extends DatosInicialesRepository {
    public function findPrincipalBranchBrandingByDescription(string $description): array
    {
        return [['nombre_suc' => 'Principal', 'logo' => 'logo.png']];
    }

    public function findPrincipalBranchByDescription(string $description): array
    {
        return [['nombre_suc' => 'Principal', 'logo' => 'logo.png', 'nit' => 'sensitive']];
    }
};
$datosIniciales = new DatosInicialesService($brandingRepository);
$anonymousBranchData = $datosIniciales->getPrincipalBranchData(false);
$authenticatedBranchData = $datosIniciales->getPrincipalBranchData(true);
authenticationBoundaryCheck(
    array_keys($anonymousBranchData['branches'][0]) === ['nombre_suc', 'logo'],
    'Anonymous branch data must only contain approved branding fields'
);
authenticationBoundaryCheck(
    isset($authenticatedBranchData['branches'][0]['nit']),
    'Authenticated branch data must preserve the existing full response'
);

$functionalDatabase = new PDO('sqlite::memory:');
$functionalDatabase->exec('CREATE TABLE vw_session (`key` TEXT, estado TEXT, usuario INTEGER)');
$functionalDatabase->exec('CREATE TABLE vw_usuario_response_ok (ID INTEGER)');
$sessionInsert = $functionalDatabase->prepare(
    'INSERT INTO vw_session (`key`, estado, usuario) VALUES (:token, :state, :user_id)'
);
$sessionInsert->execute(['token' => 'functional-session', 'state' => 'A', 'user_id' => 7]);
$userInsert = $functionalDatabase->prepare('INSERT INTO vw_usuario_response_ok (ID) VALUES (:user_id)');
$userInsert->execute(['user_id' => 7]);

$authContext = new AuthContext(new AuthRepository(authenticationBoundaryContext($functionalDatabase)));
$validSession = $authContext->authenticateSession(new Request(
    'POST',
    [],
    ['_llaveSession' => 'functional-session'],
    [],
    []
));
authenticationBoundaryCheck(($validSession['success'] ?? false) === true, 'An active tenant session must authenticate');
authenticationBoundaryCheck($authContext->isAuthenticated(), 'The validated request context must be retained');
$tokenMismatch = $authContext->authenticateSession(new Request(
    'POST',
    [],
    ['_llaveSession' => 'another-session'],
    [],
    []
));
authenticationBoundaryCheck(
    ($tokenMismatch['code'] ?? null) === 'AUTHENTICATION_CONTEXT_MISMATCH',
    'A request must not switch its authenticated token'
);
$duplicateCredentials = $authContext->authenticateSession(new Request(
    'POST',
    [
        'authorization' => 'Bearer functional-session, Bearer functional-session',
        'x-session-token' => 'functional-session, functional-session',
    ],
    [],
    [],
    []
));
authenticationBoundaryCheck(
    ($duplicateCredentials['success'] ?? false) === true,
    'Identical Authorization and legacy session credentials must remain compatible'
);
$conflictingCredentials = $authContext->authenticateSession(new Request(
    'POST',
    [
        'authorization' => 'Bearer functional-session',
        'x-session-token' => 'different-session',
    ],
    [],
    [],
    []
));
authenticationBoundaryCheck(
    ($conflictingCredentials['code'] ?? null) === 'INVALID_SESSION_CREDENTIAL',
    'Conflicting session credentials must be rejected before session lookup'
);
$emptyCredentialWithValidBearer = $authContext->authenticateSession(new Request(
    'POST',
    ['authorization' => 'Bearer functional-session'],
    ['_llaveSession' => ''],
    [],
    []
));
authenticationBoundaryCheck(
    ($emptyCredentialWithValidBearer['code'] ?? null) === 'INVALID_SESSION_CREDENTIAL',
    'An empty recognized credential must not fall through to a valid Bearer credential'
);
$redirectAuthorization = new AuthContext(new AuthRepository(
    authenticationBoundaryContext($functionalDatabase)
));
$redirectSession = $redirectAuthorization->authenticateSession(new Request(
    'POST',
    [],
    [],
    [],
    ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer functional-session']
));
authenticationBoundaryCheck(
    ($redirectSession['success'] ?? false) === true,
    'Authorization forwarded through REDIRECT_HTTP_AUTHORIZATION must be recognized'
);

$uxDatabase = new PDO('sqlite::memory:');
$uxDatabase->exec('CREATE TABLE vw_session (`key` TEXT, estado TEXT, usuario INTEGER)');
$uxDatabase->exec('CREATE TABLE vw_usuario_response_ok (ID INTEGER)');
$crossTenantContext = new AuthContext(new AuthRepository(
    authenticationBoundaryContext($uxDatabase, 'empresa-ux', 'jds_carwash_ux')
));
$crossTenantSession = $crossTenantContext->authenticateSession(new Request(
    'POST',
    [],
    ['_llaveSession' => 'functional-session'],
    [],
    []
));
authenticationBoundaryCheck(
    ($crossTenantSession['status'] ?? null) === 401,
    'A tenant must reject a session that only exists in another tenant database'
);

foreach ([
    'protected-route' => 'AUTHENTICATION_REQUIRED',
    'invalid-branding-token' => 'TOKEN_NOT_FOUND',
    'invalid-branding-bearer' => 'TOKEN_NOT_FOUND',
    'malformed-branding-bearer' => 'INVALID_SESSION_CREDENTIAL',
    'conflicting-branding-credentials' => 'INVALID_SESSION_CREDENTIAL',
    'login-invalid-credential' => 'TOKEN_NOT_FOUND',
    'empty-credential-with-bearer' => 'INVALID_SESSION_CREDENTIAL',
    'password-recovery' => 'PASSWORD_RECOVERY_UNAVAILABLE',
    'password-recovery-anonymous' => 'AUTHENTICATION_REQUIRED',
    'password-recovery-path' => 'PASSWORD_RECOVERY_UNAVAILABLE',
    'password-recovery-path-get' => 'PASSWORD_RECOVERY_UNAVAILABLE',
    'login-wrong-path' => 'AUTHENTICATION_REQUIRED',
    'login-wrong-method' => 'AUTHENTICATION_REQUIRED',
] as $probe => $expectedError) {
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--probe', $probe],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch an authentication boundary probe');
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $errorOutput = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    authenticationBoundaryCheck($exitCode === 0, 'Authentication probe failed: ' . $errorOutput);
    authenticationBoundaryCheck(
        str_contains((string) $output, '"code":"' . $expectedError . '"')
            && str_contains((string) $output, 'AUTH_HTTP_STATUS=' . (
                $expectedError === 'PASSWORD_RECOVERY_UNAVAILABLE' ? '403' : '401'
            )),
        'Unexpected HTTP status or authentication result for ' . $probe . ': ' . $output
    );
}

echo "PASS: public route allowlist and default-deny authentication boundary.\n";
