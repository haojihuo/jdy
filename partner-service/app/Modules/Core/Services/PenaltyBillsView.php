<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Carbon\CarbonImmutable;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 违约账单的统一视图（K 包：A 的 /wallets/penalties、平台伙伴详情与 E 对齐）。
 *
 * 为什么以 E 的 ps_penalty_bills 为主：申诉、撤销、执行都按 E 的账单号（bill_no，PB 开头）走，
 * J 的「申诉」入口要跳 partner-center_score?tab=appeals&penalty=<bill_no>；billing 的 PENALTY 单号（billing_no）只是扣款凭据。
 * billing 应收里的 PENALTY 条目按 order_no 对上 E 的账单后补 billing_status / due_cents；对不上的（E 未部署时 / 历史单）原样带出，bill_no 为 null。
 * 只读 E 的表（表不存在时跳过），不依赖 E 的类，E 没装时 A 仍可用。
 */
class PenaltyBillsView
{
    public function __construct(private readonly BillingClient $billing) {}

    /** @return array{items: list<array<string, mixed>>, billing_error: ?string} */
    public function forSubject(int $subjectId, ?int $companyId, bool $withBilling = true): array
    {
        $items = [];
        $byOrder = [];
        if (DB::getSchemaBuilder()->hasTable('ps_penalty_bills')) {
            $rows = DB::table('ps_penalty_bills')->where('subject_id', $subjectId)
                ->whereNotIn('status', ['PENDING_REVIEW', 'REJECTED'])->orderByDesc('id')->limit(200)->get();
            foreach ($rows as $b) {
                $row = [
                    'bill_no' => (string) $b->bill_no,
                    'penalty_no' => (string) $b->bill_no,
                    'order_no' => $b->billing_no ?: null,
                    'membership_id' => $b->membership_id ? (int) $b->membership_id : null,
                    'amount_cents' => (int) $b->amount_cents,
                    'frozen_cents' => (int) $b->frozen_cents,
                    'deducted_cents' => (int) $b->deducted_cents,
                    'arrears_cents' => (int) $b->arrears_cents,
                    'unpaid_cents' => (int) $b->arrears_cents,
                    'violation_type' => (string) $b->violation_type,
                    'reason' => (string) $b->description,
                    'status' => (string) $b->status,
                    'appeal_until' => $b->appeal_due_at ? self::iso($b->appeal_due_at) : null,
                    'appeal_link' => in_array($b->status, ['FROZEN', 'APPEALING'], true) ? 'partner-center_score?tab=appeals&penalty='.rawurlencode((string) $b->bill_no) : null,
                    'billing_status' => null,
                    'due_cents' => null,
                    'created_at' => $b->created_at ? self::iso($b->created_at) : null,
                ];
                $items[] = $row;
                if ($b->billing_no) {
                    $byOrder[(string) $b->billing_no] = count($items) - 1;
                }
            }
        }
        $error = null;
        if ($withBilling && $companyId !== null) {
            try {
                $data = $this->billing->receivables($companyId);
                $list = $data['items'] ?? $data['orders'] ?? $data['receivables'] ?? (array_is_list($data) ? $data : []);
                foreach ($list as $o) {
                    if (! is_array($o) || strtoupper((string) ($o['type'] ?? '')) !== 'PENALTY') {
                        continue;
                    }
                    $no = (string) ($o['order_no'] ?? '');
                    if ($no !== '' && isset($byOrder[$no])) {
                        $items[$byOrder[$no]]['billing_status'] = $o['status'] ?? null;
                        $items[$byOrder[$no]]['due_cents'] = isset($o['due_cents']) ? (int) $o['due_cents'] : null;

                        continue;
                    }
                    // E 没有对应账单（E 未部署 / 历史数据）：按 billing 原样给出，没有申诉入口
                    $items[] = [
                        'bill_no' => null, 'penalty_no' => $no, 'order_no' => $no, 'membership_id' => null,
                        'amount_cents' => (int) ($o['amount_cents'] ?? 0), 'frozen_cents' => (int) ($o['penalty']['frozen_cents'] ?? 0),
                        'deducted_cents' => (int) ($o['penalty']['deducted_cents'] ?? 0), 'arrears_cents' => (int) ($o['due_cents'] ?? 0),
                        'unpaid_cents' => (int) ($o['due_cents'] ?? 0), 'violation_type' => null, 'reason' => (string) ($o['title'] ?? ''),
                        'status' => (string) ($o['status'] ?? ''), 'appeal_until' => $o['penalty']['appeal_until'] ?? null, 'appeal_link' => null,
                        'billing_status' => $o['status'] ?? null, 'due_cents' => isset($o['due_cents']) ? (int) $o['due_cents'] : null, 'created_at' => $o['created_at'] ?? null,
                    ];
                }
            } catch (PartnerException $e) {
                $error = $e->errorCode;
            }
        }

        return ['items' => $items, 'billing_error' => $error];
    }

    private static function iso(mixed $v): ?string
    {
        return $v ? CarbonImmutable::parse((string) $v, Clock::TZ)->toIso8601String() : null;
    }
}
