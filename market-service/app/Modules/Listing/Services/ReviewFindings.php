<?php

namespace App\Modules\Listing\Services;

use App\Modules\Core\Services\InstallerClient;
use App\Support\MarketException;
use Throwable;

/**
 * 审核页看的机审逐条明细：只说哪一类、在哪一项，不带命中的原文。
 * 安装服务的构建报告里有原文（成员姓名、手机号这些），到这里只挑认得的字段，别的一概不往外给；这里也不写日志。
 */
final class ReviewFindings
{
    /** 最多等安装服务几秒：明细只是附加的，不能拖住整张审核单 */
    private const WAIT = 3;

    /** 命中的是哪一类：只认扫描程序自己的叫法，别的可能是企业名称这种原文 */
    private const WHAT = ['企业 id', '系统 id', '栏目 id', '表单定义 id', '成员 id', '成员姓名', '成员昵称', '成员手机', '成员邮箱', '部门名', '伙伴号段成员', '身份证号', '银行卡号', '手机号', '邮箱', '详细地址'];

    /** 页面的提示表里没有的编码，给一句固定的话 */
    private const SAY = [
        'LEAK_SOURCE_UNAVAILABLE' => '检查时读不到原企业的数据，残留检查不完整，要人工多看一眼',
        'AI_TOOL_NOT_EXPORTABLE' => 'AI 小工具导不出来（不存在、没发布，或者是从市场买来的）',
        'CUSTOM_PAGE_SKIPPED' => '自定义页面不随包走',
        'DEMO_TOO_LARGE' => '示例数据的附件太大', 'DEMO_FILE_DROPPED' => '示例数据有附件取不到，已去掉', 'DEMO_MEMBER_CLEARED' => '示例数据里的成员、部门已清空',
        'QR_TARGET_RECORD_DROPPED' => '二维码绑定的具体记录不随包走，安装后要重新绑定',
    ];

    public function __construct(private readonly InstallerClient $installer) {}

    /**
     * @param  array<string, mixed>  $verify  审核单里存的机审结果（只有每一类的数量）
     * @return array{state: string, gates?: array<string, list<array<string, ?string>>>}|null
     *         ok 有明细；old 以前扫的，没留下明细；unavailable 安装服务现在不答话；null 没有要看的
     */
    public function of(string $verifyTask, array $verify): ?array
    {
        $count = array_sum(array_map(static fn ($g) => (int) (((array) $g)['count'] ?? 0), (array) ($verify['gates'] ?? [])));
        if ($count === 0 || empty($verify['build_id'])) {
            return null;
        }
        $usual = config('market.installer.timeout');
        config(['market.installer.timeout' => self::WAIT]); // 只管这一次，InstallerClient 别的调用照旧
        try {
            $report = $this->installer->buildReport((string) $verify['build_id'])['report'] ?? null;
        } catch (Throwable $e) { // 慢、断开、回的不是正常内容：审核单照样打开，只说现在取不到
            return ['state' => $e instanceof MarketException && $e->errorCode === 'UPSTREAM_NOT_SUPPORTED' ? 'old' : 'unavailable'];
        } finally {
            config(['market.installer.timeout' => $usual]);
        }
        $kept = is_array($report) ? ($report['verify'] ?? []) : null;
        if (! is_array($kept)) {
            return ['state' => 'unavailable'];
        }
        // 明细只留最近一次机审的：不是这张审核单那一次，就不能拿来充数
        if ($verifyTask === '' || (string) ($kept['task_id'] ?? '') !== $verifyTask) {
            return ['state' => 'old'];
        }
        $gates = self::safe(array_map(static fn ($g) => array_values(array_filter((array) (((array) $g)['items'] ?? []), 'is_array')), (array) ($kept['gates'] ?? [])));

        // 有数量却一条都没拿到，说明回的东西不对，不能让人以为没问题
        return array_filter($gates) === [] ? ['state' => 'unavailable'] : ['state' => 'ok', 'gates' => $gates];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $gates
     * @return array<string, list<array<string, ?string>>>
     */
    public static function safe(array $gates): array
    {
        $hits = [];
        foreach ($gates as $items) {
            foreach ($items as $i) {
                $v = trim((string) (is_scalar($i['value'] ?? null) ? $i['value'] : ''));
                if (mb_strlen($v) >= (ctype_digit($v) ? 5 : 2)) {
                    $hits[$v] = true;
                }
            }
        }
        $hits = array_map('strval', array_keys($hits));
        usort($hits, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $out = [];
        foreach ($gates as $gate => $items) {
            if (! preg_match('/^G\d$/', (string) $gate)) {
                continue;
            }
            $out[$gate] = array_map(static function (array $i) use ($hits): array {
                $str = static fn (string $k): string => is_scalar($i[$k] ?? null) ? (string) $i[$k] : '';
                $code = preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $str('code')) ? $str('code') : 'OTHER';
                $path = $str('path');
                if ($path === '' && preg_match('/（(\$[^（）]*)）$/u', $str('msg'), $m)) { // G1 把位置拼在话的最后
                    $path = $m[1];
                }
                $what = str_replace('（夹在字符串里）', '', $str('what'));

                return ['level' => in_array($str('level'), ['error', 'info'], true) ? $str('level') : 'warning', 'code' => $code,
                    'ref' => self::clean($str('ref') !== '' ? $str('ref') : $str('object'), $hits, 80), 'file' => self::clean($str('file'), $hits, 120), 'path' => self::clean($path, $hits, 200),
                    'msg' => in_array($what, self::WHAT, true) ? $what : (self::SAY[$code] ?? null)];
            }, array_values($items));
        }

        return $out;
    }

    /** 位置里也可能夹着原文（拿手机号、姓名当字段名）：命中过的、像号码、像邮箱、像一长串密钥的都盖掉 */
    private static function clean(string $s, array $hits, int $max): ?string
    {
        if ($s === '') {
            return null;
        }
        foreach ($hits as $h) {
            $s = (string) preg_replace('/'.preg_quote($h, '/').'/iu', '…', $s);
        }
        $s = (string) preg_replace(['/[^\s.:\/#$]+@[^\s\/#$]+/u', '/\d{7,}/', '/(?=[A-Za-z0-9\-]*\d)(?=[A-Za-z0-9\-]*[A-Za-z])[A-Za-z0-9\-]{16,}/'], '…', $s);

        return mb_substr($s, 0, $max);
    }
}
