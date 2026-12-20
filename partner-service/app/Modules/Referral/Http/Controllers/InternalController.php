<?php

namespace App\Modules\Referral\Http\Controllers;

use App\Modules\Referral\Binding\BindingEngine;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 内部接口（internal.token：X-Partner-Internal-Token + X-Service-Name；网关不对外转发 /api/v1/internal/**）。给 PR2 的网关中间件调：
 *   POST /api/v1/internal/partner/referral/attach-user  {ticket, user_id, client_ip?, user_agent?}
 *   POST /api/v1/internal/partner/referral/bind         {user_id, company_id, ticket?, client_ip?, user_agent?}
 *   GET  /api/v1/internal/partner/referral/ticket-check?ticket=
 * 返回信封 {code:'OK', message, data}，data 即契约 §2 的 {result, reason?} / {valid, partner_display_name?}。
 * 开关关闭：一律 200 + data.result=skipped、reason=disabled（ticket-check 另带 valid=false）。业务拒绝也是 200（看 data.result）。
 */
final class InternalController
{
    public function __construct(private readonly BindingEngine $engine) {}

    public function attachUser(Request $r): JsonResponse
    {
        return Api::ok($this->engine->attachUser(
            is_string($r->input('ticket')) ? (string) $r->input('ticket') : null,
            (int) $r->input('user_id', 0),
            $this->str($r, 'client_ip', 64),
            $this->str($r, 'user_agent', 500),
        ));
    }

    public function bind(Request $r): JsonResponse
    {
        $ticket = $r->input('ticket');

        return Api::ok($this->engine->bind(
            (int) $r->input('user_id', 0),
            (int) $r->input('company_id', 0),
            is_string($ticket) && $ticket !== '' ? $ticket : null,
            'notify',
            null,
            ['ip' => $this->str($r, 'client_ip', 64), 'ua' => $this->str($r, 'user_agent', 500)],
        ));
    }

    public function ticketCheck(Request $r): JsonResponse
    {
        return Api::ok($this->engine->ticketCheck(is_string($r->query('ticket')) ? (string) $r->query('ticket') : null));
    }

    private function str(Request $r, string $key, int $max): ?string
    {
        $v = $r->input($key);

        return is_string($v) && $v !== '' ? mb_substr($v, 0, $max) : null;
    }
}
