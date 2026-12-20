<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use App\Support\Jdy2\FormShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接的管理（要登录）。
 *
 *   GET    /api/v1/system-apps/{s}/columns/{c}/form-shares   这张表单的链接列表
 *   POST   /api/v1/system-apps/{s}/columns/{c}/form-shares   新建 {expires_in_days?: 1..365|null, max_submissions?: 1..100000|null}
 *   PATCH  /api/v1/form-shares/{id}                          停用 / 启用 {enabled: bool}
 *   DELETE /api/v1/form-shares/{id}                          删除（链接立即失效，已收的数据不动）
 *
 * 谁能管：有表单设计器维护权限、且这个应用在他的搭建范围里（和保存、发布表单同一个口径）。
 * 按 id 操作时，链接必须属于当前登录企业，否则一律 404（不暴露别家企业的链接是否存在）。
 * 新建前以创建人身份核对一遍（表单已发布、没有需要登录才能填的必填项），过不了直接告诉他原因。
 */
class Jdy2FormShareAdminController extends Controller
{
    public function index(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        [$companyId] = Jdy2FormsGuardSupport::context($request);
        if ($deny = $this->authorize($request, $systemAppId)) {
            return $deny;
        }
        $rows = DB::table(FormShareService::TABLE)
            ->where('company_id', $companyId)->where('system_id', $systemAppId)->where('column_id', $columnId)
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['items' => $rows->map(fn ($r) => FormShareService::present($r))->values()]);
    }

    public function store(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($deny = $this->authorize($request, $systemAppId)) {
            return $deny;
        }
        $data = $request->validate([
            'expires_in_days' => 'sometimes|nullable|integer|min:1|max:365',
            'max_submissions' => 'sometimes|nullable|integer|min:1|max:100000',
        ]);
        $active = DB::table(FormShareService::TABLE)->where('company_id', $companyId)
            ->where('system_id', $systemAppId)->where('column_id', $columnId)->count();
        if ($active >= 20) {
            return response()->json(['message' => '这张表单的分享链接已经有 20 条了，请先删掉不用的'], 422);
        }

        $share = (object) [
            'id' => 0,
            'token' => FormShareService::newToken(),
            'company_id' => $companyId,
            'system_id' => $systemAppId,
            'column_id' => $columnId,
            'form_title' => '',
            'created_by' => $userId,
            'expires_at' => null,
            'enabled' => true,
            'max_submissions' => null,
            'submit_count' => 0,
        ];
        $form = FormShareService::resolveForm($share, false);
        if (! $form['ok']) {
            return response()->json(['code' => $form['code'], 'message' => $form['status'] === 410
                ? '这张表单现在不能分享：请先发布表单，并确认你对它有「可填」权限'
                : $form['message']], $form['status'] === 409 ? 422 : $form['status']);
        }

        $now = date('Y-m-d H:i:s');
        $days = $data['expires_in_days'] ?? null;
        $id = DB::table(FormShareService::TABLE)->insertGetId([
            'token' => $share->token,
            'company_id' => $companyId,
            'system_id' => $systemAppId,
            'column_id' => $columnId,
            'form_title' => mb_substr($form['title'], 0, 200),
            'created_by' => $userId,
            'expires_at' => $days !== null ? date('Y-m-d H:i:s', time() + (int) $days * 86400) : null,
            'enabled' => true,
            'max_submissions' => $data['max_submissions'] ?? null,
            'submit_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(FormShareService::present(DB::table(FormShareService::TABLE)->where('id', $id)->first()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $share = $this->owned($companyId, $id);
        if ($share === null) {
            return response()->json(['message' => '链接不存在'], 404);
        }
        if ($deny = $this->authorize($request, (int) $share->system_id)) {
            return $deny;
        }
        $data = $request->validate(['enabled' => 'required|boolean']);
        $on = (bool) $data['enabled'];
        DB::table(FormShareService::TABLE)->where('id', $id)->where('company_id', $companyId)->update([
            'enabled' => $on,
            'disabled_at' => $on ? null : date('Y-m-d H:i:s'),
            'disabled_by' => $on ? null : $userId,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return response()->json(FormShareService::present($this->owned($companyId, $id)));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        [$companyId] = Jdy2FormsGuardSupport::context($request);
        $share = $this->owned($companyId, $id);
        if ($share === null) {
            return response()->json(['message' => '链接不存在'], 404);
        }
        if ($deny = $this->authorize($request, (int) $share->system_id)) {
            return $deny;
        }
        DB::table(FormShareService::TABLE)->where('id', $id)->where('company_id', $companyId)->delete();

        return response()->json(['ok' => true]);
    }

    private function owned(int $companyId, int $id): ?object
    {
        return $companyId > 0 && $id > 0
            ? DB::table(FormShareService::TABLE)->where('id', $id)->where('company_id', $companyId)->first()
            : null;
    }

    private function authorize(Request $request, int $systemId): ?JsonResponse
    {
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        if (! Jdy2FormsGuardSupport::hasDesignerMaintain($request)) {
            return Jdy2FormsGuardSupport::forbidden('只有能搭建这个应用的管理员可以管理分享链接');
        }
        $design = Jdy2FormsGuardSupport::canDesignApp($request, $systemId);
        if ($design instanceof JsonResponse) {
            return $design;
        }

        return $design ? null : Jdy2FormsGuardSupport::forbidden('只有能搭建这个应用的管理员可以管理分享链接');
    }
}
