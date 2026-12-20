<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2ChunkUploadController;
use App\Http\Controllers\Jdy2OssOwnerController;
use App\Http\Controllers\Jdy2StorageController;
use App\Http\Middleware\Jdy2OssServiceGuard;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 审计修复（D 包）给 oss-service 的 overlay 新增文件，providers.php 加一行锚点（patches.d/40-dataplane.mjs）。
 *
 *  1. Jdy2OssServiceGuard 挂到 api 组：
 *     - Z-017 第二道：请求带了 X-Company-Id（网关的文件接口、数据工厂都会带）时，按 id 的操作必须是这家企业的文件，否则 404；
 *     - 契约 2.1：不带 X-Company-Id 的是服务间内部调用（如平台方审核企业认证时读别家的营业执照），要求 X-Internal-Service-Token；
 *       INTERNAL_TOKEN_ENFORCE=false（缺省）时只记日志不拒绝；
 *     - Z-009 / Z-037 / Z-129：上传的类型、大小、企业容量（见 App\Support\Jdy2OssUploadPolicy）。
 *     附件地址的签名、过期、回收站判断在 Jdy2StorageController（GET /storage/{path}，S06-10）。
 *  2. GET /api/v1/internal/jdy2/oss/files/{id}/owner：只回文件属于哪家企业（含回收站里的），网关守卫用它做归属判断。
 *     上游的详情接口查不到回收站里的文件，恢复 / 物理删除就没法在网关判归属。
 *
 * 配置在 config/jdy2_oss.php，值来自 oss-service 的 .env（apply-overlay.sh 写入；都不写就是下面的缺省值）：
 *   INTERNAL_SERVICE_TOKEN=…                服务间口令（契约 2.1）
 *   INTERNAL_TOKEN_ENFORCE=false            true = 内部调用缺口令或口令错就拒绝
 *   OSS_UPLOAD_ALLOWED_EXTENSIONS=…         逗号分隔的扩展名白名单；不写用内置清单（图片、PDF、Office、文本、压缩包、音视频）
 *   OSS_UPLOAD_ALLOWLIST_ENFORCE=false      false = 白名单外的类型、扩展名与内容不符只记日志；true = 拒绝
 *                                           （php / html / svg / js 等可执行、可同源渲染的类型不受这个开关影响，一律拒绝）
 *   OSS_UPLOAD_MAX_KB=0                     单文件上限（KB）；0 = 不另设（上游规则是 20MB）
 *   OSS_ENTERPRISE_QUOTA_MB=0               每家企业的附件总容量（MB）；0 = 不检查
 *   OSS_QUOTA_ENFORCE=false                 false = 超单文件上限 / 超容量只记日志；true = 拒绝
 */
class Jdy2OssGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 配置在 config/jdy2_oss.php（框架自动加载，config:cache 后也有效）。
        // 万一 overlay 只叠了一半、文件没到位：各处读配置都带缺省值，这里补一个空数组，不会因为缺文件 500。
        if (! is_array($this->app['config']->get('jdy2_oss'))) {
            $this->app['config']->set('jdy2_oss', []);
        }
    }

    public function boot(): void
    {
        Route::pushMiddlewareToGroup('api', Jdy2OssServiceGuard::class);

        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/internal/jdy2/oss/files/{id}/owner', [Jdy2OssOwnerController::class, 'show'])->whereNumber('id');
            Route::post('/internal/jdy2/oss/files/mark-used', [Jdy2OssOwnerController::class, 'markUsed']);
            Route::get('/internal/jdy2/oss/recycle-bin', [Jdy2OssOwnerController::class, 'recycleBin']);
            // 大文件分片上传（见 Jdy2ChunkUploadController）
            Route::post('/oss/uploads', [Jdy2ChunkUploadController::class, 'store']);
            Route::post('/oss/uploads/{uploadId}/parts/{n}', [Jdy2ChunkUploadController::class, 'part'])->where(['uploadId' => '[a-f0-9]{32}', 'n' => '[0-9]{1,5}']);
            Route::post('/oss/uploads/{uploadId}/complete', [Jdy2ChunkUploadController::class, 'complete'])->where('uploadId', '[a-f0-9]{32}');
            Route::delete('/oss/uploads/{uploadId}', [Jdy2ChunkUploadController::class, 'destroy'])->where('uploadId', '[a-f0-9]{32}');
        });

        // 附件地址出口（S06-10）。不进 api / web 组：没有会话、没有登录态，只看签名
        Route::get('/storage/{path}', [Jdy2StorageController::class, 'show'])->where('path', '.*');
    }
}
