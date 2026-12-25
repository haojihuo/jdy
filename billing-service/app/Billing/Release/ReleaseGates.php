<?php

namespace App\Billing\Release;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Jdy2\Release\Site;
use Throwable;

/**
 * 冻结和彻底清除各自的前提（契约 67 §9、§17.2）。任何一条不满足，程序就不放行，批次也批不下来。没有「跳过」的参数。
 */
class ReleaseGates
{
    /** 清除程序本身（三期）做好并测过才改成 true */
    private const PURGE_PROGRAM_READY = false;

    /** 整包导出 2026-12-24 做好并测过（契约 67 §18.7）：冻结后普通导出也被挡，没有它客户就拿不到自己的数据 */
    private const EXPORT_READY = true;

    /** 官网、地图、AI 报告和资料、公众号文章、AI 写程序做的系统（hardsys）都能导出了才改成 true（契约 67 §18.11）；改成 true 后还要再过 30 天才能清除第一家，这条规则和它一起做 */
    private const EXPORT_SITE_DOCS = true;

    /** 看板、流程设计、二维码、数据流结果表也能导出了才改成 true，同上 */
    private const EXPORT_LISTS = true;

    /** 两条都变成 true 之后，客户手里的旧包缺这几样，要留出时间让他们重新导出 */
    public const EXPORT_WAIT_DAYS = 30;

    /** 回执最旧多少小时 */
    private const FRESH_HOURS = 26;

    /** 每个环境必须备份到的目录，写死；回执里少一个就不放行。名字 = 机器.目录 */
    public const FILE_SETS = [
        Site::DEV => ['dev.oss', 'dev.ai', 'dev.page', 'dev.partner', 'dev.survey', 'dev.docgen', 'dev.weboffice', 'dev.installer', 'dev.site'],
        Site::PROD => ['app6.oss', 'app7.oss', 'data9.oss', 'data9.ai', 'data9.page', 'data9.partner', 'data9.survey', 'data9.docgen', 'data9.weboffice', 'data9.installer', 'data9.site'],
    ];

    /** @return list<array{code: string, label: string, ok: bool, detail: string}> */
    public function all(): array
    {
        $site = Switches::site();
        [$files, $db] = $this->backup($site);
        $row = self::row(...);

        return [
            $row('SITE', '认得出运行环境', $site === null ? '没有配置，或和本机地址对不上' : null),
            $row('PURGE_PROGRAM', '清除程序已做好并测过', self::PURGE_PROGRAM_READY ? null : '还没做好（第三期）'),
            $row('PURGE_SWITCH', '清除开关已打开', Switches::purge() ? null : '开关关着'),
            $row('FILE_BACKUP', '上传文件有备份', $files),
            $row('DB_BACKUP', '今天的数据库备份成功', $db),
            $row('SMS_READY', '短信模板已报备', config('release.sms_ready') ? null : '还没报备'),
            $row('GW_HOLD', '网关停用闸门已打开', $this->gatewayHold()),
            $row('EXPORT_SITE_DOCS', '官网、地图、AI 报告和资料、公众号文章、AI 写程序做的系统已能导出', self::EXPORT_SITE_DOCS ? null : '还没做好'),
            $row('EXPORT_LISTS', '看板、流程设计、二维码、数据流结果表已能导出', self::EXPORT_LISTS ? null : '还没做好'),
            $row('EXPORT_WAIT', '导出内容补齐后满 '.self::EXPORT_WAIT_DAYS.' 天', $this->exportWait()),
        ];
    }

    /** 停用（冻结）的前提 @return list<array{code: string, label: string, ok: bool, detail: string}> */
    public function freeze(): array
    {
        [$gate, $link] = $this->gateways();

        return [
            self::row('SITE', '认得出运行环境', Switches::site() === null ? '没有配置，或和本机地址对不上' : null),
            self::row('FREEZE_SWITCH', '停用开关已打开', Switches::freeze() ? null : '开关关着'),
            self::row('EXPORT_READY', '整包导出已做好，程序在跑', $this->exportWhy()),
            self::row('GW_HOLD', '网关停用闸门已打开', $gate),
            self::row('LINK_HOLD', '停用企业的附件网址不再签', $link),
            self::row('WORKFLOW_HOLD', '审批服务问得到哪家停用了', $this->workflowHold()),
            self::row('SMS_READY', '到期提醒的短信模板已报备', config('release.sms_ready') ? null : '还没报备'),
            self::row('VERIFY_SMS', '导出要用的验证码短信发得出去', $this->verifySms()),
        ];
    }

    /** @return list<string> 清除不满足的原因 */
    public function missing(): array
    {
        return self::reasons($this->all());
    }

    /** @return list<string> 停用不满足的原因 */
    public function freezeMissing(): array
    {
        return self::reasons($this->freeze());
    }

    /** @return string|null 停用闸门没开的原因；null = 都开着 */
    public function gatewayHold(): ?string
    {
        return $this->gateways()[0];
    }

    /**
     * 每次都现问，不缓存。所有网关明确回 gate = on 才算闸门开着；明确回 link_hold = true 才算停用企业的附件网址不再签（契约 78）。
     * 问不到、看不懂、缺字段、有一台不是，都算没有。每台都问完，两样各说各的原因。
     *
     * @return array{?string, ?string} [闸门没开的原因, 附件网址那条不满足的原因]
     */
    public function gateways(): array
    {
        $urls = (array) config('release.gateway_urls');
        $token = (string) config('billing.internal_token');
        if ($urls === [] || $token === '') {
            return ['没有配置网关地址或口令', '没有配置网关地址或口令'];
        }
        $why = [null, null];
        foreach (array_values($urls) as $i => $url) {
            try {
                $r = Http::connectTimeout(1)->timeout(3)->withoutRedirecting()->acceptJson()->withHeaders(['X-Billing-Internal-Token' => $token])
                    ->get(rtrim((string) $url, '/').'/api/v1/internal/jdy2/company-hold');
                [$gate, $link] = $r->status() === 200 ? [$r->json('data.gate'), $r->json('data.link_hold')] : [null, null];
            } catch (Throwable) {
                $gate = $link = null;
            }
            if ($gate !== 'on') {
                $why[0] ??= '第 '.($i + 1).' 个网关'.($gate === 'off' ? '没有打开' : '没有问到');
            }
            if ($link !== true) {
                $why[1] ??= '第 '.($i + 1).' 个网关'.($link === false ? '还会签' : '没有问到');
            }
        }

        return $why;
    }

    /** 整包导出这个功能现在有没有（程序做好了，也配了放哪里） */
    public function exportOpen(): bool
    {
        return $this->exportReady() && (string) config('release.export.dir') !== '';
    }

    /** 停用后客户只能靠整包导出拿数据，所以不只看「写好了」，还要看它真的在跑 */
    private function exportWhy(): ?string
    {
        if (! $this->exportReady()) {
            return '还没做好；停用后客户会拿不到自己的数据';
        }
        if (! $this->exportOpen()) {
            return '没有配置导出目录';
        }
        $seen = DB::table('rel_runtime')->where('id', 1)->value('export_seen_at');

        return $seen !== null && Day::at($seen)->gt(Day::now()->subMinutes(30)) ? null : '导出程序最近 30 分钟没有跑过';
    }

    /** 清除前必须能导出的，是不是都能导出了 */
    public function exportFull(): bool
    {
        return self::EXPORT_SITE_DOCS && self::EXPORT_LISTS;
    }

    /** 从程序第一次发现「都能导出了」那天算起；没记到、记的是将来，都当没满 */
    private function exportWait(): ?string
    {
        if (! $this->exportFull()) {
            return '还没补齐';
        }
        $at = DB::table('rel_runtime')->where('id', 1)->value('export_full_at');
        if ($at === null) {
            return '没有记到补齐的日期';
        }
        $left = (int) ceil(Day::now()->diffInDays(Day::at($at)->addDays(self::EXPORT_WAIT_DAYS), false));

        return $left <= 0 ? null : '还差 '.$left.' 天';
    }

    /** 审批的限时扫描每 5 分钟会来问每一家。没来问 = 地址或口令没配好，停用以后审批会照样催办、照样超时自动通过 */
    private function workflowHold(): ?string
    {
        $seen = DB::table('rel_runtime')->where('id', 1)->value('hold_seen_at');

        return $seen !== null && Day::at($seen)->gt(Day::now()->subMinutes(30)) ? null : '审批服务最近 30 分钟没有来问过';
    }

    /** 每次都现问；没配、问不到、看不懂都算没好 */
    private function verifySms(): ?string
    {
        $url = (string) config('release.verify_url');
        $token = (string) config('billing.internal_service_token');
        if ($url === '' || $token === '') {
            return '没有配置查询地址或口令';
        }
        try {
            $r = Http::connectTimeout(1)->timeout(3)->withoutRedirecting()->acceptJson()->withHeaders(['X-Internal-Service-Token' => $token, 'X-Service-Name' => 'billing-service'])
                ->get(rtrim($url, '/').'/api/v1/internal/jdy2/release-export/ready');
            $ready = $r->status() === 200 ? $r->json('data.ready') : null;
        } catch (Throwable) {
            $ready = null;
        }

        return $ready === true ? null : ($ready === false ? '短信通道没开，或最近没有成功发出过' : '没有问到');
    }

    protected function exportReady(): bool
    {
        return self::EXPORT_READY;
    }

    /** @return array{code: string, label: string, ok: bool, detail: string} */
    private static function row(string $code, string $label, ?string $why): array
    {
        return ['code' => $code, 'label' => $label, 'ok' => $why === null, 'detail' => $why ?? ''];
    }

    /** @param list<array{code: string, label: string, ok: bool, detail: string}> $gates @return list<string> */
    private static function reasons(array $gates): array
    {
        return array_values(array_map(static fn (array $g): string => $g['label'].'：'.$g['detail'], array_filter($gates, static fn (array $g): bool => ! $g['ok'])));
    }

    /** @return array{?string, ?string} [文件备份的问题, 数据库备份的问题]，null = 没问题 */
    private function backup(?string $site): array
    {
        if ($site === null) {
            return ['认不出环境，不能核对', '认不出环境，不能核对'];
        }
        $path = (string) config('release.backup_receipt');
        if ($path === '' || ! is_file($path)) {
            return ['没有备份回执', '没有备份回执'];
        }
        try {
            $r = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['备份回执读不懂', '备份回执读不懂'];
        }
        if (! is_array($r) || ($r['site'] ?? null) !== $site) {
            return ['备份回执不是这个环境的', '备份回执不是这个环境的'];
        }

        return [$this->files($r, $site), $this->db($r)];
    }

    /** @param array<string, mixed> $r */
    private function files(array $r, string $site): ?string
    {
        $old = $this->stale($r['files_finished_at'] ?? null);
        if ($old !== null) {
            return $old;
        }
        foreach (self::FILE_SETS[$site] as $k) {
            $f = $r['files'][$k] ?? null;
            if (! is_array($f) || ($f['verified'] ?? null) !== true
                || ! is_int($f['src_files'] ?? null) || ! is_int($f['dst_files'] ?? null) || ! is_int($f['src_bytes'] ?? null) || ! is_int($f['dst_bytes'] ?? null)
                || $f['dst_files'] < $f['src_files'] || $f['dst_bytes'] < $f['src_bytes']) {
                return '「'.$k.'」没有备份好或没有核对过';
            }
        }

        return null;
    }

    /** @param array<string, mixed> $r */
    private function db(array $r): ?string
    {
        if (($r['db']['ok'] ?? null) !== true) {
            return '最近一次没有成功';
        }
        try {
            $at = $r['db']['finished_at'] ?? null;

            return is_string($at) && Day::of(new \DateTimeImmutable($at)) === Day::today() && $this->stale($at) === null ? null : '今天还没有备份';
        } catch (Throwable) {
            return '备份时间读不懂';
        }
    }

    private function stale(mixed $at): ?string
    {
        try {
            $t = is_string($at) && $at !== '' ? new \DateTimeImmutable($at) : null;
        } catch (Throwable) {
            $t = null;
        }
        if ($t === null) {
            return '没有备份完成时间';
        }
        $age = now()->getTimestamp() - $t->getTimestamp();

        return $age < -300 || $age > self::FRESH_HOURS * 3600 ? '最近一次备份不在 '.self::FRESH_HOURS.' 小时内' : null;
    }
}
