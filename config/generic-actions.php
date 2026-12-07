<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Tenancy\TenantContext;
use App\Modules\Auth\AuthContext;
use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\LegacyCrud\LegacyCrudController;
use App\Modules\LegacyCrud\LegacyCrudRepository;
use App\Modules\LegacyCrud\LegacyCrudService;

$buildController = static function (Request $request, TenantContext $tenantContext): LegacyCrudController {
    return new LegacyCrudController(
        new LegacyCrudService(
            $request,
            new LegacyCrudRepository($tenantContext),
            new AuthContext(new AuthRepository($tenantContext))
        )
    );
};

return [
    'DATABASE_GENERIC_CONTRUCT_SELECT' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->select();
    },
    'DATABASE_GENERIC_CONTRUCT_SELECT_BY_USER_LOGGED' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->selectByLoggedUser();
    },
    'e06c06e7e4ef58bdb0kieujfñ541b3017fdd35473' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->selectMany();
    },
    'DATABASE_GENERIC_CONTRUCT_INSERT' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->insert();
    },
    'DATABASE_GENERIC_CONTRUCT_UPDATE' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->update();
    },
    'DATABASE_GENERIC_CONTRUCT_DELETE' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->delete();
    },
    'DATABASE_GENERIC_CONTRUCT_PROCEDURE' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->procedure();
    },
    'DATABASE_GENERIC_CONTRUCT_INSERT_SELECT' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->insertSelect();
    },
    'INSERT_PERFIL_USUARIO' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->assignUserProfile();
    },
    'mnbvcxzxcxcxasdfewq15616' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->boxesByUser();
    },
    'qwer12356yhn7ujm8ik' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->assignBoxesToUser();
    },
    'BUSCAR_STOCK_LOCATION' => function (Request $request, TenantContext $tenantContext) use ($buildController) {
        return $buildController($request, $tenantContext)->searchStockLocations();
    },
];
