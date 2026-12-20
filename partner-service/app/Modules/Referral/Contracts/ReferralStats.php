<?php

namespace App\Modules\Referral\Contracts;

/** 契约 product/19 §2「PR 提供给 PV」：推广漏斗（日期含头含尾，Y-m-d，北京时间） */
interface ReferralStats
{
    /**
     * @return array{clicks:int, tickets:int, registered:int, companies:int, bound:int, effective:int}
     *   clicks      扫码 / 打开短链次数
     *   tickets     签发的票据数
     *   registered  挂上新用户的票据数（注册成功）
     *   companies   推荐来的新用户建了企业（进入判定，不论绑没绑上）
     *   bound       绑定成功（按绑定时间）
     *   effective   其中已成为「有效客户」的
     */
    public function funnel(int $subjectId, string $from, string $to, ?string $s = null): array;
}
