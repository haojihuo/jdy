<?php

namespace App\Http\Controllers;

use App\Docgen\Links\LinkTracer;
use App\Docgen\Platform\BuildGate;
use App\Models\DgLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 单据关系：上查下查、作废。
 */
class LinksController extends Controller
{
    public function __construct(
        private readonly LinkTracer $tracer,
        private readonly FollowsController $follows,
        private readonly BuildGate $gate,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $userId = (int) $request->attributes->get('user_id');
        $systemId = (int) $request->query('system_id', 0);
        $columnId = (int) $request->query('column_id', 0);
        $recordId = (string) $request->query('record_id', '');
        $result = $this->tracer->trace(
            $userId, $systemId, $columnId, $recordId,
            // 从审批中心的详情页进来时带着：这个人是这个审批实例的参与人，也算看得到这条记录本身
            max(0, (int) $request->query('approval_instance_id', 0)),
        );
        // 这张单据是并单出来的：能不能「按来源更新」（不能的话为什么）。不是并单出来的、他看不到的，没有这一项
        $follow = null;
        if ($result['up'] !== [] || $result['hidden'] > 0) {
            $state = $this->follows->state($userId, $systemId, $columnId, strtolower($recordId));
            $follow = $state === null ? null : ['available' => $state['available'], 'reason' => $state['reason'], 'rule_name' => $state['rule_name']];
        }

        // XL：「作废关联」按钮给不给。没有关联的不用问；对面那个系统他管不管得着，点的时候再核对
        $canVoid = ($result['up'] !== [] || $result['down'] !== []) && $request->attributes->get('is_admin') === true
            && $this->gate->deny($request, [$systemId], '作废关联') === null;
        // 原因只有管理员在执行记录里看；这里管理员多给编号，好直接跳过去
        $admin = $request->attributes->get('is_admin') === true;
        $failed = array_map(static fn (array $f): array => $admin ? $f : ['rule_name' => $f['rule_name'], 'message' => $f['message']], $result['failed']);
        unset($result['failed']);

        return response()->json($result + ['auto_failed' => $failed, 'can_void' => $canVoid, 'follow' => $follow]);
    }

    /**
     * 作废一条关系（企业管理员，来源和目标两个系统都要在他的搭建范围里）。只是把「来源这一行已经生成过」这个记号去掉，之后可以重新生成；
     * 已经生成出来的那张单据不动，要不要删由管理员自己到目标表单里处理。
     */
    public function void(Request $request, int $id): JsonResponse
    {
        if ($request->attributes->get('is_admin') !== true) {
            return response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以作废关联'], 403);
        }
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $link = DgLink::query()->find($id);
        if ($link === null) {
            return response()->json(['code' => 'DOCGEN_LINK_NOT_FOUND', 'message' => '关联不存在'], 404);
        }
        if ($link->status === DgLink::STATUS_PENDING) {
            // 并单的占位（目标单据还没建出来）不是一条能作废的关系：回得和不存在一样
            return response()->json(['code' => 'DOCGEN_LINK_NOT_FOUND', 'message' => '关联不存在'], 404);
        }
        if ($deny = $this->gate->deny($request, BuildGate::ofLink($link), '作废关联')) {
            return $deny;
        }
        if ($link->status === DgLink::STATUS_ACTIVE) {
            $link->fill([
                'status' => DgLink::STATUS_VOID,
                'voided_by' => (int) $request->attributes->get('user_id'),
                'voided_at' => now(),
                'void_reason' => $data['reason'] ?? null,
            ])->save();
        }

        return response()->json(['ok' => true, 'status' => (string) $link->status]);
    }
}
