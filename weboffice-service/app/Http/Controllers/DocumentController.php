<?php

namespace App\Http\Controllers;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeGrant;
use App\Models\WebOfficeToken;
use App\Models\WebOfficeVersion;
use App\WebOffice\DocumentAccess;
use App\WebOffice\DocumentRegistry;
use App\WebOffice\OfficeType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 业务侧接口（经网关 /api/v1/weboffice/* 透传，带 X-Company-Id / X-User-Id / X-User-Name）。
 *
 *  POST   /documents                 登记一份文档（multipart file 或 url），返回 file_id + 打开用的 token
 *  GET    /documents                 本企业的文档列表
 *  GET    /documents/{file_id}       文档信息 + 版本列表
 *  POST   /documents/{file_id}/token 重新签一个 token（SDK refreshToken / 再次打开）
 *  GET    /documents/{file_id}/download?v=  下载某版本（经网关，带登录态）
 *  DELETE /documents/{file_id}
 *  GET / PUT / DELETE /documents/{file_id}/grants[/{user_id}]   分享给谁（只有创建人和企业超管能设）
 *  谁能看谁能改见 DocumentAccess（S06-3）
 *  GET    /config                    前端初始化 SDK 需要的 appId / endpoint / 是否已配置
 */
class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentRegistry $registry,
        private readonly \App\WebOffice\Billing\WebOfficeBilling $billing,
        private readonly DocumentAccess $access,
    ) {}

    public function config(Request $request): JsonResponse
    {
        $appId = (string) config('weboffice.app_id');

        return response()->json(['data' => [
            'enabled' => $appId !== '' && config('weboffice.app_secret') !== '' && config('weboffice.public_base') !== '',
            'app_id' => $appId,
            'endpoint' => config('weboffice.endpoint'),
            'token_ttl' => (int) config('weboffice.token_ttl'),
            'max_file_mb' => (int) config('weboffice.max_file_mb'),
            'extensions' => OfficeType::extensions(),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = $this->access->scope(WebOfficeFile::query(), $this->userId($request), $this->isSuperAdmin($request))
            ->where('company_id', $this->companyId($request))
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get()
            ->map(fn (WebOfficeFile $f): array => $this->present($request, $f))
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'sometimes|nullable|string|max:2000',
            'name' => 'sometimes|nullable|string|max:200',
            'key' => 'sometimes|nullable|string|max:120',
            'source_rev' => 'sometimes|nullable|string|max:120',
            'lock_footer' => 'sometimes|boolean',
            'editable' => 'sometimes|boolean',
            'file' => 'sometimes|file|max:'.((int) config('weboffice.max_file_mb') * 1024),
        ]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $key = isset($validated['key']) && $validated['key'] !== '' ? $validated['key'] : null;

        /*
         * 「仅创建者可编辑」策略下，登记用的 key 不能成为旁路（复核 R2-21）：列表会返回 dedupe_key，
         * 别的成员带同一个 key 重新上传，以前会给同一份文档叠一个新版本，等于改了别人的文档。
         * 现在这种情况不接收新内容，直接把现有文档按只读发给他。默认策略（company，同企业可编辑）下行为不变。
         */
        $locked = null;
        if ($key !== null && $this->access->enforced()) {
            [$locked, $key] = $this->resolveKey($request, $companyId, $userId, $key, $validated['source_rev'] ?? null);
        } elseif ($key !== null) {
            $locked = $this->lockedByKey($request, $companyId, $userId, $key);
        }
        if ($locked === null && $request->hasFile('file')) {
            // 套餐的存储（storage_mb）：不够回 billing 原文 402（放在下面的 try 外面，别被当成 422 吞掉）
            $this->billing->assertStorage($companyId, (int) $request->file('file')->getSize(), $userId);
        }

        try {
            if ($locked !== null) {
                $file = $locked;
            } elseif ($request->hasFile('file')) {
                $uploaded = $request->file('file');
                $name = (string) ($validated['name'] ?? '') ?: $uploaded->getClientOriginalName();
                $file = $this->registry->registerBytes($companyId, $userId, $name, (string) file_get_contents($uploaded->getRealPath()), 'upload', [], $key, $validated['source_rev'] ?? null, (bool) ($validated['lock_footer'] ?? false));
            } elseif (! empty($validated['url'])) {
                $file = $this->registry->registerFromUrl($companyId, $userId, $validated['url'], $validated['name'] ?? null, $key, $this->forwardHeaders($request));
            } else {
                return response()->json(['message' => '需要 file 或 url'], 422);
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $canEdit = $this->canEdit($request, $file, $validated['editable'] ?? null);
        // 套餐：算一次「在线文档打开」，可编辑的再占一个同时编辑槽位（不够 / 满了回 billing 原文 402 / 409）
        $token = $this->billing->open($file, $userId, $canEdit, fn () => $this->registry->issueToken($file, $userId, $this->userName($request), $canEdit));

        return response()->json(['data' => $this->present($request, $file) + ['token' => $this->presentToken($token)]], 201);
    }

    public function show(Request $request, string $file_id): JsonResponse
    {
        $file = $this->readable($request, $file_id);
        $versions = WebOfficeVersion::query()->where('file_id', $file->file_id)->orderByDesc('version')->get()
            ->map(fn (WebOfficeVersion $v): array => [
                'version' => $v->version,
                'size' => $v->size,
                'modifier_id' => $v->modifier_id,
                'is_manual' => $v->is_manual,
                'created_at' => $v->created_at?->toIso8601String(),
            ])->values();

        return response()->json(['data' => $this->present($request, $file) + ['versions' => $versions]]);
    }

    public function token(Request $request, string $file_id): JsonResponse
    {
        $file = $this->readable($request, $file_id);
        $canEdit = $this->canEdit($request, $file, $request->input('editable'));
        $token = $this->billing->open($file, $this->userId($request), $canEdit, fn () => $this->registry->issueToken($file, $this->userId($request), $this->userName($request), $canEdit));

        return response()->json(['data' => $this->present($request, $file) + ['token' => $this->presentToken($token)]]);
    }

    public function download(Request $request, string $file_id): BinaryFileResponse|JsonResponse
    {
        $file = $this->readable($request, $file_id);
        $version = (int) $request->query('v', $file->version) ?: $file->version;
        $absolute = $this->registry->versionAbsolutePath($file, $version);
        if ($absolute === null) {
            return response()->json(['message' => '版本不存在'], 404);
        }

        return response()->download($absolute, $file->name, ['Content-Type' => OfficeType::mime($file->name)]);
    }

    public function destroy(Request $request, string $file_id): JsonResponse
    {
        $file = $this->readable($request, $file_id);
        // 删除会连同全部历史版本一起清掉、不可恢复，所以只允许创建者或企业超管。
        // 身份标记由网关盖，且只在网关口令校验通过时才认，见 RequireGatewayContext
        $admin = $this->access->enforced() ? $this->isSuperAdmin($request) : $this->isAdmin($request);
        if ($file->creator_id !== $this->userId($request) && ! $admin) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => $this->access->enforced() ? '只有文档创建者或企业超级管理员可以删除' : '只有文档创建者或企业管理员可以删除'], 403);
        }
        $this->registry->delete($file);
        $this->access->forget($file);

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function grants(Request $request, string $file_id): JsonResponse
    {
        $file = $this->manageable($request, $file_id);

        return response()->json(['data' => WebOfficeGrant::query()->where('file_id', $file->file_id)->orderBy('id')->get()
            ->map(fn (WebOfficeGrant $g): array => ['user_id' => $g->user_id, 'user_name' => (string) $g->user_name, 'can_edit' => $g->can_edit, 'basis' => $g->basis])]);
    }

    public function putGrant(Request $request, string $file_id): JsonResponse
    {
        $data = $request->validate(['user_ids' => 'required|array|min:1|max:100', 'user_ids.*' => 'integer|min:1', 'names' => 'sometimes|array|max:100', 'names.*' => 'nullable|string|max:60', 'can_edit' => 'required|boolean']);
        $file = $this->manageable($request, $file_id);
        foreach (array_unique(array_map('intval', $data['user_ids'])) as $i => $userId) {
            if ($userId !== $file->creator_id) {
                $this->access->grant($file, $userId, (bool) $data['can_edit'], $this->userId($request), 'shared', (string) ($data['names'][$i] ?? ''));
            }
        }

        return $this->grants($request, $file_id);
    }

    public function dropGrant(Request $request, string $file_id, int $user_id): JsonResponse
    {
        $this->access->revoke($this->manageable($request, $file_id), $user_id);

        return $this->grants($request, $file_id);
    }

    // ------------------------------------------------------------------

    /** 看不到的一律按不存在回，不说明「有这份文档但你没权限」 */
    private function readable(Request $request, string $fileId): WebOfficeFile
    {
        $file = $this->own($request, $fileId);
        if ($this->access->level($file, $this->userId($request), $this->isSuperAdmin($request)) === null) {
            $this->access->denied($file, $this->userId($request), 'read');
            if ($this->access->enforced()) {
                throw new NotFoundHttpException('文档不存在');
            }
        }

        return $file;
    }

    private function manageable(Request $request, string $fileId): WebOfficeFile
    {
        $file = $this->readable($request, $fileId);
        if ($file->creator_id !== $this->userId($request) && ! $this->isSuperAdmin($request)) {
            throw new AccessDeniedHttpException('只有文档创建者或企业超级管理员可以设置分享');
        }

        return $file;
    }

    /**
     * 标识已经被别人登记过时怎么办：
     *   - 自己有编辑权（超管、被授权可编辑）：照常叠新版本；
     *   - 有只读授权，或拿得出同一份源文件：打开那一份，只读，不接收新内容；
     *   - 都不是：当成另一份文档登记（标识加上本人编号），看不到也碰不到别人那份。
     *
     * @return array{0: ?WebOfficeFile, 1: string} [直接打开的现有文档, 登记用的标识]
     */
    private function resolveKey(Request $request, int $companyId, int $userId, string $key, ?string $sourceRev): array
    {
        $existing = WebOfficeFile::query()->where('company_id', $companyId)->where('dedupe_key', $key)->first();
        if ($existing === null || $existing->creator_id === $userId) {
            return [null, $key];
        }
        $level = $this->access->level($existing, $userId, $this->isSuperAdmin($request));
        if ($level === 'edit') {
            return [null, $key];
        }
        if ($level === null) {
            $given = $sourceRev !== null && $sourceRev !== '' ? mb_substr($sourceRev, 0, 120)
                : ($request->hasFile('file') ? (string) sha1_file($request->file('file')->getRealPath()) : '');
            $known = (string) (($existing->source ?? [])['source_rev'] ?? '');
            // 太短的修订号（1、2、3 这种）猜得到，不能当凭据
            if (strlen($given) >= 20 && hash_equals($known, $given)) {
                $this->access->grant($existing, $userId, false, 0, 'source', rawurldecode((string) $request->headers->get('X-User-Name', '')));
                $level = 'view';
            }
        }
        if ($level === 'view') {
            return [$existing, $key];
        }
        $this->access->denied($existing, $userId, 'key');
        $own = $key.'#u'.$userId;

        return [null, strlen($own) <= 120 ? $own : 'h:'.hash('sha256', $key).'#u'.$userId];
    }

    private function own(Request $request, string $fileId): WebOfficeFile
    {
        $file = WebOfficeFile::query()->where('company_id', $this->companyId($request))->where('file_id', $fileId)->first();
        if ($file === null) {
            throw new NotFoundHttpException('文档不存在');
        }

        return $file;
    }

    /**
     * 本次 token 能不能编辑由服务端定（Z-056 的缓解），请求体里的 editable 只能把权限往下调、不能往上要：
     *   - 默认按 DocumentAccess：创建人、企业超管、被授权可编辑的人；
     *   - WEBOFFICE_ACCESS_MODE=log 时沿用旧规则：同企业其他成员看 WEBOFFICE_EDIT_POLICY。
     */
    private function canEdit(Request $request, WebOfficeFile $file, mixed $requested): bool
    {
        if ($requested !== null && ! filter_var($requested, FILTER_VALIDATE_BOOL)) {
            return false;
        }
        if ($this->access->enforced()) {
            return $this->access->level($file, $this->userId($request), $this->isSuperAdmin($request)) === 'edit';
        }
        if ($file->creator_id === $this->userId($request) || $this->isAdmin($request)) {
            return true;
        }

        return config('weboffice.edit_policy') !== 'creator';
    }

    /** key 已被别人登记、且当前策略不许此人编辑时，返回那份现有文档；否则 null（照常登记） */
    private function lockedByKey(Request $request, int $companyId, int $userId, string $key): ?WebOfficeFile
    {
        if (config('weboffice.edit_policy') !== 'creator' || $this->isAdmin($request)) {
            return null;
        }
        $existing = WebOfficeFile::query()->where('company_id', $companyId)->where('dedupe_key', $key)->first();

        return $existing !== null && $existing->creator_id !== $userId ? $existing : null;
    }

    private function isSuperAdmin(Request $request): bool
    {
        return (bool) $request->attributes->get('is_super_admin', false);
    }

    private function isAdmin(Request $request): bool
    {
        return (bool) $request->attributes->get('is_admin', false);
    }

    private function companyId(Request $request): int
    {
        return (int) $request->attributes->get('company_id', 0);
    }

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    private function userName(Request $request): ?string
    {
        $name = $request->attributes->get('user_name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** 服务端去网关拉 /storage/... 时把用户的 Authorization 带过去（受保护的附件也能拉）；绝对地址不会带，见 DocumentRegistry::registerFromUrl */
    private function forwardHeaders(Request $request): array
    {
        $auth = (string) $request->headers->get('Authorization', '');

        return $auth !== '' ? ['Authorization' => $auth] : [];
    }

    private function present(Request $request, WebOfficeFile $f): array
    {
        $enforced = $this->access->enforced();

        return [
            'file_id' => $f->file_id,
            'name' => $f->name,
            'office_type' => $f->office_type,
            'office_type_name' => WpsCallbackController::officeTypeName($f->office_type),
            'source_type' => $f->source_type,
            // 标识拿到手就能去碰那份文档，只给自己登记的人看；别人登记的另一份副本后缀也去掉
            'can_share' => $enforced && ($f->creator_id === $this->userId($request) || $this->isSuperAdmin($request)),
            'dedupe_key' => ! $enforced ? $f->dedupe_key : ($f->creator_id === $this->userId($request) && $f->dedupe_key !== null ? preg_replace('/#u\d+$/', '', $f->dedupe_key) : null),
            'lock_footer' => (bool) (($f->source ?? [])['lock_footer'] ?? false),
            'version' => $f->version,
            'size' => $f->size,
            'creator_id' => $f->creator_id,
            'modifier_id' => $f->modifier_id,
            'created_at' => $f->created_at?->toIso8601String(),
            'updated_at' => $f->updated_at?->toIso8601String(),
        ];
    }

    private function presentToken(WebOfficeToken $t): array
    {
        return [
            'token' => $t->token,
            'expires_at' => $t->expires_at->toIso8601String(),
            // SDK 的 tokenData.timeout 单位毫秒；留 60s 余量让 refreshToken 先触发
            'timeout_ms' => max(60, (int) config('weboffice.token_ttl') - 60) * 1000,
            'can_edit' => $t->can_edit,
        ];
    }
}
