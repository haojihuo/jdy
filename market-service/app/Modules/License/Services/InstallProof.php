<?php

namespace App\Modules\License\Services;

use App\Modules\Core\Services\InstallerClient;
use App\Modules\Refund\Services\FirstInstalls;
use App\Modules\Refund\Services\RefundPrep;
use App\Modules\Refund\Services\RefundSwitches;
use App\Modules\Refund\Services\Unavailable;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 按「安装失败」退款前的核对：一行一行去问安装服务，不只看订单行上写的状态。
 *   装成功过（哪怕后来卸载、重装失败）→ 不能退；还在装 → 等结果；没装过 → 不算失败；
 *   查不到、查询失败、回的内容认不出 → 一律不受理，提示联系客服（不能当成失败）。
 * 只装上一部分（partial）算没装成功。组合里每个子项按自己的授权单独看。
 * 不改订单、不改授权，也不动安装服务；只在发现装成功过时补一条首次安装记录。提交时（售后 / 自动退款）、billing 批准时和打款前各用一次。
 */
final class InstallProof
{
    public const SUCCEEDED = 'INSTALL_SUCCEEDED';

    public const UNVERIFIED = 'INSTALL_UNVERIFIED';

    public const NOT_FAILED = 'AFTERSALE_NOT_ALLOWED';

    /** 按「商品装不了」退，但现在又能装了 */
    public const AVAILABLE = 'INSTALL_AVAILABLE';

    private const RUNNING = ['PENDING', 'RUNNING', 'COMPENSATING'];

    private const FAILED = ['FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE', 'CANCELLED'];

    private const KINDS = 'install,bundle_install,repair,upgrade,upgrade_rollback';

    /** 一个授权最多翻多少个任务；超过就转人工，不猜 */
    private const MAX_TASKS = 100;

    private const MAX_DETAILS = 20;

    /** @var array<string, array> 一次核对里问过的任务详情（组合几行共用一个任务） */
    private array $details = [];

    public function __construct(private readonly InstallerClient $installer) {}

    /**
     * 全部核对通过才返回（行号 => 核对时的订单行），有一行不符合就抛错，data 里说明哪几行不行、哪几行可以。
     *
     * @param  list<int>  $nos
     * @return array<int, object>
     */
    public function assertFailed(int $orderId, array $nos): array
    {
        return $this->check($orderId, $nos, fn ($l, $all) => $this->verdict($l, $all), '安装失败');
    }

    /**
     * 付了钱没装成过、商品又装不了了（Unavailable）：安装记录照样逐行核对，没点过安装也算。返回和报错同上。
     * $submitted：客户已经在装不了的时候申请了。之后商品恢复也照退，只再查有没有装成功。
     *
     * @param  list<int>  $nos
     * @return array<int, object>
     */
    public function assertUnavailable(int $orderId, array $nos, bool $submitted = false): array
    {
        return $this->check($orderId, $nos, fn ($l, $all) => $this->unavailable($l, $all, $submitted), '商品无法安装');
    }

    /**
     * 「平台让客户装不了」现在能不能自己申请退款。通知客户时用它决定写「申请售后」还是「联系客服」（方法名别改，应用市场管理在调）。
     * 程序换了、表还没建好的那一会儿也算不能。
     */
    public static function refundsBlocked(): bool
    {
        try {
            return RefundSwitches::on('unavailable') && Schema::hasTable('lic_first_installs') && Schema::hasColumn('mkt_refunds', 'phase');
        } catch (Throwable) {
            return false;
        }
    }

    private function check(int $orderId, array $nos, callable $verdict, string $name): array
    {
        $this->details = [];
        $all = DB::table('mkt_order_lines')->where('order_id', $orderId)->orderBy('line_no')->get()->keyBy('line_no');
        $ok = [];
        $bad = [];
        foreach ($nos as $no) {
            $l = $all[$no] ?? null;
            [$code, $msg] = $l === null ? [self::UNVERIFIED, '订单里没有这一项'] : $verdict($l, $all);
            if ($code === null) {
                $ok[$no] = $l;
            } else {
                $bad[] = ['line_no' => $no, 'code' => $code, 'message' => '第 '.$no.' 项'.($l !== null ? '「'.$l->title.'」' : '').$msg];
            }
        }
        if ($bad === [] && $ok !== []) {
            return $ok;
        }
        $codes = array_column($bad, 'code');
        $code = in_array(self::SUCCEEDED, $codes, true) ? self::SUCCEEDED : (in_array(self::UNVERIFIED, $codes, true) ? self::UNVERIFIED : (in_array(self::AVAILABLE, $codes, true) ? self::AVAILABLE : self::NOT_FAILED));
        $text = implode('；', array_column(array_slice($bad, 0, 3), 'message')).(count($bad) > 3 ? '；另有 '.(count($bad) - 3).' 项' : '');
        $text = $text === '' ? '没有可以核对的商品' : $text;
        if ($ok !== []) {
            $text .= '。只有第 '.implode('、', array_keys($ok)).' 项可以按'.$name.'退款，请单独选择';
        }
        throw new MarketException($code, $text, 409, ['blocked_lines' => $bad, 'eligible_lines' => array_keys($ok)]);
    }

    /** @return array{0: ?string, 1: string} [错误码（null = 装不了、也确实没装成功过）, 说明] */
    private function unavailable(object $l, $all, bool $submitted): array
    {
        try {
            if (! RefundPrep::ownsWholeLicense($l)) {
                return [self::NOT_FAILED, '不是要安装的应用，不能按商品无法安装退款'];
            }
            $done = fn ($x) => FirstInstalls::at((int) $x->license_id) !== null || $this->locallyInstalled($x);
            if ($done($l)) {
                return $this->installed();
            }
            if (! $submitted && app(Unavailable::class)->why($l, $all, fn ($x) => ! $done($x)) === null) {
                return [self::AVAILABLE, '现在可以安装，不能按商品无法安装退款。请先安装，装不上再按安装失败申请'];
            }
            if (! in_array($l->status, ['PENDING', 'TO_INSTALL', 'BLOCKED', 'INSTALL_FAILED', 'INSTALLING'], true)) {
                return [self::NOT_FAILED, '现在的状态不能申请退款'];
            }

            return $this->own($l, true);
        } catch (Throwable $e) {
            return $this->failedToAsk($l, $e);
        }
    }

    /** @return array{0: ?string, 1: string} [错误码（null = 确实没装成功）, 说明] */
    private function verdict(object $l, $all): array
    {
        try {
            $deps = [];
            for ($cur = $l; in_array($cur->status, ['BLOCKED', 'PENDING'], true) && $cur->depends_on_line_no !== null; $cur = $next) {
                $next = $all[(int) $cur->depends_on_line_no] ?? null;
                if ($next === null || isset($deps[(int) $next->line_no])) {
                    return $this->unknown('依赖关系对不上');
                }
                $deps[(int) $next->line_no] = $next;
            }
            foreach ([$l, ...array_values($deps)] as $x) { // 被前一项拖住的：自己没装过，前一项又确实失败，才一起退
                [$code, $msg] = $this->own($x, $x->line_no !== $l->line_no && in_array($x->status, ['BLOCKED', 'PENDING'], true) || ($x->line_no === $l->line_no && $deps !== []));
                if ($code !== null) {
                    return [$code, $x->line_no === $l->line_no ? $msg : '要等第 '.$x->line_no.' 项，而第 '.$x->line_no.' 项'.$msg];
                }
            }

            return [null, ''];
        } catch (Throwable $e) {
            return $this->failedToAsk($l, $e);
        }
    }

    private function failedToAsk(object $l, Throwable $e): array
    {
        Log::warning('market.install_proof_failed', ['line' => $l->id, 'code' => $e instanceof MarketException ? $e->errorCode : $e::class, 'error' => mb_substr($e->getMessage(), 0, 300)]);

        return [self::UNVERIFIED, '现在查不到安装记录，这次没有受理，请过几分钟再试；一直不行请联系平台客服'];
    }

    /** @return array{0: ?string, 1: string} */
    private function own(object $l, bool $waiting): array
    {
        if (FirstInstalls::at((int) $l->license_id) !== null || $this->locallyInstalled($l)) {
            return $this->installed();
        }
        if ($l->status === 'INSTALLING') {
            return [self::NOT_FAILED, '正在安装，等有了结果再申请'];
        }
        if ($l->status !== 'INSTALL_FAILED' && ! $waiting) {
            return [self::NOT_FAILED, '不是安装失败，不能按安装失败退款'];
        }
        $task = (string) ($l->task_id ?? '');
        $lid = (int) ($l->license_id ?? 0);
        if ($lid > 0) {
            $r = $this->fromInstaller($l, $lid, $task);
            if ($r !== null) {
                return $r;
            }
        } elseif ($task !== '') {
            return $this->unknown('有安装任务却没有授权');
        }
        if ($task === '' && ! $waiting && ! DB::table('mkt_order_logs')->where('order_no', $l->order_no)->where('line_no', $l->line_no)->where('to', 'INSTALL_FAILED')->exists()) {
            return $this->unknown('没有安装任务，也没有开通失败的记录');
        }

        return [null, ''];
    }

    private function locallyInstalled(object $l): bool
    {
        return $l->installed_at !== null || in_array($l->status, ['DELIVERED', 'COMPLETED'], true)
            || DB::table('mkt_order_logs')->where('order_no', $l->order_no)->where('line_no', $l->line_no)->whereIn('to', ['DELIVERED', 'COMPLETED'])->exists()
            || ($l->license_id && DB::table('lic_installations')->where('license_id', $l->license_id)->where(fn ($q) => $q->whereNotNull('installed_at')->orWhere('state', 'ACTIVE'))->exists());
    }

    /** 安装服务那边的实例和任务；null = 查清楚了，没有装成功过 */
    private function fromInstaller(object $l, int $lid, string $task): ?array
    {
        $company = (int) $l->company_id;
        $mine = RefundPrep::cleaned((string) $l->order_no);
        foreach ($this->items($this->installer->installations($company, $lid)) as $i) {
            if ((int) ($i['company_id'] ?? 0) !== $company || (int) ($i['license_id'] ?? 0) !== $lid) {
                return $this->unknown('安装记录和订单对不上');
            }
            if (isset($mine[(string) ($i['installation_id'] ?? $i['id'] ?? '')])) {
                continue; // 退款流程自己卸掉的残留：卸之前核对过没有装成功
            }
            switch ((string) ($i['status'] ?? '')) {
                case 'ACTIVE':
                    return $this->succeeded($lid, (string) ($i['installation_id'] ?? $i['id'] ?? ''));
                case 'INSTALLING':
                    return [self::NOT_FAILED, '正在安装，等有了结果再申请'];
                case 'PARTIAL':
                case 'FAILED':
                case 'ROLLED_BACK':
                    break;
                default: // 已卸载、已暂停、新出现的状态：看不出当初装没装成
                    return $this->unknown('有安装记录，但看不出当初有没有装成功');
            }
        }
        // 组合是一个任务装几个，记在组合自己的授权上
        $parent = (int) (DB::table('lic_licenses')->where('id', $lid)->value('parent_license_id') ?? 0);
        $ids = $task !== '' ? [$task => true] : [];
        foreach (array_filter([$lid, $parent]) as $owner) {
            $d = $this->installer->tasks(['company_id' => $company, 'license_id' => $owner, 'task_type' => self::KINDS, 'per_page' => self::MAX_TASKS]);
            $rows = $this->items($d);
            if (! is_numeric($d['total'] ?? null) || (int) $d['total'] > count($rows)) {
                return $this->unknown('安装任务没有查全');
            }
            foreach ($rows as $t) {
                $st = (string) ($t['status'] ?? '');
                if ((int) ($t['company_id'] ?? 0) !== $company || (int) ($t['license_id'] ?? 0) !== $owner || empty($t['task_id'])) {
                    return $this->unknown('安装任务和订单对不上');
                }
                if (in_array($st, self::RUNNING, true)) {
                    return [self::NOT_FAILED, '正在安装，等有了结果再申请'];
                }
                if (! in_array($st, self::FAILED, true)) {
                    $ids[(string) $t['task_id']] ??= false; // 完成的要看明细：是全装好了，还是只装上一部分
                }
            }
        }
        if (count($ids) > self::MAX_DETAILS) {
            return $this->unknown('安装任务太多，要人工核对');
        }
        foreach ($ids as $id => $current) {
            $r = $this->fromTask((string) $id, (bool) $current, $company, $lid, $parent);
            if ($r !== null) {
                return $r;
            }
        }

        return null;
    }

    private function fromTask(string $id, bool $current, int $company, int $lid, int $parent): ?array
    {
        $t = $this->details[$id] ??= $this->installer->task($id);
        $st = (string) ($t['status'] ?? '');
        $kind = (string) ($t['task_type'] ?? '');
        $owner = (int) ($t['license_id'] ?? 0);
        if ((string) ($t['task_id'] ?? '') !== $id || (int) ($t['company_id'] ?? 0) !== $company || ! in_array($kind, explode(',', self::KINDS), true) || ! in_array($owner, array_filter([$lid, $parent]), true)) {
            return $this->unknown('安装任务和订单对不上');
        }
        if (in_array($st, self::RUNNING, true)) {
            return [self::NOT_FAILED, '正在安装，等有了结果再申请'];
        }
        if (in_array($st, self::FAILED, true)) {
            return null;
        }
        $outcome = (string) (((array) ($t['result'] ?? []))['outcome'] ?? '');
        if ($st !== 'SUCCEEDED') {
            return $this->unknown('安装任务的状态认不出');
        }
        if ($kind === 'bundle_install') {
            foreach ((array) ($t['children'] ?? []) as $c) {
                if ((int) ($c['license_id'] ?? 0) !== $lid) {
                    continue;
                }

                return match ((string) ($c['status'] ?? '')) {
                    'succeeded' => $this->succeeded($lid, null, $id),
                    'partial', 'failed', 'skipped', 'rolled_back', 'rollback_incomplete' => null,
                    default => $this->unknown('安装任务的结果认不出'),
                };
            }

            return $current ? $this->unknown('组合安装的结果里没有这一项') : null; // 重试时只装剩下的，别的任务里没有它是正常的
        }
        if ($owner !== $lid) {
            return $current ? $this->unknown('安装任务和订单对不上') : null;
        }

        return match (true) {
            $outcome === 'succeeded' => $this->succeeded($lid, null, $id),
            $outcome === 'partial' && in_array($kind, ['install', 'repair'], true) => null,
            default => $this->unknown('安装任务的结果认不出'),
        };
    }

    /** @return list<array> */
    private function items(array $d): array
    {
        if (! isset($d['items']) || ! is_array($d['items'])) {
            throw new MarketException(self::UNVERIFIED, '安装服务回的内容不完整', 409);
        }

        return array_map(static fn ($x) => (array) $x, array_values($d['items']));
    }

    /** 安装服务说装成功过、我们这边没记到：补记下来，以后卸载、重装都不会变 */
    private function succeeded(int $lid, ?string $iid, ?string $task = null): array
    {
        FirstInstalls::record($lid, 'PROOF', $iid, $task);

        return $this->installed();
    }

    private function installed(): array
    {
        return [self::SUCCEEDED, '已经安装成功过，不能按安装失败退款'];
    }

    private function unknown(string $why): array
    {
        return [self::UNVERIFIED, $why.'，这次没有受理，请联系平台客服'];
    }
}
