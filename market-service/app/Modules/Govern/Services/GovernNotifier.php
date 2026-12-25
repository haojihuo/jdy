<?php

namespace App\Modules\Govern\Services;

use App\Modules\Core\Services\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * 商品处理的站内通知（契约 61 §10）。同一事件 + 同一 ref + 同一收件方只发一次（Notifier 自己只挡 10 分钟内的重复，定时任务会跨过去）。
 * 发给伙伴和客户的内容不带平台人员姓名、内部备注、证据、别的企业。人写的文字按纯文本处理：尖括号换成全角，站内信不会当成网页代码。
 */
final class GovernNotifier
{
    public const ADMIN_TODO = '/platform-manage/market-todo';

    public const PARTNER = '/partner-center/market-products';

    public function __construct(private readonly Notifier $notifier) {}

    public static function plain(?string $s): string
    {
        return str_replace(['<', '>'], ['＜', '＞'], trim((string) $s));
    }

    public static function platformCompany(): int
    {
        return (int) (array_values((array) config('market.platform_company_ids', []))[0] ?? 1);
    }

    /** 平台：展开成平台企业的管理员。不用 Installations::platform()，它只发给一个系统账号 */
    public function platform(string $event, string $title, string $content, string $ref, string $link = self::ADMIN_TODO): void
    {
        $this->once($event, ['company_id' => self::platformCompany(), 'role' => 'SUPER_ADMIN'], $title, $content, $ref, $link);
    }

    public function user(string $event, int $userId, string $title, string $content, string $ref, string $link = self::ADMIN_TODO): void
    {
        $userId > 0 && $this->once($event, ['company_id' => self::platformCompany(), 'user_id' => $userId], $title, $content, $ref, $link);
    }

    public function owner(object $product, string $event, string $title, string $content, string $ref): void
    {
        if ((int) $product->owner_partner_id > 0 && (int) $product->owner_company_id > 0) {
            $this->once($event, ['company_id' => (int) $product->owner_company_id, 'role' => 'SUPER_ADMIN'], $title, $content, $ref, self::PARTNER.'?id='.(int) $product->id);
        }
    }

    public function company(string $event, int $companyId, string $title, string $content, string $ref, string $link): void
    {
        $companyId > 0 && $this->once($event, ['company_id' => $companyId, 'role' => 'SUPER_ADMIN'], $title, $content, $ref, $link);
    }

    /** 买的那个人；订单上没有人的发给企业超级管理员 */
    public function buyer(string $event, int $companyId, int $userId, string $title, string $content, string $ref, string $link): void
    {
        $companyId > 0 && $this->once($event, ['company_id' => $companyId] + ($userId > 0 ? ['user_id' => $userId] : ['role' => 'SUPER_ADMIN']), $title, $content, $ref, $link);
    }

    private function once(string $event, array $to, string $title, string $content, string $ref, string $link): void
    {
        if (str_starts_with($link, self::ADMIN_TODO) && ! GovernSwitch::on('use_product_requests')) {
            $link = '/platform-manage/market-products'; // 「待我处理」页还没上线，别给一个打不开的地址
        }
        $sent = DB::table('mkt_notifications')->where('event', $event)->where('company_id', $to['company_id'])->where('ref', $ref)
            ->when(isset($to['user_id']), fn ($q) => $q->where('user_id', $to['user_id']))->exists();
        if (! $sent) {
            $this->notifier->notify($event, [$to], ['title' => self::plain($title), 'content' => self::plain($content), 'link' => $link, 'ref' => $ref]);
        }
    }
}
