<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\MenuContext;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 待办（本企业：给我的 + 不指定人的，需任一团队角色）与通知记录（只看发给我本人的站内信） */
class InboxController extends CoreController
{
    public function todos(Request $request): JsonResponse
    {
        $this->staff($request);
        $status = (string) $request->query('status', 'OPEN');
        $rows = DB::table('pt_todos')->where('company_id', $this->cid($request))
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $this->uid($request)))
            ->whereNotIn('kind', MenuContext::hiddenTodoKinds((array) $request->attributes->get('partner_staff_roles', [])))
            ->when(in_array($status, ['OPEN', 'DONE'], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->limit(200)->get(['id', 'kind', 'title', 'link', 'due_at', 'status', 'created_at', 'resolved_at']);

        return Api::ok(['items' => $rows]);
    }

    public function doneTodo(Request $request, int $id): JsonResponse
    {
        $this->staff($request);
        $n = DB::table('pt_todos')->where('id', $id)->where('company_id', $this->cid($request))
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $this->uid($request)))
            ->whereNotIn('kind', MenuContext::hiddenTodoKinds((array) $request->attributes->get('partner_staff_roles', [])))
            ->update(['status' => 'DONE', 'resolved_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            throw PartnerException::notFound('待办不存在');
        }

        return Api::ok(null);
    }

    public function notifications(Request $request): JsonResponse
    {
        $rows = DB::table('pt_notify_outbox')->where('company_id', $this->cid($request))->where('user_id', $this->uid($request))->where('channel', 'inbox')
            ->whereNotIn('status', ['EXPANDED'])->orderByDesc('id')->limit(100)->get(['id', 'event', 'title', 'content', 'link', 'status', 'read_at', 'created_at']);

        return Api::ok(['items' => $rows]);
    }

    public function readNotification(Request $request, int $id): JsonResponse
    {
        DB::table('pt_notify_outbox')->where('id', $id)->where('company_id', $this->cid($request))->where('user_id', $this->uid($request))
            ->whereNull('read_at')->update(['read_at' => now()]);

        return Api::ok(null);
    }
}
