<?php

namespace App\Modules\Govern\Services;

use App\Support\MarketException;

/** 商品处理类动作、原因分类、扣分轻重（契约 61 §3、§4.3、§4.4）；页面叫法也只在这里定 */
final class Actions
{
    public const OFF_SHELF = 'PRODUCT_OFF_SHELF';

    public const PAUSE = 'PRODUCT_PAUSE';

    public const RELIST = 'PRODUCT_RELIST';

    public const FORCE_DELETE = 'PRODUCT_FORCE_DELETE';

    public const RESTORE = 'PRODUCT_RESTORE';

    public const RECALL = 'PRODUCT_RECALL';

    public const JOINT_TERMINATE = 'JOINT_TERMINATE';

    /** 旧动作，等于「下架 + 一般违规」 */
    public const FORCE_DELIST = 'PRODUCT_FORCE_DELIST';

    /** 新接口能发起的 */
    public const REQUESTABLE = [self::OFF_SHELF, self::PAUSE, self::RELIST, self::FORCE_DELETE, self::RESTORE, self::RECALL];

    /** 归到商品处理单（一个商品同时一张、有快照、有有效期） */
    public const PRODUCT = [...self::REQUESTABLE, self::JOINT_TERMINATE, self::FORCE_DELIST];

    /** 放开类：发起后商品有任何变化就失效；其余是限制类，变了只要求批准人看过 */
    public const LOOSEN = [self::RELIST, self::RESTORE];

    /** 旧页面自己能发起、也只能在旧页面批的两种：旧接口批准时不要求「看过变化」 */
    public const LEGACY = [self::FORCE_DELIST, self::RECALL];

    public const LABELS = [
        self::OFF_SHELF => '下架', self::PAUSE => '暂停销售', self::RELIST => '上架', self::FORCE_DELETE => '强制删除', self::RESTORE => '找回',
        self::RECALL => '召回版本', self::JOINT_TERMINATE => '终止联合组合协议', self::FORCE_DELIST => '强制下架',
    ];

    public const REASONS = [
        'MALWARE' => '恶意代码或安全漏洞', 'DATA_LEAK' => '泄露数据', 'ILLEGAL' => '违法违规内容', 'INFRINGE' => '侵权或抄袭', 'FALSE_AD' => '虚假宣传',
        'PRICE' => '价格违规', 'QUALITY' => '质量问题或大量投诉', 'ABANDONED' => '长期无人维护', 'PARTNER_ASK' => '伙伴申请', 'OTHER' => '其他',
    ];

    /** 只有这几种能勾「紧急」 */
    public const URGENT_REASONS = ['MALWARE', 'DATA_LEAK', 'ILLEGAL'];

    public const LEVELS = ['NONE' => '不扣分', 'GENERAL' => '一般', 'SEVERE' => '严重'];

    public const STATUS = [
        'DRAFT' => '草稿', 'IN_REVIEW' => '审核中', 'REJECTED' => '已驳回', 'APPROVED' => '待上架', 'ON_SALE' => '在售', 'PAUSED' => '暂停销售', 'OFF_SHELF' => '已下架',
        'FORCE_DELISTED' => '违规下架', 'LOCKED' => '伙伴已冻结或退出', 'ARCHIVED' => '已归档',
    ];

    public const REQUEST_STATUS = ['PENDING' => '待审批', 'EXECUTING' => '执行中', 'EXECUTED' => '已批准', 'FAILED' => '执行失败', 'REJECTED' => '已驳回', 'WITHDRAWN' => '已撤回',
        'EXPIRED' => '已过期', 'STALE' => '已失效'];

    /** 没有安装包的类型 */
    public const PACKAGELESS = ['BUNDLE', 'SERVICE', 'ADDON'];

    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? $action;
    }

    public static function status(?string $s): string
    {
        return self::STATUS[$s] ?? (string) $s;
    }

    /**
     * 原因、轻重、紧急的规则。下架、强制删除必须自己选轻重（扣不扣伙伴的分），没选就拒绝。
     * 紧急只说明要马上停，不代表是伙伴的错，所以也要自己选（主会话 12-24 定）。唯一例外是旧接口：没有这一项，记 OTHER、一般违规，也不要求写够 10 个字。
     *
     * @return array{reason_code: string, reason: string, level: string, urgent: bool}
     */
    public static function normalize(string $action, array $in, bool $legacy = false): array
    {
        $e = [];
        $code = (string) ($in['reason_code'] ?? ($legacy ? 'OTHER' : ''));
        $reason = trim((string) ($in['reason'] ?? ''));
        isset(self::REASONS[$code]) || $e['reason_code'][] = '请选择原因分类';
        if ($reason === '') {
            $e['reason'][] = '必须填写原因';
        } elseif (! $legacy && $code === 'OTHER' && mb_strlen($reason) < 10) {
            $e['reason'][] = '选「其他」时，说明至少写 10 个字';
        }
        $urgent = filter_var($in['urgent'] ?? false, FILTER_VALIDATE_BOOL);
        if ($urgent && ! in_array($code, self::URGENT_REASONS, true)) {
            $e['urgent'][] = '只有恶意代码、泄露数据、违法违规内容能走紧急';
        }
        $scored = in_array($action, [self::OFF_SHELF, self::FORCE_DELETE, self::FORCE_DELIST], true);
        $level = strtoupper((string) ($in['level'] ?? ''));
        if ($level === '' && (! $scored || $legacy)) {
            $level = $scored ? 'GENERAL' : 'NONE';
        }
        if (! isset(self::LEVELS[$level])) {
            $e['level'][] = $level === '' ? '请选择算不算违规、轻重' : '违规轻重不对';
        } elseif ($code === 'PARTNER_ASK' && $level !== 'NONE') {
            $e['level'][] = '伙伴自己申请的不扣分';
        }
        if (! $scored) {
            $level = 'NONE';
        }
        if ($e !== []) {
            throw MarketException::validation($e, (string) (array_values($e)[0][0] ?? '请求参数不对'));
        }

        return ['reason_code' => $code, 'reason' => mb_substr($reason, 0, 500), 'level' => $level, 'urgent' => $urgent];
    }

    /** 证据：最多 9 个 {file_id,url,name,size}，地址只收 http(s) 或站内路径 */
    public static function evidence(mixed $raw): ?array
    {
        if ($raw === null || $raw === []) {
            return null;
        }
        $out = [];
        if (! is_array($raw) || count($raw) > 9) {
            throw MarketException::validation(['evidence' => ['证据最多 9 个']], '证据最多 9 个');
        }
        foreach (array_values($raw) as $f) {
            $url = is_array($f) ? trim((string) (is_scalar($f['url'] ?? '') ? ($f['url'] ?? '') : '')) : '';
            if ($url === '' || mb_strlen($url) > 1000 || ! preg_match('~^(https?://|/(?![/\\\\]))[^\s<>"\'\\\\]+$~i', $url)) {
                throw MarketException::validation(['evidence' => ['证据文件地址不对']], '证据文件地址不对');
            }
            $txt = static fn (string $k, int $n): string => mb_substr(is_scalar($f[$k] ?? '') ? (string) ($f[$k] ?? '') : '', 0, $n);
            $out[] = ['file_id' => $txt('file_id', 64), 'url' => $url, 'name' => $txt('name', 200), 'size' => max(0, (int) $txt('size', 15))];
        }

        return $out;
    }
}
