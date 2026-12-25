<?php

namespace App\Ops;

use App\Sources\Fanout;

/**
 * 找回已删除的系统之前（契约 product/60 §3.2）：它要是从应用市场装的、那份授权已退款或撤销（或正在退款），就不能找回，否则退了钱还能用。
 * 查的是市场给客户中心的那份清单，不另开接口。装进别人系统里的应用退了款，不影响那个系统本身。
 */
final class TrashLicense
{
    private const DEAD = ['REFUNDED', 'REVOKED'];

    private const REFUNDING = ['HELD', 'CLEANING', 'CLEAN_BLOCKED', 'CLEAN'];

    public function __construct(private readonly Fanout $sources) {}

    /** @return array{0: string, 1: string, 2: int}|null 错误码、给人看的话、HTTP；null = 可以找回 */
    public function refusal(int $companyId, int $systemId): ?array
    {
        $r = $this->sources->fetch(['m' => ['service' => 'market', 'rel' => '/'.$companyId.'/inventory']], 8.0)['m'];
        if ($r['status'] === Fanout::NOT_CONFIGURED) {
            return null;
        }
        $d = $r['data'] ?? [];
        // 清单里某一段查不出来时是 null，不能当成「没有」
        if ($r['status'] !== Fanout::OK || $systemId <= 0 || ! is_array($d['licenses'] ?? null) || ! is_array($d['installations'] ?? null)) {
            return ['RECOVER_LICENSE_UNKNOWN', '暂时查不到这个系统的市场授权，没法确认有没有退款，请稍后重试', 503];
        }
        $licenses = array_column($d['licenses'], null, 'id');
        foreach ($d['installations'] as $i) {
            if (! in_array($systemId, array_map('intval', (array) ($i['system_ids'] ?? [])), true) || ! in_array((string) ($i['target_kind'] ?? ''), ['', 'new_system'], true)) {
                continue;
            }
            $l = $licenses[$i['license_id'] ?? 0] ?? null;
            if ($l === null) {
                return ['RECOVER_LICENSE_UNKNOWN', '暂时查不到这个系统的市场授权，没法确认有没有退款，请稍后重试', 503];
            }
            if (in_array($l['state'] ?? '', self::DEAD, true)) {
                return ['RECOVER_LICENSE_ENDED', '这个系统来自应用市场，授权已退款或撤销，不能找回', 409];
            }
            if (in_array($l['refund_phase'] ?? '', self::REFUNDING, true)) {
                return ['RECOVER_LICENSE_REFUNDING', '这个系统来自应用市场，正在退款，不能找回', 409];
            }
        }

        return null;
    }
}
