<?php

use App\Http\Controllers\Api\V1\AdminPermEngineController;
use App\Http\Controllers\Api\V1\ApprovalFlowEngineController;
use App\Http\Controllers\Api\V1\ApprovalRuntimeEngineController;
use App\Http\Controllers\Api\V1\AuthEngineController;
use App\Http\Controllers\Api\V1\CompanyCertEngineController;
use App\Http\Controllers\Api\V1\CompanysEngineController;
use App\Http\Controllers\Api\V1\CompanySubscriptionEngineController;
use App\Http\Controllers\Api\V1\DashboardRuntimeQueryController;
use App\Http\Controllers\Api\V1\DataFactoryEngineController;
use App\Http\Controllers\Api\V1\DemoOrderController;
use App\Http\Controllers\Api\V1\FormsEngineController;
use App\Http\Controllers\Api\V1\IndustryEngineController;
use App\Http\Controllers\Api\V1\MemberMenuGrantEngineController;
use App\Http\Controllers\Api\V1\MetadataController;
use App\Http\Controllers\Api\V1\OrchestrationProxyController;
use App\Http\Controllers\Api\V1\OrdersEngineController;
use App\Http\Controllers\Api\V1\OrgEngineController;
use App\Http\Controllers\Api\V1\OssEngineController;
use App\Http\Controllers\Api\V1\PlansEngineController;
use App\Http\Controllers\Api\V1\PlatformContractsEngineController;
use App\Http\Controllers\Api\V1\PlatformController;
use App\Http\Controllers\Api\V1\PlatformCustomerFollowUpEngineController;
use App\Http\Controllers\Api\V1\PlatformCustomersEngineController;
use App\Http\Controllers\Api\V1\PlatformMenuInternalController;
use App\Http\Controllers\Api\V1\PrintEngineController;
use App\Http\Controllers\Api\V1\RolesEngineController;
use App\Http\Controllers\Api\V1\RulesEngineController;
use App\Http\Controllers\Api\V1\SystemAppsEngineController;
use App\Http\Controllers\Api\V1\SystemColumnsEngineController;
use App\Http\Controllers\Api\V1\TenantDbTestController;
use App\Http\Controllers\Api\V1\UserAvatarController;
use App\Http\Controllers\Api\V1\UsersEngineController;
use App\Http\Controllers\Api\V1\WeixinEngineController;
use App\Http\Controllers\Api\V1\WorkflowEngineController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 公开：健康检查、登录前认证
    Route::get('/platform/health', [PlatformController::class, 'health']);
    // Public WeChat OA server callback (no Bearer)
    Route::match(['get', 'post'], '/weixin/callback', [WeixinEngineController::class, 'callback']);
    // Public OA member-bind confirm (auth = short-lived OAuth state ticket)
    Route::post('/weixin/member-bind/confirm', [WeixinEngineController::class, 'memberBindConfirm']);
    // Public domain-verify file (WeChat crawler fetches it as plain text)
    Route::get('/weixin/domain-verify/file/{filename}', [WeixinEngineController::class, 'domainVerifyFile'])
        ->where('filename', 'MP_verify_[A-Za-z0-9]+\.txt');
    // 内部：平台菜单模板（供 company-service provision / sync-enable 拉取）
    Route::get('/internal/platform-menu-templates', [PlatformMenuInternalController::class, 'index']);
    Route::post('/auth/register', [AuthEngineController::class, 'register']);
    Route::post('/auth/sms/send', [AuthEngineController::class, 'sendSms']);
    Route::post('/auth/reset-password', [AuthEngineController::class, 'resetPassword']);
    Route::post('/auth/prelogin-session', [AuthEngineController::class, 'preloginSession']);
    Route::post('/auth/companies', [AuthEngineController::class, 'companies']);
    Route::post('/auth/login', [AuthEngineController::class, 'login']);
    Route::post('/auth/wechat/authorize-url', [AuthEngineController::class, 'wechatAuthorizeUrl']);
    Route::post('/auth/wechat/openid', [AuthEngineController::class, 'wechatOpenid']);
    Route::post('/auth/wechat/companies', [AuthEngineController::class, 'wechatLoginCompanies']);
    Route::post('/auth/wechat/login', [AuthEngineController::class, 'wechatLogin']);
    Route::post('/auth/wechat/oa-login', [AuthEngineController::class, 'wechatOaLogin']);
    Route::post('/auth/wechat/oa-bindlogin', [AuthEngineController::class, 'wechatOaBindLogin']);

    // Cron-server callback: no user Bearer; X-Cron-Secret checked in controller.
    Route::get('/data-factory/flows/{flowId}/scheduled-run', [DataFactoryEngineController::class, 'scheduledRun'])
        ->whereNumber('flowId');

    // IAM：允许 prelogin-session（company_id=null）的 Bearer，用于建企前会话
    Route::middleware(['users.service.token.auth:optional_company'])->group(function () {
        Route::get('/auth/me', [AuthEngineController::class, 'me']);
        Route::post('/auth/logout', [AuthEngineController::class, 'logout']);
        Route::post('/auth/change-password', [AuthEngineController::class, 'changePassword']);
        Route::post('/auth/create-enterprise', [AuthEngineController::class, 'createEnterprise']);
        Route::post('/auth/wechat/bind', [AuthEngineController::class, 'wechatBind']);
        Route::post('/auth/wechat/unbind', [AuthEngineController::class, 'wechatUnbind']);
        Route::post('/auth/wechat/member-bind-ticket', [AuthEngineController::class, 'wechatMemberBindTicket']);
        Route::post('/auth/wechat/member-bind-confirm', [AuthEngineController::class, 'wechatMemberBindConfirm']);
        Route::get('/auth/wechat/bind/status', [AuthEngineController::class, 'wechatBindStatus']);
    });

    // 外部系统认证：在 ExternalAuthService 内校验 Bearer，避免公共中间件把无效 Token 透传成 500。
    Route::post('/external-auth/context', [AuthEngineController::class, 'externalAuthContext']);

    // 控制面（平台主数据）：Bearer → users-service /auth/me，须已绑定公司
    Route::middleware(['users.service.token.auth', 'subscription.write.guard'])->group(function () {

        Route::get('/companies/me/subscription', [CompanySubscriptionEngineController::class, 'me']);

        Route::get('/users', [UsersEngineController::class, 'index']);
        Route::get('/users/menu', [UsersEngineController::class, 'menus']);
        Route::get('/users/{id}', [UsersEngineController::class, 'show']);
        Route::post('/users', [UsersEngineController::class, 'store']);
        Route::put('/users/{id}', [UsersEngineController::class, 'update']);
        Route::delete('/users/{id}', [UsersEngineController::class, 'destroy']);

        Route::get('/role', [RolesEngineController::class, 'index']);
        Route::post('/role', [RolesEngineController::class, 'store']);
        Route::put('/role/{id}', [RolesEngineController::class, 'update']);
        Route::delete('/role/{id}', [RolesEngineController::class, 'destroy']);
        Route::post('/role/batch-delete', [RolesEngineController::class, 'batchDelete']);

        Route::get('/companies', [CompanysEngineController::class, 'index']);
        Route::get('/companies/{id}', [CompanysEngineController::class, 'show']);
        Route::post('/companies', [CompanysEngineController::class, 'store']);
        Route::put('/companies/{id}', [CompanysEngineController::class, 'update']);
        Route::delete('/companies/{id}', [CompanysEngineController::class, 'destroy']);

        Route::get('/company-cert/me', [CompanyCertEngineController::class, 'me']);
        Route::get('/company-cert/me/applications', [CompanyCertEngineController::class, 'indexMyApplications']);
        Route::post('/company-cert/applications', [CompanyCertEngineController::class, 'storeApplication']);
        Route::post('/company-cert/licenses/{fileId}/recognize', [CompanyCertEngineController::class, 'recognizeLicense'])->whereNumber('fileId');
        Route::get('/company-cert/applications', [CompanyCertEngineController::class, 'indexApplications']);
        Route::get('/company-cert/applications/{id}', [CompanyCertEngineController::class, 'showApplication'])->whereNumber('id');
        Route::post('/company-cert/applications/{id}/approve', [CompanyCertEngineController::class, 'approveApplication'])->whereNumber('id');
        Route::post('/company-cert/applications/{id}/reject', [CompanyCertEngineController::class, 'rejectApplication'])->whereNumber('id');

        Route::get('/industries/cascader/options', [IndustryEngineController::class, 'cascaderOptions']);
        Route::get('/industries/search', [IndustryEngineController::class, 'search']);

        // 套餐配置（平台主库 newcube，不分租户）：转发至 rules-service
        Route::get('/plans', [PlansEngineController::class, 'index']);
        Route::get('/plans/{id}', [PlansEngineController::class, 'show'])->whereNumber('id');
        Route::post('/plans', [PlansEngineController::class, 'store']);
        Route::put('/plans/{id}', [PlansEngineController::class, 'update'])->whereNumber('id');
        Route::delete('/plans/{id}', [PlansEngineController::class, 'destroy'])->whereNumber('id');

        // 客户管理：summary 聚合套餐 Tab + 企业数；list/换套餐 透传 company-service
        Route::get('/platform/customers/summary', [PlatformCustomersEngineController::class, 'summary']);
        Route::post('/platform/customers/resolve-names', [PlatformCustomersEngineController::class, 'resolveNames']);
        Route::get('/platform/customers', [PlatformCustomersEngineController::class, 'index']);
        Route::post('/platform/customers/{companyId}/change-plan', [PlatformCustomersEngineController::class, 'changePlan'])
            ->whereNumber('companyId');
        Route::post('/platform/customers/{companyId}/extend-period', [PlatformCustomersEngineController::class, 'extendPeriod'])
            ->whereNumber('companyId');
        Route::get('/platform/customers/{companyId}/change-logs', [PlatformCustomersEngineController::class, 'changeLogs'])
            ->whereNumber('companyId');
        Route::get('/platform/customers/{companyId}/accounts', [PlatformCustomersEngineController::class, 'accounts'])
            ->whereNumber('companyId');
        Route::get('/platform/customers/{companyId}/info', [PlatformCustomersEngineController::class, 'info'])
            ->whereNumber('companyId');
        Route::get('/platform/customers/{companyId}/follow-up', [PlatformCustomerFollowUpEngineController::class, 'show'])
            ->whereNumber('companyId');
        Route::put('/platform/customers/{companyId}/follow-up', [PlatformCustomerFollowUpEngineController::class, 'update'])
            ->whereNumber('companyId');
        Route::put('/platform/customers/{companyId}/suspend', [PlatformCustomersEngineController::class, 'suspend'])
            ->whereNumber('companyId');
        Route::put('/platform/customers/{companyId}/restore', [PlatformCustomersEngineController::class, 'restore'])
            ->whereNumber('companyId');
        Route::get('/platform/customers/{companyId}/status-logs', [PlatformCustomersEngineController::class, 'statusLogs'])
            ->whereNumber('companyId');

        // 合同管理：透传 company-service
        Route::get('/platform/contracts/summary', [PlatformContractsEngineController::class, 'summary']);
        Route::get('/platform/contracts', [PlatformContractsEngineController::class, 'index']);
        Route::get('/platform/contracts/{id}', [PlatformContractsEngineController::class, 'show'])
            ->whereNumber('id');
        Route::get('/platform/customers/{companyId}/contracts', [PlatformContractsEngineController::class, 'indexByCompany'])
            ->whereNumber('companyId');
        Route::post('/platform/customers/{companyId}/contracts', [PlatformContractsEngineController::class, 'store'])
            ->whereNumber('companyId');
        Route::get('/platform/customers/{companyId}/contracts/{id}', [PlatformContractsEngineController::class, 'showByCompany'])
            ->whereNumber('companyId')
            ->whereNumber('id');
        Route::put('/platform/customers/{companyId}/contracts/{id}', [PlatformContractsEngineController::class, 'update'])
            ->whereNumber('companyId')
            ->whereNumber('id');
        Route::delete('/platform/customers/{companyId}/contracts/{id}', [PlatformContractsEngineController::class, 'destroy'])
            ->whereNumber('companyId')
            ->whereNumber('id');

        Route::post('/orchestrate/demo-order', [OrchestrationProxyController::class, 'demoOrder']);
        Route::get('/metadata/entities', [MetadataController::class, 'entities']);
        Route::post('/metadata/entities', [MetadataController::class, 'storeEntity']);
    });

    // 租户业务域：Bearer → users-service /auth/me → 企业活跃校验 → 租户库就绪 → 订阅写拦截 → 转发原子服务
    Route::middleware(['users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])->group(function () {
        Route::get('/form-designer/maintain-access', [FormsEngineController::class, 'showFormDesignerMaintainAccess']);
        Route::get('/forms/designer/data-sources/display-fields', [FormsEngineController::class, 'listDesignerDisplayFields']);
        Route::get('/forms/designer/data-sources', [FormsEngineController::class, 'listDesignerDataSources']);
        Route::post('/forms/designer/definitions', [FormsEngineController::class, 'storeDesignerDefinition']);
        Route::get('/forms/designer/definitions', [FormsEngineController::class, 'showDesignerDefinition']);
        Route::post('/forms/instances', [FormsEngineController::class, 'storeInstance']);
        Route::patch('/forms/instances', [FormsEngineController::class, 'updateInstance']);
        Route::delete('/forms/instances', [FormsEngineController::class, 'destroyInstance']);
        Route::post('/forms/instances/query', [FormsEngineController::class, 'queryInstances']);
        Route::get('/forms/instances/detail', [FormsEngineController::class, 'showInstanceDetail']);
        Route::get('/forms/instances/subform-lines', [FormsEngineController::class, 'listInstanceSubformLines']);
        Route::post('/forms/instances/subform-lines', [FormsEngineController::class, 'storeInstanceSubformLine']);
        Route::patch('/forms/instances/subform-lines', [FormsEngineController::class, 'updateInstanceSubformLine']);
        Route::delete('/forms/instances/subform-lines', [FormsEngineController::class, 'destroyInstanceSubformLine']);
        Route::get('/forms/instances', [FormsEngineController::class, 'listInstances']);

        Route::get('/forms/schemas/{key}', [FormsEngineController::class, 'show']);
        Route::post('/forms/schemas', [FormsEngineController::class, 'store']);

        Route::get('/system-apps', [SystemAppsEngineController::class, 'index']);
        Route::get('/system-apps/accessible', [SystemAppsEngineController::class, 'accessible']);
        Route::get('/system-apps/designable', [SystemAppsEngineController::class, 'designable']);
        Route::get('/system-apps/{id}', [SystemAppsEngineController::class, 'show'])->whereNumber('id');
        Route::post('/system-apps', [SystemAppsEngineController::class, 'store']);
        Route::put('/system-apps/{id}', [SystemAppsEngineController::class, 'update'])->whereNumber('id');
        Route::delete('/system-apps/{id}', [SystemAppsEngineController::class, 'destroy'])->whereNumber('id');
        Route::get('/system-apps/{systemAppId}/access-members', [SystemAppsEngineController::class, 'accessMembers'])->whereNumber('systemAppId');
        // jdy2-market: MG access-members tripwire —— EnforceMarketLicense 的席位拦截读这条路由的 iam_user_ids；改路由 / 参数名要同步 overlay
        Route::put('/system-apps/{systemAppId}/access-members', [SystemAppsEngineController::class, 'replaceAccessMembers'])->whereNumber('systemAppId');

        Route::any('/org/{path?}', [OrgEngineController::class, 'proxy'])->where('path', '.*');

        // WeChat Official Account admin APIs -> company-service /api/v1/weixin/*
        Route::any('/weixin/{path?}', [WeixinEngineController::class, 'proxy'])->where('path', '.*');

        // 管理员权限：domains/catalog 读平台库；groups 等透传 company-service
        Route::get('/admin-perm/domains', [AdminPermEngineController::class, 'domains']);
        Route::get('/admin-perm/catalog', [AdminPermEngineController::class, 'catalog']);
        Route::any('/admin-perm/{path?}', [AdminPermEngineController::class, 'proxy'])->where('path', '.*');

        // 员工菜单授权：catalog 读平台库；按人授权透传 company-service
        Route::get('/member-menu-grants/catalog', [MemberMenuGrantEngineController::class, 'catalog']);
        Route::any('/member-menu-grants/{path?}', [MemberMenuGrantEngineController::class, 'proxy'])->where('path', '.*');

        Route::get('/system-apps/{systemAppId}/columns/tree', [SystemColumnsEngineController::class, 'tree'])->whereNumber('systemAppId');
        Route::get('/system-apps/{systemAppId}/columns/visible-tree', [SystemColumnsEngineController::class, 'visibleTree'])
            ->whereNumber('systemAppId');
        Route::get('/system-apps/{systemAppId}/columns', [SystemColumnsEngineController::class, 'index'])->whereNumber('systemAppId');
        Route::post('/system-apps/{systemAppId}/columns', [SystemColumnsEngineController::class, 'store'])->whereNumber('systemAppId');

        // 栏目发布配置（须在 columns/{id}/name 等之前注册，路径更具体）
        Route::get('/system-apps/{systemAppId}/columns/{columnId}/publish/effective-access', [SystemColumnsEngineController::class, 'showPublishEffectiveAccess'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::get('/system-apps/{systemAppId}/columns/{columnId}/publish', [SystemColumnsEngineController::class, 'showPublish'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::put('/system-apps/{systemAppId}/columns/{columnId}/publish', [SystemColumnsEngineController::class, 'upsertPublish'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::get('/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition', [SystemColumnsEngineController::class, 'showDashboardDefinition'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::get('/system-apps/{systemAppId}/columns/{columnId}/dashboard/published', [SystemColumnsEngineController::class, 'showDashboardPublished'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition', [SystemColumnsEngineController::class, 'storeDashboardDefinition'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query', [DashboardRuntimeQueryController::class, 'query'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/table', [DashboardRuntimeQueryController::class, 'queryTable'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/draft-table', [DashboardRuntimeQueryController::class, 'queryDraftTable'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/draft-dataset', [DashboardRuntimeQueryController::class, 'queryDraftDataset'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/aggregate', [DashboardRuntimeQueryController::class, 'queryAggregate'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/draft-aggregate', [DashboardRuntimeQueryController::class, 'queryDraftAggregate'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/field-distinct', [DashboardRuntimeQueryController::class, 'queryFieldDistinct'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query/draft-field-distinct', [DashboardRuntimeQueryController::class, 'queryDraftFieldDistinct'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        // 仪表盘编辑器：数据工厂数据源列表与字段（只校验仪表盘搭建权）
        Route::get('/system-apps/{systemAppId}/dashboard/data-factory/flows', [DashboardRuntimeQueryController::class, 'dataFactoryFlows'])
            ->whereNumber('systemAppId');
        Route::get('/system-apps/{systemAppId}/dashboard/data-factory/flows/{flowId}/fields', [DashboardRuntimeQueryController::class, 'dataFactoryFields'])
            ->whereNumber('systemAppId')
            ->whereNumber('flowId');
        Route::get('/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition', [SystemColumnsEngineController::class, 'showAggregateDefinition'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');
        Route::post('/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition', [SystemColumnsEngineController::class, 'storeAggregateDefinition'])
            ->whereNumber('systemAppId')
            ->whereNumber('columnId');

        // 方案 B1 嵌套（推荐，隔离模式必需）
        Route::put('/system-apps/{systemAppId}/columns/{id}/name', [SystemColumnsEngineController::class, 'renameInApp'])->whereNumber('systemAppId')->whereNumber('id');
        Route::put('/system-apps/{systemAppId}/columns/{id}/move', [SystemColumnsEngineController::class, 'moveInApp'])->whereNumber('systemAppId')->whereNumber('id');
        Route::delete('/system-apps/{systemAppId}/columns/{id}', [SystemColumnsEngineController::class, 'destroyInApp'])->whereNumber('systemAppId')->whereNumber('id');
        Route::post('/system-apps/{systemAppId}/columns/{id}/restore', [SystemColumnsEngineController::class, 'restoreInApp'])->whereNumber('systemAppId')->whereNumber('id');

        // 旧 id-only（flag-off 兼容）
        Route::put('/columns/{id}/name', [SystemColumnsEngineController::class, 'rename'])->whereNumber('id');
        Route::put('/columns/{id}/move', [SystemColumnsEngineController::class, 'move'])->whereNumber('id');
        Route::delete('/columns/{id}', [SystemColumnsEngineController::class, 'destroy'])->whereNumber('id');
        Route::post('/columns/{id}/restore', [SystemColumnsEngineController::class, 'restore'])->whereNumber('id');

        Route::get('/orders', [OrdersEngineController::class, 'index']);
        Route::get('/orders/{id}', [OrdersEngineController::class, 'show']);
        Route::post('/orders', [OrdersEngineController::class, 'store']);
        Route::put('/orders/{id}', [OrdersEngineController::class, 'update']);
        Route::delete('/orders/{id}', [OrdersEngineController::class, 'destroy']);

        Route::get('/flows/definitions', [WorkflowEngineController::class, 'index']);
        Route::post('/flows/definitions', [WorkflowEngineController::class, 'store']);
        Route::post('/flows/instances', [WorkflowEngineController::class, 'startInstance']);

        // 审批流模板（按栏目多版本，转发 workflow-service）
        Route::get('/approval-flows', [ApprovalFlowEngineController::class, 'index']);
        Route::get('/approval-flows/current', [ApprovalFlowEngineController::class, 'current']);
        Route::post('/approval-flows', [ApprovalFlowEngineController::class, 'store']);
        Route::post('/approval-flows/versions', [ApprovalFlowEngineController::class, 'createVersion']);
        Route::post('/approval-flows/{id}/enable', [ApprovalFlowEngineController::class, 'enable'])->whereNumber('id');
        Route::get('/approval-flows/{id}', [ApprovalFlowEngineController::class, 'show'])->whereNumber('id');
        Route::delete('/approval-flows/{id}', [ApprovalFlowEngineController::class, 'destroy'])->whereNumber('id');

        // 审批流运行时 Phase1
        // jdy2-market: MG approval start tripwire —— EnforceMarketLicense 按「POST approval-runtime/start」识别审批发起；改路由要同步 overlay
        Route::post('/approval-runtime/start', [ApprovalRuntimeEngineController::class, 'start']);
        Route::get('/approval-runtime/instances/mine', [ApprovalRuntimeEngineController::class, 'myInitiated']);
        Route::get('/approval-runtime/instances/by-forms', [ApprovalRuntimeEngineController::class, 'statesByForms']);
        Route::get('/approval-runtime/instances/{id}', [ApprovalRuntimeEngineController::class, 'showInstance'])->whereNumber('id');
        Route::post('/approval-runtime/instances/{id}/revoke', [ApprovalRuntimeEngineController::class, 'revoke'])->whereNumber('id');
        Route::get('/approval-runtime/tasks/mine/count', [ApprovalRuntimeEngineController::class, 'myTodoCount']);
        Route::get('/approval-runtime/tasks/mine', [ApprovalRuntimeEngineController::class, 'myTasks']);
        Route::post('/approval-runtime/tasks/{id}/actions', [ApprovalRuntimeEngineController::class, 'act'])->whereNumber('id');
        Route::post('/approval-runtime/tasks/{id}/read', [ApprovalRuntimeEngineController::class, 'markRead'])->whereNumber('id');

        Route::post('/rules/evaluate', [RulesEngineController::class, 'evaluate']);

        Route::post('/user/avatar', [UserAvatarController::class, 'store']);
        Route::post('/oss/files', [OssEngineController::class, 'store']);
        Route::get('/oss/files/{id}/raw', [OssEngineController::class, 'raw'])->whereNumber('id');
        Route::get('/oss/files/{id}', [OssEngineController::class, 'show']);
        Route::post('/oss/files/{id}/temporary-url', [OssEngineController::class, 'temporaryUrl']);
        Route::delete('/oss/files/{id}', [OssEngineController::class, 'destroy']);
        Route::post('/oss/files/{id}/restore', [OssEngineController::class, 'restore']);
        Route::post('/oss/files/{id}/purge', [OssEngineController::class, 'purge']);
        Route::get('/oss/recycle-bin', [OssEngineController::class, 'recycleBin']);
        Route::post('/oss/files/{id}/thumbnails', [OssEngineController::class, 'thumbnails']);

        Route::any('/data-factory/{path?}', [DataFactoryEngineController::class, 'proxy'])->where('path', '.*');

        // 打印模板原子服务：对外路径与 print-service 内部资源路径保持一致
        Route::any('/print-templates/{path?}', [PrintEngineController::class, 'templates'])->where('path', '.*');
        Route::any('/print-template-presets/{path?}', [PrintEngineController::class, 'presets'])->where('path', '.*');

        Route::get('/demo/orders/{id}', [DemoOrderController::class, 'show']);
        Route::post('/demo/orders', [DemoOrderController::class, 'store']);
    });

    // 联调专用：仅 local / testing 注册
    if (app()->environment('local', 'testing')) {
        Route::post('/tenant-tests/provision-fixed', [TenantDbTestController::class, 'provisionFixed']);
    }
});
