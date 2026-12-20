<?php

use App\Http\Controllers\AdminPermController;
use App\Http\Controllers\AggregateDefinitionController;
use App\Http\Controllers\CompaniesController;
use App\Http\Controllers\CompanyCertController;
use App\Http\Controllers\CompanyMenuEnableController;
use App\Http\Controllers\CompanySubscriptionController;
use App\Http\Controllers\DashboardDefinitionController;
use App\Http\Controllers\FormDesignerMaintainAccessController;
use App\Http\Controllers\FormPublishController;
use App\Http\Controllers\IndustryController;
use App\Http\Controllers\MemberMenuGrantController;
use App\Http\Controllers\OrgController;
use App\Http\Controllers\PlanQuotaLimitsController;
use App\Http\Controllers\PlatformContractsController;
use App\Http\Controllers\PlatformCustomerFollowUpController;
use App\Http\Controllers\PlatformCustomersController;
use App\Http\Controllers\SysAppAccessController;
use App\Http\Controllers\SystemAppsController;
use App\Http\Controllers\SystemColumnsController;
use App\Http\Controllers\Weixin\WeixinAccessController;
use App\Http\Controllers\Weixin\WeixinArticleController;
use App\Http\Controllers\Weixin\WeixinAutoReplyController;
use App\Http\Controllers\Weixin\WeixinCallbackController;
use App\Http\Controllers\Weixin\WeixinConfigController;
use App\Http\Controllers\Weixin\WeixinCredentialsController;
use App\Http\Controllers\Weixin\WeixinDomainVerifyController;
use App\Http\Controllers\Weixin\WeixinInboundController;
use App\Http\Controllers\Weixin\WeixinMemberBindController;
use App\Http\Controllers\OrgAvatarInternalController;
use App\Http\Controllers\Weixin\WeixinMemberBindInternalController;
use App\Http\Controllers\Weixin\WeixinMenuController;
use App\Http\Controllers\Weixin\WeixinOpsController;
use App\Http\Controllers\Weixin\WeixinPushController;
use App\Http\Middleware\EnsureFormDesignerMaintainEdit;
use App\Http\Middleware\EnsureWeixinServiceEdit;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/companies', [CompaniesController::class, 'index']);
    // Current login company's subscription snapshot (must be before /companies/{id}).
    Route::get('/companies/me/subscription', [CompanySubscriptionController::class, 'me']);
    Route::get('/companies/{id}', [CompaniesController::class, 'show']);
    Route::post('/companies', [CompaniesController::class, 'store']);
    Route::put('/companies/{id}', [CompaniesController::class, 'update']);
    Route::delete('/companies/{id}', [CompaniesController::class, 'destroy']);
    // 租户分库准备接口（供 backend 在业务前置阶段调用）
    Route::post('/companies/{id}/provision-db', [CompaniesController::class, 'provisionDatabase']);
    // 线上联调专用：固定 user_id=6/company_id=1 的租户库 CRUD 探针。
    Route::post('/companies/tenant-crud-probe-fixed', [CompaniesController::class, 'fixedTenantCrudProbe']);

    // Platform customer-manage (gateway will aggregate plan names for tabs).
    Route::get('/platform/customers/plan-counts', [PlatformCustomersController::class, 'planCounts']);
    Route::post('/platform/customers/resolve-names', [PlatformCustomersController::class, 'resolveNames']);
    Route::get('/platform/customers', [PlatformCustomersController::class, 'index']);
    Route::post('/platform/customers/{companyId}/change-plan', [PlatformCustomersController::class, 'changePlan'])
        ->whereNumber('companyId');
    Route::post('/platform/customers/{companyId}/extend-period', [PlatformCustomersController::class, 'extendPeriod'])
        ->whereNumber('companyId');
    Route::get('/platform/customers/{companyId}/change-logs', [PlatformCustomersController::class, 'changeLogs'])
        ->whereNumber('companyId');
    Route::get('/platform/customers/{companyId}/accounts', [PlatformCustomersController::class, 'accounts'])
        ->whereNumber('companyId');
    Route::get('/platform/customers/{companyId}/info', [PlatformCustomersController::class, 'info'])
        ->whereNumber('companyId');
    Route::get('/platform/customers/{companyId}/follow-up', [PlatformCustomerFollowUpController::class, 'show'])
        ->whereNumber('companyId');
    Route::put('/platform/customers/{companyId}/follow-up', [PlatformCustomerFollowUpController::class, 'update'])
        ->whereNumber('companyId');
    Route::put('/platform/customers/{companyId}/suspend', [PlatformCustomersController::class, 'suspend'])
        ->whereNumber('companyId');
    Route::put('/platform/customers/{companyId}/restore', [PlatformCustomersController::class, 'restore'])
        ->whereNumber('companyId');
    Route::get('/platform/customers/{companyId}/status-logs', [PlatformCustomersController::class, 'statusLogs'])
        ->whereNumber('companyId');

    // Platform contracts (company-scoped CRUD + global list/summary).
    Route::get('/platform/contracts/summary', [PlatformContractsController::class, 'summary']);
    Route::get('/platform/contracts', [PlatformContractsController::class, 'index']);
    Route::get('/platform/contracts/{id}', [PlatformContractsController::class, 'show'])
        ->whereNumber('id');
    Route::get('/platform/customers/{companyId}/contracts', [PlatformContractsController::class, 'indexByCompany'])
        ->whereNumber('companyId');
    Route::post('/platform/customers/{companyId}/contracts', [PlatformContractsController::class, 'store'])
        ->whereNumber('companyId');
    Route::get('/platform/customers/{companyId}/contracts/{id}', [PlatformContractsController::class, 'showByCompany'])
        ->whereNumber('companyId')
        ->whereNumber('id');
    Route::put('/platform/customers/{companyId}/contracts/{id}', [PlatformContractsController::class, 'update'])
        ->whereNumber('companyId')
        ->whereNumber('id');
    Route::delete('/platform/customers/{companyId}/contracts/{id}', [PlatformContractsController::class, 'destroy'])
        ->whereNumber('companyId')
        ->whereNumber('id');

    // Internal company name/status for users-service. Requires INTERNAL_SERVICE_TOKEN.
    Route::get('/internal/companies/{id}/summary', [CompaniesController::class, 'summary'])->whereNumber('id');
    // Physical delete used only when enterprise creation fails before membership is saved.
    Route::delete('/internal/companies/{id}', [CompaniesController::class, 'purge'])->whereNumber('id');
    // 内部：企业菜单启用列表（供 backend 菜单组装；Header X-Company-Id）
    Route::get('/internal/company-menu-enable', [CompanyMenuEnableController::class, 'index']);
    // 内部：套餐额度上限（供 datafactory 等服务校验模块权益；Header X-Company-Id）
    Route::get('/internal/plan-quota-limits', [PlanQuotaLimitsController::class, 'show']);
    // 内部：企业微信服务号凭证（供 users-service H5 oa / 本服务调微信 API；Header X-Company-Id）
    Route::get('/internal/weixin-credentials', [WeixinCredentialsController::class, 'show']);
    // 内部：按 openid 查找已绑定成员（供 users-service oa-login 静默登录；Header X-Company-Id）
    Route::get('/internal/weixin-member-bind/find-by-openid', [WeixinMemberBindInternalController::class, 'findByOpenid']);
    // 内部：OA H5 绑定成员（供 users-service oa-bindlogin；Header X-Company-Id）
    Route::post('/internal/weixin-member-bind/bind', [WeixinMemberBindInternalController::class, 'bind']);
    // 内部：成员头像（供网关 POST /user/avatar 读写 iam_user.avatar_file_id；Header X-Company-Id）
    Route::get('/internal/org/avatar', [OrgAvatarInternalController::class, 'show']);
    Route::patch('/internal/org/avatar', [OrgAvatarInternalController::class, 'update']);

    // 微信服务：access 任意登录成员可查；运营接口要求 edit。成员绑定与回调不在此列。
    Route::get('/weixin/access', [WeixinAccessController::class, 'show']);
    // 域名校验文件：公开 file 路由须在 {id} 之前，且允许文件名中的点号
    Route::get('/weixin/domain-verify/file/{filename}', [WeixinDomainVerifyController::class, 'file'])
        ->where('filename', 'MP_verify_[A-Za-z0-9]+\.txt');
    Route::middleware(EnsureWeixinServiceEdit::class)->group(function () {
        Route::get('/weixin/config', [WeixinConfigController::class, 'show']);
        Route::put('/weixin/config', [WeixinConfigController::class, 'update']);
        Route::get('/weixin/domain-verify', [WeixinDomainVerifyController::class, 'index']);
        Route::put('/weixin/domain-verify', [WeixinDomainVerifyController::class, 'update']);
        Route::delete('/weixin/domain-verify/{id}', [WeixinDomainVerifyController::class, 'destroy'])->whereNumber('id');
        Route::get('/weixin/menus', [WeixinMenuController::class, 'index']);
        Route::put('/weixin/menus', [WeixinMenuController::class, 'update']);
        Route::post('/weixin/menus/publish', [WeixinMenuController::class, 'publish']);
        Route::get('/weixin/inbound-messages', [WeixinInboundController::class, 'index']);
        Route::get('/weixin/inbound-messages/{id}', [WeixinInboundController::class, 'show'])->whereNumber('id');
        Route::get('/weixin/auto-replies', [WeixinAutoReplyController::class, 'index']);
        Route::post('/weixin/auto-replies', [WeixinAutoReplyController::class, 'store']);
        Route::put('/weixin/auto-replies/{id}', [WeixinAutoReplyController::class, 'update'])->whereNumber('id');
        Route::delete('/weixin/auto-replies/{id}', [WeixinAutoReplyController::class, 'destroy'])->whereNumber('id');
        Route::get('/weixin/articles', [WeixinArticleController::class, 'index']);
        Route::post('/weixin/articles', [WeixinArticleController::class, 'store']);
        Route::put('/weixin/articles/{id}', [WeixinArticleController::class, 'update'])->whereNumber('id');
        Route::post('/weixin/articles/{id}/broadcast', [WeixinArticleController::class, 'broadcast'])->whereNumber('id');
        Route::delete('/weixin/articles/{id}', [WeixinArticleController::class, 'destroy'])->whereNumber('id');
        Route::get('/weixin/broadcast-capability', [WeixinArticleController::class, 'broadcastCapability']);
        Route::get('/weixin/ops-stats', [WeixinOpsController::class, 'stats']);
        Route::get('/weixin/push-recipients', [WeixinPushController::class, 'recipients']);
        Route::get('/weixin/pushes', [WeixinPushController::class, 'index']);
        Route::post('/weixin/pushes', [WeixinPushController::class, 'store']);
        Route::put('/weixin/pushes/{id}', [WeixinPushController::class, 'update'])->whereNumber('id');
        Route::delete('/weixin/pushes/{id}', [WeixinPushController::class, 'destroy'])->whereNumber('id');
        Route::post('/weixin/pushes/{id}/send', [WeixinPushController::class, 'send'])->whereNumber('id');
    });
    Route::get('/weixin/member-bind/me', [WeixinMemberBindController::class, 'me']);
    Route::post('/weixin/member-bind/ticket', [WeixinMemberBindController::class, 'ticket']);
    Route::post('/weixin/member-bind/confirm', [WeixinMemberBindController::class, 'confirm']);
    Route::delete('/weixin/member-bind/me', [WeixinMemberBindController::class, 'destroy']);
    Route::match(['get', 'post'], '/weixin/callback', [WeixinCallbackController::class, 'handle']);
    // 内部：用户有效管理员权限（供菜单组装）
    Route::get('/internal/admin-perm/effective', [AdminPermController::class, 'effective']);
    // 内部：员工有效菜单授权（供菜单组装）
    Route::get('/internal/member-menu-grants/effective', [MemberMenuGrantController::class, 'effective']);

    // 管理员权限配置（Header X-Company-Id / X-User-Id）
    Route::get('/admin-perm/groups', [AdminPermController::class, 'indexGroups']);
    Route::post('/admin-perm/groups', [AdminPermController::class, 'storeGroup']);
    Route::get('/admin-perm/groups/{id}', [AdminPermController::class, 'showGroup'])->whereNumber('id');
    Route::patch('/admin-perm/groups/{id}', [AdminPermController::class, 'updateGroup'])->whereNumber('id');
    Route::delete('/admin-perm/groups/{id}', [AdminPermController::class, 'destroyGroup'])->whereNumber('id');
    Route::put('/admin-perm/groups/{id}/members', [AdminPermController::class, 'replaceMembers'])->whereNumber('id');
    Route::put('/admin-perm/groups/{id}/items', [AdminPermController::class, 'replaceItems'])->whereNumber('id');
    Route::put('/admin-perm/groups/{id}/build-scope', [AdminPermController::class, 'replaceBuildScope'])->whereNumber('id');

    // 员工侧栏菜单授权
    Route::get('/member-menu-grants/catalog', [MemberMenuGrantController::class, 'catalog']);
    Route::get('/member-menu-grants/{iamUserId}', [MemberMenuGrantController::class, 'show'])->whereNumber('iamUserId');
    Route::put('/member-menu-grants/{iamUserId}', [MemberMenuGrantController::class, 'replace'])->whereNumber('iamUserId');

    // 企业认证（控制库 newcube_company，请求头 X-Company-Id / X-User-Id）
    Route::get('/company-cert/me', [CompanyCertController::class, 'me']);
    Route::get('/company-cert/me/applications', [CompanyCertController::class, 'indexMyApplications']);
    Route::post('/company-cert/applications', [CompanyCertController::class, 'storeApplication']);
    Route::get('/company-cert/applications', [CompanyCertController::class, 'indexApplications']);
    Route::get('/company-cert/applications/{id}', [CompanyCertController::class, 'showApplication'])->whereNumber('id');
    Route::post('/company-cert/applications/{id}/approve', [CompanyCertController::class, 'approveApplication'])->whereNumber('id');
    Route::post('/company-cert/applications/{id}/reject', [CompanyCertController::class, 'rejectApplication'])->whereNumber('id');

    Route::get('/industries/cascader/options', [IndustryController::class, 'cascaderOptions']);
    Route::get('/industries/search', [IndustryController::class, 'search']);

    // 租户库内「系统应用」：请求头 X-Company-Id 指定公司（对应库 company_{id}）
    Route::get('/form-designer/maintain-access', [FormDesignerMaintainAccessController::class, 'show']);

    Route::get('/system-apps', [SystemAppsController::class, 'index']);
    // CUBE：当前用户可访问的业务系统（须在 {id} 路由之前）
    Route::get('/system-apps/accessible', [SysAppAccessController::class, 'accessible']);
    // 表单设计器可搭建系统（build_scope 过滤；须在 {id} 路由之前）
    Route::get('/system-apps/designable', [SysAppAccessController::class, 'designable']);
    Route::get('/system-apps/{id}', [SystemAppsController::class, 'show'])->whereNumber('id');
    Route::post('/system-apps', [SystemAppsController::class, 'store']);
    Route::put('/system-apps/{id}', [SystemAppsController::class, 'update'])->whereNumber('id');
    Route::delete('/system-apps/{id}', [SystemAppsController::class, 'destroy'])->whereNumber('id');
    // 系统管理：业务系统访问成员
    Route::get('/system-apps/{systemAppId}/access-members', [SysAppAccessController::class, 'indexMembers'])->whereNumber('systemAppId');
    Route::put('/system-apps/{systemAppId}/access-members', [SysAppAccessController::class, 'replaceMembers'])->whereNumber('systemAppId');

    // 系统应用栏目（分组 + 真实栏目）。
    // 方案 B1：嵌套路由携带 systemAppId 以定位应用表（隔离模式必需）；
    // 旧的 id-only 路由保留为 flag-off 兼容路径，前端逐步迁移到嵌套路由。
    Route::get('/system-apps/{systemAppId}/columns/tree', [SystemColumnsController::class, 'tree'])->whereNumber('systemAppId');
    // CUBE 运行态：按发布授权裁剪的栏目树（须在 columns/{id} 之前）
    Route::get('/system-apps/{systemAppId}/columns/visible-tree', [FormPublishController::class, 'visibleTree'])
        ->whereNumber('systemAppId');
    Route::get('/system-apps/{systemAppId}/columns', [SystemColumnsController::class, 'index'])->whereNumber('systemAppId');
    Route::post('/system-apps/{systemAppId}/columns', [SystemColumnsController::class, 'store'])
        ->whereNumber('systemAppId')
        ->middleware(EnsureFormDesignerMaintainEdit::class);

    // 嵌套（推荐，隔离模式必需）
    // 有效数据权限须在 publish 主路径之前注册（更具体）
    Route::get('/system-apps/{systemAppId}/columns/{columnId}/publish/effective-access', [FormPublishController::class, 'effectiveAccess'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId');
    Route::get('/system-apps/{systemAppId}/columns/{columnId}/publish', [FormPublishController::class, 'show'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId');
    Route::put('/system-apps/{systemAppId}/columns/{columnId}/publish', [FormPublishController::class, 'upsert'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId')
        ->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::get('/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition', [DashboardDefinitionController::class, 'show'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId');
    Route::get('/system-apps/{systemAppId}/columns/{columnId}/dashboard/published', [DashboardDefinitionController::class, 'published'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId');
    Route::post('/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition', [DashboardDefinitionController::class, 'store'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId')
        ->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::get('/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition', [AggregateDefinitionController::class, 'show'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId');
    // jdy2-g5: aggregate published (runtime)
    Route::get('/system-apps/{systemAppId}/columns/{columnId}/aggregate/published', [AggregateDefinitionController::class, 'published'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId');
    Route::post('/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition', [AggregateDefinitionController::class, 'store'])
        ->whereNumber('systemAppId')
        ->whereNumber('columnId')
        ->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::put('/system-apps/{systemAppId}/columns/{id}/name', [SystemColumnsController::class, 'renameInApp'])->whereNumber('systemAppId')->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::put('/system-apps/{systemAppId}/columns/{id}/move', [SystemColumnsController::class, 'moveInApp'])->whereNumber('systemAppId')->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::delete('/system-apps/{systemAppId}/columns/{id}', [SystemColumnsController::class, 'destroyInApp'])->whereNumber('systemAppId')->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::post('/system-apps/{systemAppId}/columns/{id}/restore', [SystemColumnsController::class, 'restoreInApp'])->whereNumber('systemAppId')->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);

    // 旧 id-only（flag-off 兼容，隔离模式下会因缺少 systemAppId 返回 422）
    Route::put('/columns/{id}/name', [SystemColumnsController::class, 'rename'])->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::put('/columns/{id}/move', [SystemColumnsController::class, 'move'])->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::delete('/columns/{id}', [SystemColumnsController::class, 'destroy'])->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);
    Route::post('/columns/{id}/restore', [SystemColumnsController::class, 'restore'])->whereNumber('id')->middleware(EnsureFormDesignerMaintainEdit::class);

    // 内部组织（租户库 org_dept / iam_user / org_user_dept）
    Route::get('/org/depts/tree', [OrgController::class, 'deptTree']);
    Route::post('/org/depts', [OrgController::class, 'storeDept']);
    Route::patch('/org/depts/{id}', [OrgController::class, 'updateDept'])->whereNumber('id');
    Route::patch('/org/depts/{id}/move', [OrgController::class, 'moveDept'])->whereNumber('id');
    Route::delete('/org/depts/{id}', [OrgController::class, 'destroyDept'])->whereNumber('id');

    Route::get('/org/members/export', [OrgController::class, 'exportMembers']);
    Route::get('/org/members/stats', [OrgController::class, 'memberStats']);
    Route::get('/org/members/import-template', [OrgController::class, 'importMemberTemplate']);
    Route::post('/org/members/import', [OrgController::class, 'importMembers']);
    Route::get('/org/internal/platform-users/{userId}/profile', [OrgController::class, 'platformUserProfile'])->whereNumber('userId');
    Route::get('/org/members', [OrgController::class, 'indexMembers']);
    Route::post('/org/members', [OrgController::class, 'storeMember']);
    Route::get('/org/members/{iamUserId}', [OrgController::class, 'showMember'])->whereNumber('iamUserId');
    Route::patch('/org/members/{iamUserId}', [OrgController::class, 'updateMember'])->whereNumber('iamUserId');
    Route::delete('/org/members/{iamUserId}', [OrgController::class, 'destroyMember'])->whereNumber('iamUserId');
    Route::get('/org/members/{iamUserId}/transfers', [OrgController::class, 'memberTransfers'])->whereNumber('iamUserId');
});
