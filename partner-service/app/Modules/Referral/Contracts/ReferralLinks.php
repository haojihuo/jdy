<?php

namespace App\Modules\Referral\Contracts;

/**
 * 契约 product/19 §2「PR 提供给 PV」：partner-service 进程内调用。
 * 码按需惰性生成；主体不是有效会员（ACTIVE / GRACE、未冻结 / 清退、未拉黑）时一律返回 null。
 * 与 PARTNER_REFERRAL_ENABLED 无关（视频里的码要先印出来；开关关闭时 /r/ 只把人带到落地页的「即将开放」）。
 */
interface ReferralLinks
{
    /** 当前可用的邀请码（8 位，去掉 0/O/1/I 的 base32）；没有可用码返回 null */
    public function activeCode(int $subjectId): ?string;

    /** 完整推广短链 https://<REFERRAL_PUBLIC_BASE>/r/<码>[?s=<s>]；没有可用码或没配域名返回 null。$s 不合格式（[a-z0-9]{1,16}）时忽略 */
    public function url(int $subjectId, ?string $s = null): ?string;
}
