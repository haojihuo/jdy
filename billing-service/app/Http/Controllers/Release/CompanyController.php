<?php

namespace App\Http\Controllers\Release;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\Release\Day;
use App\Billing\Release\Export\Exports;
use App\Billing\Release\ReleaseCases;
use App\Billing\Release\ReleaseNotices;
use App\Billing\Release\ReleaseRules;
use App\Billing\Release\Switches;
use App\Billing\SubscriptionService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端：我现在处在到期的哪一步。active=false = 页面和没有这个功能时一样。 */
class CompanyController
{
    public function __construct(
        private readonly ReleaseCases $cases,
        private readonly ReleaseRules $rules,
        private readonly ReleaseNotices $notices,
        private readonly SubscriptionService $subscriptions,
        private readonly Catalog $catalog,
        private readonly Exports $exports,
    ) {}

    /** export 只给超级管理员本人；续费以后不能再发起，但做好的还能下载，所以 active=false 时也可能带 */
    public function me(Request $request): JsonResponse
    {
        $out = $this->stage($request);
        if (Switches::enabled() && $request->attributes->get('role') === 'super_admin') {
            $e = $this->exports->state((int) $request->attributes->get('company_id'), 'super_admin');
            if ($e['visible'] && ($out['active'] || $e['has_items'])) {
                $out['export'] = ['can' => $e['can'] && $out['active'], 'has_items' => $e['has_items']];
                if ($out['active']) {
                    $out['can']['export'] = $out['export']['can'];
                }
            }
        }

        return Api::ok($out);
    }

    /** @return array<string, mixed> */
    private function stage(Request $request): array
    {
        $cid = (int) $request->attributes->get('company_id');
        $off = ['active' => false];
        if (! Switches::enabled() || ($rule = $this->rules->active()) === null) {
            return $off;
        }
        $super = $request->attributes->get('role') === 'super_admin';
        $sub = $this->subscriptions->find($cid);
        $c = $this->cases->current($cid);
        $gone = $c !== null && in_array($c->status, ['PURGING', 'PURGED'], true);
        $paid = $sub !== null && $sub->edition_code !== 'FREE' && ($sub->expires_at === null || Day::at($sub->expires_at)->gt(Day::now()));
        if (! $gone && ($c === null || $paid)) {
            return $this->upcoming($sub, $rule, $super) ?? $off;
        }
        if ($c->status === 'KEPT' && ! Switches::freeze()) {
            return $off;
        }

        $kept = $c->status === 'KEPT';
        $last = $gone ? null : ReleaseCases::next($c)[1];
        // 最后一天当天还能用，次日才处理；被挡住时可能已经过了，不显示负数
        $left = $last === null ? null : max(0, Day::until($last) + 1);
        $holds = (array) json_decode((string) $c->holds, true);
        if ($kept && $super) {
            $this->notices->seen($c, (int) $request->attributes->get('user_id'));
        }
        $out = $this->base($c->edition_from, $rule) + [
            'stage' => $c->status,
            'level' => $kept || $gone || ($left !== null && $left <= 7) ? 'danger' : 'warn',
            'grace' => $sub !== null && $sub->status === 'GRACE',
            'expired_on' => substr((string) $c->expired_on, 0, 10),
            'frozen_on' => $c->frozen_at === null ? null : Day::of($c->frozen_at),
            'next_action' => $gone ? null : ($kept ? 'PURGE' : 'FREEZE'),
            'next_on' => $last === null ? null : Day::add($last, 1),
            'last_usable_on' => $c->status === 'BUFFER' ? $last : null,
            'days_left' => $left,
            'paused' => $c->paused_at !== null,
            'held' => $holds !== [],
            'export_unlimited' => $c->status === 'BUFFER',
            'stay_free' => $gone || ! $super ? null : $this->stayFreeState($cid, $rule),
        ];
        $out['can'] = ['renew' => ! $gone && (bool) $request->attributes->get('finance'), 'stay_free' => (bool) ($out['stay_free']['allowed'] ?? false), 'export' => false, 'terminate' => false];
        if ($holds !== [] && $request->attributes->get('finance')) {
            // 只给对客户有用的几种；内部原因不往外说
            $out['hold_text'] = array_values(array_column(array_filter($holds, static fn (array $h): bool => ! $h['unknown']
                && in_array($h['code'], ['ORDER_PENDING', 'RECHARGE_REVIEW', 'REFUND_OPEN', 'AFTERSALE_OPEN', 'APPROVAL_RUNNING', 'INVOICE_OPEN', 'WALLET_BALANCE'], true)), 'label'));
        }

        return $out;
    }

    public function stayFree(Request $request, AuditLogger $audit): JsonResponse
    {
        if (! Switches::enabled()) {
            throw BillingException::conflict('RELEASE_STATE', '现在不需要这个操作');
        }
        $cid = (int) $request->attributes->get('company_id');
        $this->cases->chooseFree($cid, (int) $request->attributes->get('user_id'));
        $audit->log($request, 'release.stay_free', 'company', $cid, null, ['kind' => 'STAY_FREE']);

        return Api::ok(['active' => false]);
    }

    /** @return array<string, mixed>|null */
    private function upcoming(?object $sub, object $rule, bool $super): ?array
    {
        if ($sub === null || ! $this->cases->inScope($sub)) {
            return null;
        }
        $day = Day::of($sub->expires_at);
        $left = Day::until($day);
        if ($left < 0 || $left > $rule->config['plan.remind_before'][0]) {
            return null;
        }

        return $this->base($sub->edition_code, $rule) + [
            'stage' => 'UPCOMING', 'level' => 'warn', 'grace' => false, 'expired_on' => $day, 'frozen_on' => null, 'next_action' => 'EXPIRE', 'next_on' => $day,
            'last_usable_on' => null, 'days_left' => $left, 'paused' => false, 'held' => false, 'export_unlimited' => false, 'stay_free' => null,
            'can' => ['renew' => $super, 'stay_free' => false, 'export' => false, 'terminate' => false],
        ];
    }

    /** @return array<string, mixed> */
    private function base(?string $edition, object $rule): array
    {
        return [
            'active' => true,
            'edition_from' => ['code' => $edition, 'name' => $this->catalog->edition((string) $edition)?->name],
            'buffer_days' => (int) $rule->config['plan.buffer_days'], 'keep_days' => (int) $rule->config['plan.keep_days'],
        ];
    }

    /** @return array<string, mixed> */
    private function stayFreeState(int $cid, object $rule): array
    {
        return ['allowed' => (bool) $rule->config['plan.allow_stay_free']] + $this->cases->stayFree($cid);
    }
}
