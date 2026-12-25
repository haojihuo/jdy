<?php

namespace App\Modules\Refund\Services;

use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\Notifier;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\Licenses;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 退款前的准备（契约 69 §3）：停用授权 → 卸载干净 → 才许退钱；驳回就把授权恢复。
 *   HELD 已停用 → CLEANING 卸载中 → CLEAN 干净了 / CLEAN_BLOCKED 卸不干净（等平台） ；RELEASED 已恢复
 * 每一步先记进 mkt_refunds.prep 再动手，断在哪一步都能由 sweep() 接着做；卸载任务的幂等键带次数，重复发只算一次。
 * 「授权强制拦截」开关没开也不怕：没确认卸载干净，billing 就拿不到放行，钱退不出去。
 */
final class RefundPrep
{
    public const ACTIVE = ['HELD', 'CLEANING', 'CLEAN_BLOCKED', 'CLEAN'];

    /** 没装成功过的几类：提交后马上卸载剩下的碎片，不用等财务先点批准 */
    public const NEVER_INSTALLED = ['install_failed', 'unavailable', 'unused', 'bundle_partial'];

    private const MAX_TRIES = 5;

    private const MONEY = '钱还没有退，也没有丢，卸干净、批准以后才会退';

    private const TO_BALANCE = '钱还没有退，也没有丢：应用卸载干净、平台批准以后，会退到企业余额。';

    /**
     * 客户在「系统配置 → 已关闭」里看不看得到「删除系统」按钮。看不到（false）就不能叫客户自己去删系统。
     * 跟着电脑端 system-close-model.ts 的 SHOW_SYSTEM_DELETE 走：按钮放出来时，两处一起改成 true，下面 keptWords() 会换回原来的说法。
     */
    public const DELETE_SHOWN = false;

    /** 安装服务还没动手就停下的：等客户处理，不算卸载失败的次数 */
    private const WAITING = ['HAS_DATA', 'HAS_BUILT', 'COUNT_FAILED', 'NO_OPERATOR', 'STATUS_UNKNOWN', 'REOPEN_FAILED'];

    /** 自己再试最多几天，过了就停下等人点；多少小时没好就进平台待办 */
    private const RETRY_DAYS = 7;

    private const TODO_HOURS = 24;

    /** 卸载任务停在这几种，一样东西都没删（安装服务 UninstallHandler::stopped） */
    private const UNTOUCHED = ['HAS_DATA', 'HAS_BUILT', 'COUNT_FAILED', 'NO_OPERATOR', 'STATUS_UNKNOWN', 'REOPEN_FAILED', 'CLOSE_FAILED'];

    private const CLOSED = 'market.forms.closed';

    private const CUT = 'market.forms.cut';

    private const PAGE = '/platform-manage/billing-settlements?tab=refunds';

    private const RUNNING = ['PENDING', 'RUNNING', 'COMPENSATING'];

    /** 这几种不用再卸；FAILED = 回滚过但没撤干净，没撤掉的都在残留里，由 residuals() 把关 */
    private const GONE = ['UNINSTALLED', 'ROLLED_BACK', 'FAILED'];

    public function __construct(private readonly InstallerClient $installer, private readonly Licenses $licenses, private readonly Installations $installations) {}

    /** 建退款单时用：这笔退款要不要先卸载（安装类商品、整行退、收授权） */
    public function needed(object $order, array $plan): bool
    {
        return $this->targets((string) $order->order_no, $plan) !== [];
    }

    /**
     * 这一行退掉时，是不是整份授权一起收、整个应用一起卸。只有「买应用」这种行才是；
     * 续费、官网素材、以后按功能拆开卖的行（方案 71），各自的 LineFulfiller::onRefund 只收自己那一部分，不能动整份授权。
     */
    public static function ownsWholeLicense(object $line): bool
    {
        return $line->fulfill_type === 'INSTALL';
    }

    /** @return list<int> 要停用、卸载的授权 */
    private function targets(string $orderNo, array $plan): array
    {
        $ids = [];
        foreach ($plan as $p) {
            $l = DB::table('mkt_order_lines')->where('order_no', $orderNo)->where('line_no', (int) $p['line_no'])->first();
            if ($l === null || ! self::ownsWholeLicense($l) || ! ($p['revoke'] ?? true) || ! ($p['uninstall'] ?? true)) {
                continue;
            }
            if (empty($p['returned']) && (int) $p['amount_cents'] + (int) $l->refunded_cents < (int) $l->pay_cents) {
                continue; // 只退一部分钱，应用照样能用
            }
            // 授权发了、行上还没来得及记就失败的，按来源找回来
            $lid = (int) ($l->license_id ?: DB::table('lic_licenses')->where('order_line_id', $l->id)->where('company_id', $l->company_id)->value('id'));
            $lid > 0 && $ids[$lid] = true;
        }

        return array_keys($ids);
    }

    /** 停用授权。$auto：不用等财务先点批准，马上开始卸载 */
    public function hold(int $refundId, bool $auto): void
    {
        DB::transaction(function () use ($refundId, $auto) {
            $r = DB::table('mkt_refunds')->where('id', $refundId)->lockForUpdate()->first();
            if ($r === null || in_array($r->phase, self::ACTIVE, true) && ! empty($this->prep($r)['licenses']) || in_array($r->status, ['SUCCESS', 'REJECTED'], true)) {
                return;
            }
            $prep = ['auto' => $auto, 'licenses' => [], 'installs' => [], 'cleaned' => $this->prep($r)['cleaned'], 'blocked' => null, 'held_at' => Clock::ts()];
            foreach ($this->targets((string) $r->order_no, Clock::decode($r->lines)) as $lid) {
                $l = DB::table('lic_licenses')->where('id', $lid)->lockForUpdate()->first();
                if ($l === null) {
                    continue;
                }
                $held = in_array($l->state, Licenses::RUNNABLE, true);
                $held && $this->licenses->setState($l, 'SUSPENDED', '退款处理中，暂停使用（'.$r->refund_key.'）');
                $prep['licenses'][$lid] = ['from' => $l->state, 'held' => $held, 'cas' => (int) $l->cas + ($held ? 1 : 0)];
            }
            DB::table('mkt_refunds')->where('id', $r->id)->update(['phase' => 'HELD', 'prep' => json_encode($prep, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        });
    }

    /** billing 批准前、动钱前来问：准备好了才返回；没好就抛 409，并且保证卸载已经开始 */
    public function assertReady(object $r): ?string
    {
        if ($r->phase === null) {
            $order = DB::table('mkt_orders')->where('order_no', $r->order_no)->first() ?? throw MarketException::orderNotFound();
            if (! $this->needed($order, Clock::decode($r->lines))) {
                return null; // 人工服务、只退一部分钱：没有要卸载的
            }
            $this->hold((int) $r->id, true); // 改规则以前建的单：现场补
            $r = $this->find((int) $r->id);
        }
        if ($r->phase === 'RELEASED') {
            throw new MarketException('REFUND_RELEASED', '这笔退款已经撤销，授权已恢复，不能再批准', 409);
        }
        if ($r->phase === 'HELD') { // 装成功过的：财务点了批准才开始删客户的东西
            $prep = $this->prep($r);
            $prep['auto'] = true;
            DB::table('mkt_refunds')->where('id', $r->id)->where('phase', 'HELD')->update(['prep' => json_encode($prep, JSON_UNESCAPED_UNICODE)]);
        }
        // CLEAN 也再问一次安装服务：批准和打款之间不能又冒出一个在用的实例
        $r = $this->advance((int) $r->id, true);
        if ($r->phase !== 'CLEAN') {
            $why = $this->prep($r)['blocked'] ?? null;
            throw new MarketException('REFUND_PREPARING', $r->phase === 'CLEAN_BLOCKED' ? '应用没有卸载干净，要先处理：'.($why ?: '请看卸载进度') : ($why ? '还不能退：'.$why : '应用正在卸载，卸完请再批一次'), 409, ['phase' => $r->phase]);
        }

        return 'CLEAN';
    }

    /** 往前推一步（能推几步推几步）。同一笔同时只有一个在推 */
    public function advance(int $refundId, bool $recheck = false): object
    {
        $lock = Cache::lock('mkt:refund-prep:'.$refundId, 120);
        if (! $lock->get()) {
            $r = $this->find($refundId);
            if ($r->phase === 'CLEAN' && $recheck) { // 有人正在查，这次的「干净」没有亲自确认过，不能放行
                throw new MarketException('REFUND_PREPARING', '正在核对卸载结果，请稍后再批', 409, ['phase' => 'CLEANING']);
            }

            return $r;
        }
        try {
            $r = $this->find($refundId);
            if (! in_array($r->phase, self::ACTIVE, true) || in_array($r->status, ['SUCCESS', 'REJECTED'], true)) {
                return $r;
            }
            $prep = $this->prep($r);
            if (($prep['licenses'] ?? []) === [] && $this->targets((string) $r->order_no, Clock::decode($r->lines)) !== []) {
                $this->hold($refundId, (bool) ($prep['auto'] ?? false));
                $prep = $this->prep($r = $this->find($refundId));
            }
            if (empty($prep['auto']) || ($r->phase === 'CLEAN' && ! $recheck)) {
                return $r;
            }
            try {
                [$phase, $prep] = $this->clean($r, $prep);
            } catch (Throwable $e) { // 安装服务不通：什么都不认定，下次再来
                Log::warning('market.refund_prep_failed', ['refund_id' => $refundId, 'code' => $e instanceof MarketException ? $e->errorCode : $e::class, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                [$phase, $prep] = ['CLEANING', $this->prep($this->find($refundId))];
                $prep['blocked'] = '现在联系不上安装服务，稍后自动再试';
                $prep['stuck'] = 'INSTALLER_DOWN';
            }
            if ($phase === 'CLEAN_BLOCKED' && $this->gaveUp($prep)) {
                $prep['blocked'] .= '。自动试了 '.self::RETRY_DAYS.' 天还没好，已经停下，要人点「重新核对」';
            }
            $this->remind($r, $phase, $prep);
            DB::table('mkt_refunds')->where('id', $refundId)->whereIn('phase', self::ACTIVE)->whereNotIn('status', ['SUCCESS', 'REJECTED'])
                ->update(['phase' => $phase, 'prep' => json_encode($prep, JSON_UNESCAPED_UNICODE)]);
            if ($phase === 'CLEAN_BLOCKED') {
                $this->installations->platformOnce('market.refund.clean_blocked', '退款前没有卸载干净，要人工处理', '订单 '.$r->order_no.' 卡在：'.($prep['blocked'] ?? '').'。可以做：'.implode('；', array_column(self::stuck((object) ['phase' => $phase, 'category' => $r->category, 'approver_id' => $r->approver_id], $prep)['can'] ?? [], 'text')),
                    '/platform-manage/market-installs', 'refund-clean:'.$refundId.':'.($prep['stuck'] ?? '')); // 换了一种卡法，再提醒一次
            }

            $phase === 'CLEAN_BLOCKED' && $this->tellCustomer($r, $prep);

            return $this->find($refundId);
        } finally {
            $lock->release();
        }
    }

    /** 要客户自己动手的，和自动试了几次还没删成功的，跟客户说清楚：下一步做什么、钱在哪。每种情况只说一次 */
    private function tellCustomer(object $r, array $prep): void
    {
        $why = (string) ($prep['stuck'] ?? '');
        $text = ['NO_OPERATOR' => '退款前要先卸载应用，但企业里现在没有能用的超级管理员（没有在职的，或者都被冻结了），没法卸载。请先设一位超级管理员，或者把原来的解冻，好了会自动接着办。',
            'REOPEN_FAILED' => '上次卸载没有做完，有几张表单员工暂时打不开，系统正在自动恢复。急用的话，请企业的超级管理员在表单的发布设置里改回来。',
            'NOT_REMOVED' => '应用还没有卸载完，系统会自动再试，您现在不用做什么。一天以后还没有进展，请联系平台客服。'][in_array($why, ['COUNT_FAILED', 'STATUS_UNKNOWN'], true) ? 'NOT_REMOVED' : $why] ?? null;
        $text = self::keptWords($why, false)['customer'] ?? ($text === null ? null : $text.self::TO_BALANCE);
        $uid = (int) DB::table('mkt_orders')->where('order_no', $r->order_no)->value('user_id');
        $ref = 'refund-wait:'.$r->id.':'.$why;
        if ($text === null || $uid <= 0 || (in_array($why, ['NOT_REMOVED', 'COUNT_FAILED', 'STATUS_UNKNOWN'], true) && (int) ($prep['again']['n'] ?? 0) < 4) || DB::table('mkt_notifications')->where('event', 'market.refund.waiting')->where('ref', $ref)->exists()) {
            return;
        }
        $this->notifier()->notify('market.refund.waiting', [['company_id' => (int) $r->company_id, 'user_id' => $uid]], [
            'title' => '退款还没办完，钱还没有退', 'content' => '订单 '.$r->order_no.'：'.$text, 'link' => '/app-market/orders?no='.$r->order_no, 'ref' => $ref]);
    }

    /**
     * 应用里有客户的数据（HAS_DATA）或自己搭的内容（HAS_BUILT）、没敢卸的时候，给客户和给平台看的话，全在这一处。别的情况返回 null。
     * $approved：平台两个人已经批过的（特批、先行赔付）。这种没有送到财务，驳回不了，也占着额度、改不成「只退钱」，办法和客户自己申请的不一样；特批页上也没有「重新核对」按钮。
     *
     * @return array{customer: string, can: list<array{do: ?string, text: string}>}|null
     */
    public static function keptWords(string $code, bool $approved, bool $shown = self::DELETE_SHOWN): ?array
    {
        $data = $code === 'HAS_DATA';
        if (! $data && $code !== 'HAS_BUILT') {
            return null;
        }
        if ($shown) {
            return ['customer' => ($data ? '应用里还有您填的数据，我们没有删。要继续退款：请企业的超级管理员先导出数据，再到系统管理里关闭并删除这个系统，删完会自动接着办。系统删掉以后，您自己加的、用到它的 AI 工具、公共数据流、只发通知的规则、二维码和对外分享链接会一起用不了。想留着应用，请联系平台客服。'
                : '应用里面有您自己搭的内容，我们没有删。要继续退款：不要这些内容的，请企业的超级管理员到系统管理里关闭并删除这个系统，删完会自动接着办。系统删掉以后，您自己加的、用到它的 AI 工具、公共数据流、只发通知的规则、二维码和对外分享链接会一起用不了。想留着，请联系平台客服。').self::TO_BALANCE, 'can' => array_slice([
                    ['do' => null, 'text' => $data ? '客户不要这个系统了：请客户的超级管理员导出数据，再到系统管理里先关闭、再删除它。删完以后系统会自己接着办，最多等一小时'
                        : '客户不要自己搭的那些了：请客户的超级管理员到系统管理里先关闭、再删除这个系统。删完以后系统会自己接着办，最多等一小时'],
                    ['do' => 'RETRY', 'text' => '不想等：客户删完以后点「重新核对」，通过了才能批准退款'],
                    ['do' => 'MONEY_ONLY', 'text' => '应用留给客户、只退钱：先驳回这笔，再发起「只退钱」特批'],
                ], 0, $approved ? 1 : 3)];
        }

        return ['customer' => ($data ? '应用里还有您填的数据' : '应用里面有您自己搭的内容').'，我们没有删。这笔退款先停在这里，钱还没有退，也没有丢。下一步等平台处理，您可以先不动。想知道办到哪了，请联系平台客服。',
            'can' => $approved ? [
                ['do' => null, 'text' => '这笔平台两个人已经批过，现在驳回不了，也改不成「只退钱」'],
                ['do' => null, 'text' => $data ? '客户不要这些数据了：请客户先导出，再把自己填的数据删掉，草稿也要删。删完以后系统会自己卸载应用、退钱，最多等一小时'
                    : '客户不要自己加的那些了：请客户把自己加的栏目删掉。删完以后系统会自己卸载应用、退钱，最多等一小时'],
                ['do' => null, 'text' => ($data ? '客户想留着数据' : '客户想留着，或者改的是我们装好的表单、流程、看板').'，还有卡住超过 '.self::RETRY_DAYS.' 天的：页面上没有办法，请找技术处理'],
            ] : [
                ['do' => 'RETRY', 'text' => ($data ? '客户要退、也不要这些数据了：请客户先导出，再把自己填的数据删掉，草稿也要删' : '客户要退、也不要自己加的那些了：请客户把自己加的栏目删掉（改过我们装好的表单、流程、看板的，这样撤不掉，用下面两条）')
                    .'。删完以后系统会自己卸载，最多等一小时，卸干净了再批准退款。不想等的，删完点「重新核对」'],
                ['do' => 'REJECT', 'text' => '不退了：点「驳回」，授权会恢复，客户的数据和自己搭的内容都留着。系统不会通知客户，请跟客户说一声'],
                ['do' => 'MONEY_ONLY', 'text' => '应用留给客户、只退钱：先点「驳回」，再发起「只退钱」特批，要两个人批。没有先驳回的，发起不了'],
            ]];
    }

    /** @return array{0: string, 1: array} */
    private function clean(object $r, array $prep): array
    {
        $company = (int) $r->company_id;
        $prep['blocked'] = $prep['stuck'] = null;
        $busy = false;
        $mine = [];
        $neverInstalled = in_array($r->category, self::NEVER_INSTALLED, true);
        foreach (array_keys($prep['licenses']) as $lid) {
            if (in_array(DB::table('lic_licenses')->where('id', $lid)->value('state'), Licenses::RUNNABLE, true)) {
                $prep['blocked'] = '授权 '.$lid.' 又恢复使用了（可能刚续过费），请核对后再处理';
                $prep['stuck'] = 'LICENSE_ACTIVE';

                return ['CLEAN_BLOCKED', $prep];
            }
            $parent = (int) (DB::table('lic_licenses')->where('id', $lid)->value('parent_license_id') ?? 0);
            foreach (array_filter([(int) $lid, $parent]) as $owner) {
                $d = $this->installer->tasks(['company_id' => $company, 'license_id' => $owner, 'status' => implode(',', self::RUNNING), 'per_page' => 100]);
                foreach ($this->items($d) as $t) {
                    $busy = $busy || (in_array((string) ($t['status'] ?? ''), self::RUNNING, true) && ($t['task_type'] ?? '') !== 'uninstall'); // 还在装 / 升级 / 修复：等它停
                }
            }
            foreach ($this->items($this->installer->installations($company, (int) $lid)) as $i) {
                $iid = (string) ($i['installation_id'] ?? $i['id'] ?? '');
                if ($iid === '' || (int) ($i['license_id'] ?? 0) !== (int) $lid) {
                    throw new MarketException('INSTALL_UNVERIFIED', '安装记录和授权对不上', 409);
                }
                $mine[$iid] = true;
                if (in_array((string) ($i['status'] ?? ''), self::GONE, true)) {
                    continue;
                }
                if ($neverInstalled && ($i['status'] ?? '') === 'ACTIVE') { // 提交以后才装好的：不能删客户的东西，也不能退
                    FirstInstalls::record((int) $lid, 'PROOF', $iid);
                    $prep['blocked'] = '安装记录显示已经装成功，不符合这类退款，请驳回';
                    $prep['stuck'] = 'INSTALLED';

                    return ['CLEAN_BLOCKED', $prep];
                }
                if ($busy) {
                    continue;
                }
                $busy = true;
                $why = $this->uninstall($r, $prep, $iid, (int) $lid);
                if ($why !== null) {
                    [$prep['stuck'], $prep['blocked']] = $why;

                    return ['CLEAN_BLOCKED', $prep];
                }
            }
        }
        if ($busy) {
            return ['CLEANING', $prep];
        }
        [$left, $kept, $data, $ids, $things] = $this->residuals($company, array_keys($mine));
        $prep['left_max'] = max((int) ($prep['left_max'] ?? 0), $things); // 残留见过最多几项：后来变少了，就是清掉过东西，不能再撤销
        if ($ids !== [] && $this->due($prep)) { // 没清掉的自己再清一次：删的时候出错的、客户后来把系统删了的，都不用人点
            foreach (array_slice($ids, 0, 20) as $id) {
                try {
                    $this->installer->residualRetry($id);
                } catch (Throwable $e) {
                    Log::warning('market.refund_residual_retry_failed', ['refund_id' => (int) $r->id, 'residual_id' => $id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                }
            }
            [$left, $kept, $data, , $things] = $this->residuals($company, array_keys($mine));
        }
        $prep['cut'] = ! empty($prep['cut']) || $things < $prep['left_max'];
        if ($data > 0) {
            $prep['blocked'] = '有 '.$data.' 个系统或表单里有客户的数据或自己搭的内容，没有删掉，客户还能用。'.self::MONEY;
            $prep['stuck'] = 'HAS_DATA';

            return ['CLEAN_BLOCKED', $prep];
        }
        if ($kept > 0) {
            $prep['blocked'] = '有 '.$kept.' 个系统或表单没有删成功，客户可能还能用。'.self::MONEY;
            $prep['stuck'] = 'NOT_REMOVED';

            return ['CLEAN_BLOCKED', $prep];
        }
        if ($left > 0) {
            $prep['blocked'] = '还有 '.$left.' 项残留没有清理。'.self::MONEY;
            $prep['stuck'] = 'RESIDUAL';

            return ['CLEAN_BLOCKED', $prep];
        }

        return ['CLEAN', $prep];
    }

    /** 发卸载；上一次失败了就换个编号再发。返回 null = 在卸；[卡在哪, 说明] = 停下 */
    private function uninstall(object $r, array &$prep, string $iid, int $lid): ?array
    {
        $cur = $prep['installs'][$iid] ?? ['n' => 1, 'tries' => 1, 'task' => null];
        if ($cur['task'] !== null) {
            $t = $this->installer->task($cur['task']);
            if (in_array((string) ($t['status'] ?? ''), self::RUNNING, true)) {
                return null;
            }
            $code = (string) ($t['result']['error'] ?? '');
            $wait = in_array($code, self::WAITING, true);
            if ($wait && ! $this->due($prep, false)) {
                return [$code, ['HAS_DATA' => '应用里有客户填的数据 '.(int) ($t['result']['rows'] ?? 0).' 条', 'HAS_BUILT' => '应用里面有客户自己搭的内容：'.($t['result']['built'] ?? '').'，会跟着一起删掉',
                    'COUNT_FAILED' => '数不清应用里有没有客户的东西，按有处理',
                    'NO_OPERATOR' => '企业里没有能用的超级管理员（没有在职的，或者都被冻结了），系统没法代为卸载', 'STATUS_UNKNOWN' => '现在查不到企业的超级管理员有没有被冻结，稍后自动再试', 'REOPEN_FAILED' => '上次卸载中途断了，有表单的填写权限还没放回去，员工打不开，系统在自动再试'][$code].'，没有卸载，一样东西都没删。'.self::MONEY];
            }
            if (! $wait && $cur['tries'] >= self::MAX_TRIES) {
                return ['UNINSTALL_FAILED', '实例 '.$iid.' 卸载了 '.self::MAX_TRIES.' 次都没成功。'.self::MONEY];
            }
            $cur = ['n' => $cur['n'] + 1, 'tries' => $cur['tries'] + ($wait ? 0 : 1), 'task' => null];
        }
        // 先记下「是我们要卸的」再发：发出去之后断了，核对安装记录时也认得出来
        $prep['installs'][$iid] = $cur;
        $prep['cleaned'] = array_values(array_unique([...($prep['cleaned'] ?? []), $iid]));
        DB::transaction(function () use ($r, $prep) { // 和「撤销」抢同一行：已经撤销的不能再卸
            $now = DB::table('mkt_refunds')->where('id', $r->id)->lockForUpdate()->first(['phase', 'status']);
            if (! in_array($now->phase, self::ACTIVE, true) || in_array($now->status, ['SUCCESS', 'REJECTED'], true)) {
                throw new MarketException('REFUND_RELEASED', '这笔退款已经撤销，不再卸载', 409);
            }
            DB::table('mkt_refunds')->where('id', $r->id)->update(['phase' => 'CLEANING', 'prep' => json_encode($prep, JSON_UNESCAPED_UNICODE)]);
        });
        $res = $this->installer->createTask(['task_type' => 'uninstall', 'company_id' => (int) $r->company_id, 'license_id' => $lid,
            'payload' => ['installation_id' => $iid, 'uninstall_mode' => 'export_keep_30d', 'reason' => '订单退款'],
            'idempotency_key' => 'refund-clean:'.$r->id.':'.$iid.':'.$cur['n']]);
        $prep['installs'][$iid]['task'] = (string) ($res['task_id'] ?? '') ?: null;

        return null;
    }

    /** 自己再试的间隔越来越长：马上（$now=false 是一分钟后）、1、2、4……最长一小时一次，最多试 7 天。平台点「重新核对」会从头算 */
    private function due(array &$prep, bool $now = true): bool
    {
        $t = now()->getTimestamp();
        $x = $prep['again'] ??= ['n' => $now ? 0 : 1, 'at' => $now ? 0 : $t + 60, 'from' => $t];
        if ($t < (int) $x['at'] || $this->gaveUp($prep)) {
            return false;
        }
        $prep['again'] = ['n' => $x['n'] + 1, 'at' => $t + 60 * min(60, 2 ** min(6, (int) $x['n']))] + $x;

        return true;
    }

    private function gaveUp(array $prep): bool
    {
        return isset($prep['again']['from']) && now()->getTimestamp() - (int) $prep['again']['from'] > self::RETRY_DAYS * 86400;
    }

    /** 从开始卸载算，超过一天还没卸干净的进平台待办；卸干净、驳回了就关掉 */
    private function remind(object $r, string $phase, array &$prep): void
    {
        if ($phase === 'CLEAN') {
            isset($prep['since']) && $this->notifier()->resolveTodo('refund-stuck:'.$r->id.':'.$prep['since']);
            unset($prep['since'], $prep['again']);

            return;
        }
        $prep['since'] ??= now()->getTimestamp();
        $days = intdiv(now()->getTimestamp() - (int) $prep['since'], self::TODO_HOURS * 3600);
        if ($days > 0) {
            $text = '订单 '.$r->order_no.'：'.($prep['blocked'] ?? '还在卸载');
            $this->notifier()->todo('market.refund.stuck', 0, null, '退款卡住超过一天，'.$text, self::PAGE, 'refund-stuck:'.$r->id.':'.$prep['since']);
            $this->installations->platformOnce('market.refund.stuck', '退款卡住 '.$days.' 天了，要人看一下', $text, self::PAGE, 'refund-stuck:'.$r->id.':'.$prep['since'].':'.$days); // 每天提醒一次
        }
    }

    /** 卡住超过一天、还没办完的退款，加上填写权限没放回去的（这个不等一天），有几笔（平台「待我处理」每两分钟读一次）。查不了当 0，不拖累别的数字 */
    public static function stuckCount(): int
    {
        try {
            return DB::table('mkt_refunds')->whereIn('phase', ['CLEANING', 'CLEAN_BLOCKED'])->whereNotIn('status', ['SUCCESS', 'REJECTED'])->limit(500)->pluck('prep')
                ->filter(static fn ($p) => ($t = (int) (Clock::decode($p)['since'] ?? 0)) > 0 && now()->getTimestamp() - $t > self::TODO_HOURS * 3600)->count()
                + DB::table('mkt_todos')->where('kind', self::CLOSED)->where('status', 'OPEN')->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** 卸载中途断了、员工被关在外面的表单：安装服务每分钟自己放回去，放不成的马上进平台待办，放好了自动关掉。退款撤销了也照样管 */
    private function closedForms(): void
    {
        $d = $this->installer->residuals(['status' => 'OPEN', 'label' => 'publish_closed', 'per_page' => 100]);
        $refs = [];
        foreach ($this->items($d) as $x) {
            if (($x['label'] ?? '') !== 'publish_closed') {
                continue;
            }
            $none = self::who($x, true, false);
            $refs[] = $ref = 'forms-closed:'.$x['id'].($none === '' ? '' : ':empty');
            $text = '企业 '.(int) ($x['company_id'] ?? 0).'：'.($x['message'] ?? '').($none === '' ? '' : '。'.$none);
            $this->notifier()->todo(self::CLOSED, 0, null, $text, '/platform-manage/market-installs', $ref);
            $this->installations->platformOnce(self::CLOSED, '有表单员工打不开，自动恢复没成功', $text.'。原因：'.($x['last_error'] ?? '').'。急的话请企业的超级管理员在发布设置里自己改回来', '/platform-manage/market-installs', $ref);
        }
        foreach ([...$this->items($d), ...$this->items($this->installer->residuals(['status' => 'RESOLVED', 'label' => 'publish_closed', 'per_page' => 100]))] as $x) {
            ($x['label'] ?? '') === 'publish_closed' && $this->tellFrozen($x);
        }
        if (count($this->items($d)) < 100) {
            DB::table('mkt_todos')->where('kind', self::CLOSED)->where('status', 'OPEN')->whereNotIn('ref_key', $refs)->update(['status' => 'DONE', 'resolved_at' => now(), 'updated_at' => now()]);
        }
    }

    /** 放填写权限时因为冻结少了人的：跟客户的超级管理员和平台各说一次。名字只写给客户的超级管理员；平台的通知、待办只写哪张表单、几个人 */
    private function tellFrozen(array $x): void
    {
        $company = (int) ($x['company_id'] ?? 0);
        foreach (['cut' => self::who($x, false), 'empty' => self::who($x, true)] as $k => $who) {
            $ref = 'forms-'.$k.':'.$x['id'].':'.substr(md5($who), 0, 12);
            if ($who === '' || $company <= 0 || DB::table('mkt_notifications')->where('event', self::CUT)->where('ref', $ref)->where('company_id', $company)->exists()) {
                continue;
            }
            [$title, $text] = $k === 'cut'
                ? ['有表单的填写权限去掉了被冻结的人', '应用没有卸载完，表单的填写权限已经放回去了，但有几位的账号是冻结的，放不回去。解冻以后，请企业的超级管理员到这张表单的发布设置里把他们加回来。其他人和原来一样。去掉的是：'.$who.'。']
                : ['有表单员工打不开，要您重新指定谁能填', '应用没有卸载完，有表单原来能填的人账号都被冻结了，填写权限没有放回去，现在员工打不开。请企业的超级管理员到这张表单的发布设置里重新指定谁能填；或者先给他们解冻，解冻后系统会自动放回去，最多等一小时。表单和原来能填的人：'.$who.'。'];
            $k === 'cut' && $this->installations->platformOnce(self::CUT, $title, '企业 '.$company.'：'.self::who($x, false, false).'。是谁写在企业超级管理员收到的通知里，解冻后由他们自己加回来', '/platform-manage/market-installs', $ref);
            $this->notifier()->notify(self::CUT, [['company_id' => $company, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $text, 'ref' => $ref]);
        }
    }

    /** 「系统 / 表单」：谁、谁。人太多只写前 30 位，全的在安装服务的记录里。$names = false 只写几个人 */
    private static function who(array $x, bool $empty, bool $names = true): string
    {
        return implode('；', array_map(static fn ($p) => '「'.$p['form'].'」：'.($names ? implode('、', array_slice((array) $p['who'], 0, 30)).(count((array) $p['who']) > 30 ? ' 等 '.count((array) $p['who']).' 人' : '') : count((array) $p['who']).' 人'),
            array_filter((array) ($x['people'] ?? []), static fn ($p) => (bool) ($p['empty'] ?? false) === $empty)));
    }

    private function notifier(): Notifier
    {
        return app(Notifier::class);
    }

    /**
     * 没清掉的残留：[其他零碎, 系统 / 表单本身还在, 其中因为有客户数据才没删的, 可以再试的编号, 不算填写权限一共几项]。里面有客户数据的系统，安装服务不会删，只记一条残留；
     * 平台把它点成「忽略」，系统照样能用，所以忽略的也要数进来（零碎的忽略了就算了）。
     *
     * @return array{0: int, 1: int, 2: int, 3: list<int>, 4: int}
     */
    private function residuals(int $company, array $iids): array
    {
        $n = [0, 0, 0, [], 0];
        $iids = array_map('strval', $iids);
        foreach ($iids === [] ? [] : ['OPEN', 'DISMISSED'] as $status) {
            for ($page = 1; ; $page++) {
                $rows = $this->items($this->installer->residuals(['company_id' => $company, 'status' => $status, 'per_page' => 100, 'page' => $page]));
                foreach ($rows as $x) {
                    if (in_array((string) ($x['installation_id'] ?? ''), $iids, true)) {
                        $usable = preg_match('/:(app|column)_created$/', (string) ($x['label'] ?? '')) === 1;
                        $n[$usable ? 1 : 0] += $usable || $status === 'OPEN' ? 1 : 0;
                        if (($usable || $status === 'OPEN') && (int) ($x['id'] ?? 0) > 0) {
                            $n[3][] = (int) $x['id'];
                            $n[4] += ($x['label'] ?? '') === 'publish_closed' ? 0 : 1; // 填写权限会自己放回去，放回去不算清掉东西
                        }
                        // 没删掉是因为里面有客户的东西，还是删的时候出了错：看安装服务记的原因（重试过的看最近一次）
                        $n[2] += $usable && preg_match('/已有(业务数据| ?\d+ ?条数据)|存在栏目数据|自己搭的内容/u', (string) (($x['last_error'] ?? null) ?: ($x['message'] ?? ''))) === 1 ? 1 : 0;
                    }
                }
                if (count($rows) < 100) {
                    break;
                }
                if ($page >= 50) {
                    throw new MarketException('INSTALL_UNVERIFIED', '残留记录太多，没有查全', 409);
                }
            }
        }

        return $n;
    }

    /** 退款被驳回 / 撤销：恢复授权。期间授权被别的原因改过（到期、平台停用）就不动 */
    public function release(int $refundId, string $why = '退款没有通过，恢复使用'): bool
    {
        return DB::transaction(function () use ($refundId, $why) {
            $r = DB::table('mkt_refunds')->where('id', $refundId)->lockForUpdate()->first();
            if ($r === null || ! in_array($r->phase, self::ACTIVE, true) || $r->status === 'SUCCESS') {
                return false;
            }
            $prep = $this->prep($r);
            $ok = true;
            foreach ($prep['licenses'] ?? [] as $lid => $h) {
                $l = DB::table('lic_licenses')->where('id', (int) $lid)->lockForUpdate()->first();
                if ($l !== null && ! empty($h['held']) && $l->state === 'SUSPENDED' && (int) $l->cas === (int) $h['cas']) {
                    $this->licenses->setState($l, (string) $h['from'], $why.'（'.$r->refund_key.'）');
                }
                $ok = $ok && in_array(DB::table('lic_licenses')->where('id', (int) $lid)->value('state'), Licenses::RUNNABLE, true);
            }
            if ($prep['cleaned'] !== []) { // 没装完的部分已经卸掉，原来的安装任务不能接着重试，要重新装
                foreach (array_keys($prep['licenses']) as $lid) {
                    DB::table('mkt_order_lines')->where('license_id', (int) $lid)->where('status', 'INSTALL_FAILED')->update(['task_id' => null, 'next_retry_at' => null, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
                }
            }
            DB::table('mkt_refunds')->where('id', $r->id)->update(['phase' => 'RELEASED', 'updated_at' => now()]);
            isset($prep['since']) && $this->notifier()->resolveTodo('refund-stuck:'.$r->id.':'.$prep['since']);

            return $ok;
        });
    }

    /** 送去退钱以前先在这一行上记下「已经送出」。返回 false = 刚被撤销或已经办完，不能送。记下以后就不能撤销了：钱可能已经在路上 */
    public function claimSend(int $refundId): bool
    {
        return DB::transaction(function () use ($refundId) {
            $r = DB::table('mkt_refunds')->where('id', $refundId)->lockForUpdate()->first();
            if ($r === null || ! in_array($r->status, ['PENDING', 'FAILED'], true)) {
                return false;
            }
            $r->sent_at === null && DB::table('mkt_refunds')->where('id', $refundId)->update(['sent_at' => now()]);

            return true;
        });
    }

    /**
     * 撤销一笔平台两个人批过、钱还没送去退的退款：授权恢复，占的额度放回。
     * 占着卸载用的那把锁，再锁住这一行；送去退钱（claimSend）、发卸载（uninstall）也都要锁这一行，只有一个能成。
     * 已经卸掉东西的、说不清卸没卸的，都不撤。$also 和撤销在同一个事务里做，出错就一起不算。返回：授权是不是都恢复能用了；null = 本来就没停用过
     */
    public function withdraw(int $refundId, callable $also): ?bool
    {
        $lock = Cache::lock('mkt:refund-prep:'.$refundId, 120);
        if (! $lock->get()) {
            throw MarketException::duplicate('系统正在处理这笔退款，没有撤销。请过一分钟再试');
        }
        try {
            $r = $this->find($refundId);
            $this->assertNotSent($r);
            $was = $this->prep($r);
            $this->assertNothingRemoved($r, $was);

            return DB::transaction(function () use ($refundId, $was, $also) {
                $r = DB::table('mkt_refunds')->where('id', $refundId)->lockForUpdate()->first();
                $this->assertNotSent($r);
                $prep = $this->prep($r);
                if ($prep['installs'] != $was['installs']) { // 查完以后又发了卸载
                    throw MarketException::duplicate('刚刚又开始卸载了，没有撤销。请过一分钟再试');
                }
                $prep['cleaned'] = []; // 一样都没卸，别让核对安装记录时当成我们卸过的
                DB::table('mkt_refunds')->where('id', $refundId)->update(['status' => 'REJECTED', 'error' => '平台撤销', 'prep' => json_encode($prep, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                $ok = $r->phase === null ? null : $this->release($refundId, '平台撤销了退款，恢复使用');
                $also();

                return $ok;
            });
        } finally {
            $lock->release();
        }
    }

    private function assertNotSent(object $r): void
    {
        if ($r->approver_id === null) {
            throw MarketException::stateConflict((string) $r->status, [], '这笔退款不是平台两个人批过的，请到财务的退款列表里点「驳回」');
        }
        if ($r->status === 'SUCCESS') {
            throw MarketException::stateConflict('SUCCESS', ['PENDING'], '钱已经退了，不能撤销');
        }
        if ($r->status !== 'PENDING') {
            throw MarketException::stateConflict((string) $r->status, ['PENDING'], in_array($r->status, ['REJECTED', 'FAILED'], true) ? '这笔退款已经结束，不用撤销' : '已经送去退款了，不能撤销');
        }
        if ($r->sent_at !== null) {
            throw MarketException::stateConflict('SENT', ['PENDING'], '已经送去退款了，不能撤销。一直没退成的，请到财务的退款列表处理');
        }
    }

    /** 问安装服务：这笔退款发出去的卸载，有没有删掉过东西。删过、正在删、说不清，都停下并说清楚卸到哪了 */
    private function assertNothingRemoved(object $r, array $prep): void
    {
        $bad = [];
        $sent = array_map(static fn ($x) => $x['task'] ?? null, $prep['installs'] ?? []);
        if ($sent !== []) {
            $company = (int) $r->company_id;
            $status = $tasks = [];
            foreach (array_keys($prep['licenses'] ?? []) as $lid) {
                foreach ($this->items($this->installer->installations($company, (int) $lid)) as $i) {
                    $status[(string) ($i['installation_id'] ?? $i['id'] ?? '')] = (string) ($i['status'] ?? '');
                }
                for ($page = 1; $page <= 50; $page++) {
                    $rows = $this->items($this->installer->tasks(['company_id' => $company, 'license_id' => (int) $lid, 'task_type' => 'uninstall', 'per_page' => 100, 'page' => $page]));
                    foreach ($rows as $t) {
                        $tasks[(string) ($t['installation_id'] ?? '')][(string) $t['task_id']] = [(string) ($t['status'] ?? ''), (string) ($t['error'] ?? '')];
                    }
                    if (count($rows) < 100) {
                        break;
                    }
                }
            }
            foreach ($sent as $iid => $task) {
                $iid = (string) $iid;
                $seen = $tasks[$iid] ?? [];
                $st = array_column($seen, 0);
                $why = array_filter($seen, static fn ($t) => $t[0] !== 'SUCCEEDED' && ! in_array($t[0], self::RUNNING, true) && ! in_array($t[1], self::UNTOUCHED, true));
                $say = match (true) {
                    in_array($status[$iid] ?? '', self::GONE, true) || in_array('SUCCEEDED', $st, true) => '已经卸掉了',
                    array_intersect($st, self::RUNNING) !== [] => '正在卸载，等它停下来再看',
                    $why !== [] => '卸载中途断过，可能已经卸掉一部分，请找技术看卸载任务 '.array_key_first($why),
                    $task === null || ! isset($seen[$task], $status[$iid]) => '刚发出卸载，还不知道结果，请过一分钟再试',
                    default => null,
                };
                $say !== null && $bad[] = '安装 '.$iid.'：'.$say;
            }
            foreach (['OPEN', 'HOLD'] as $s) { // 卸载前收回的填写权限还没放回去：现在撤销，员工还是打不开
                foreach ($this->items($this->installer->residuals(['company_id' => $company, 'status' => $s, 'label' => 'publish_closed', 'per_page' => 100])) as $x) {
                    ($x['label'] ?? '') === 'publish_closed' && array_key_exists((string) ($x['installation_id'] ?? ''), $sent) && $bad['closed'] = '有表单的填写权限还没放回去，员工打不开，系统每分钟会自动放，放好了再撤销';
                }
            }
        }
        if (! empty($prep['cut'])) {
            $bad[] = '以前没装完留下的东西，已经清掉过一部分';
        }
        if ($bad !== []) {
            throw new MarketException('REFUND_REMOVED', '没有撤销。'.implode('；', $bad).'。钱还没有退', 409, ['installs' => array_values($bad), 'phase' => $r->phase]);
        }
    }

    /** 平台点「重试卸载」：次数清零再来 */
    public function retryClean(int $refundId): object
    {
        $r = $this->find($refundId);
        if (! in_array($r->phase, ['CLEANING', 'CLEAN_BLOCKED'], true) || in_array($r->status, ['SUCCESS', 'REJECTED'], true)) {
            throw MarketException::stateConflict((string) $r->phase, ['CLEANING', 'CLEAN_BLOCKED'], '这笔退款不在卸载这一步');
        }
        $lock = Cache::lock('mkt:refund-prep:'.$refundId, 120);
        if (! $lock->get()) {
            throw MarketException::duplicate('正在处理，请稍后再看');
        }
        try {
            $prep = $this->prep($this->find($refundId));
            // 编号接着往上走，不能和用过的重复；还没拿到任务号的用原编号重发
            unset($prep['again']);
            $prep['installs'] = array_map(static fn ($x) => ['n' => (int) $x['n'] + ($x['task'] !== null ? 1 : 0), 'tries' => 1, 'task' => null], $prep['installs'] ?? []);
            DB::table('mkt_refunds')->where('id', $refundId)->update(['phase' => 'CLEANING', 'prep' => json_encode($prep, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        } finally {
            $lock->release();
        }

        return $this->advance($refundId);
    }

    /** 每分钟：把没做完的接着做；特批的（已经两个人批过）卸干净了就送去退钱 */
    public function sweep(int $limit = 50): array
    {
        $s = ['clean' => 0, 'waiting' => 0, 'submitted' => 0, 'errors' => 0];
        try {
            $this->closedForms();
        } catch (Throwable $e) {
            Log::warning('market.closed_forms_check_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
        $todo = DB::table('mkt_refunds')->where('phase', 'CLEAN')->where('status', 'PENDING')->whereNotNull('approver_id')->orderBy('id')->limit($limit)->get();
        foreach (DB::table('mkt_refunds')->whereIn('phase', ['HELD', 'CLEANING', 'CLEAN_BLOCKED'])->whereIn('status', ['PENDING', 'SUBMITTED', 'PROCESSING', 'FAILED'])->orderBy('prep_at')->orderBy('id')->limit($limit)->pluck('id') as $id) {
            DB::table('mkt_refunds')->where('id', $id)->update(['prep_at' => now()]); // 轮着来，前面卡住的不挡后面的
            try {
                $s[$this->advance((int) $id)->phase === 'CLEAN' ? 'clean' : 'waiting']++;
            } catch (Throwable $e) {
                $s['errors']++;
                report($e);
            }
        }
        foreach ($todo as $r) {
            try {
                app(\App\Modules\Trade\Services\Orders::class)->submitRefund($r);
                $s['submitted']++;
            } catch (Throwable $e) {
                $s['errors']++;
                Log::warning('market.refund_submit_failed', ['refund_id' => (int) $r->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                if ($this->find((int) $r->id)->status === 'FAILED') { // 当时批准的请求早就结束了，特批单、赔付单靠这个通知收尾
                    app(\App\Modules\Trade\Services\Orders::class)->onRefundResult((string) $r->refund_key, '', 'FAILED', ['message' => mb_substr($e->getMessage(), 0, 300)]);
                }
            }
        }

        return $s;
    }

    /** 这几份授权里有没有正在退款、已经停用的：安装、升级、修复、续费都要先看 */
    public static function holding(array $licenseIds): bool
    {
        $nos = [];
        foreach (DB::table('mkt_order_lines')->whereIn('license_id', $licenseIds)->get(['order_no', 'line_no', 'fulfill_type']) as $l) {
            self::ownsWholeLicense($l) && $nos[$l->order_no][] = (int) $l->line_no; // 只退其中一个功能，不挡整个应用
        }
        foreach ($nos === [] ? [] : DB::table('mkt_refunds')->whereIn('order_no', array_keys($nos))->whereIn('phase', self::ACTIVE)->whereNotIn('status', ['SUCCESS', 'REJECTED'])->get(['order_no', 'lines']) as $r) {
            foreach (Clock::decode($r->lines) as $p) {
                if (($p['revoke'] ?? true) && in_array((int) $p['line_no'], $nos[$r->order_no], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 一家企业里正在退款的授权 => 走到哪一步（客户中心清单、系统找回前要看） @return array<int, string> */
    public static function phases(int $companyId): array
    {
        $out = [];
        foreach (DB::table('mkt_refunds')->where('company_id', $companyId)->whereIn('phase', self::ACTIVE)->whereNotIn('status', ['SUCCESS', 'REJECTED'])->get(['phase', 'prep']) as $r) {
            foreach (array_keys(Clock::decode($r->prep)['licenses'] ?? []) as $lid) {
                $out[(int) $lid] = (string) $r->phase;
            }
        }

        return $out;
    }

    public static function assertNotHolding(array $licenseIds): void
    {
        if (self::holding($licenseIds)) {
            throw MarketException::stateConflict('REFUNDING', [], '这个应用正在退款，不能安装、升级、卸载或续费');
        }
    }

    /** 这张订单里，由退款流程自己卸掉的实例（核对安装记录时不能把它当成「客户装好过又卸了」） */
    public static function cleaned(string $orderNo): array
    {
        $out = [];
        foreach (DB::table('mkt_refunds')->where('order_no', $orderNo)->whereNotNull('prep')->pluck('prep') as $p) {
            foreach (Clock::decode($p)['cleaned'] ?? [] as $iid) {
                $out[(string) $iid] = true;
            }
        }

        return $out;
    }

    public function find(int $id): object
    {
        return DB::table('mkt_refunds')->where('id', $id)->first() ?? throw MarketException::notFound('退款单不存在');
    }

    /**
     * 平台页面用：现在卡在哪、能点什么。没卡住返回 null。
     * do：RETRY 重新核对（clean-retry 接口）；REJECT 去驳回这笔退款；RESIDUALS 去残留清理；MONEY_ONLY 改走「只退钱」特批；null 只是说明，没有按钮。
     *
     * @return array{code: string, at: string, can: list<array{do: ?string, text: string}>}|null
     */
    public static function stuck(object $r, array $prep): ?array
    {
        $code = (string) ($prep['stuck'] ?? '');
        if ($code === '' || ! in_array($r->phase, ['CLEANING', 'CLEAN_BLOCKED'], true)) {
            return null;
        }
        $reject = ['do' => 'REJECT', 'text' => '不退了：点「驳回」，授权会恢复'];
        $can = [
            'NO_OPERATOR' => [['do' => null, 'text' => '请企业先设一位超级管理员，或者把原来的解冻，好了以后系统会自己接着办，最多等一小时'], ['do' => 'RETRY', 'text' => '不想等：设好以后点「重新核对」'], $reject],
            'REOPEN_FAILED' => [['do' => null, 'text' => '系统每分钟会自动再放回去，放好以后接着办'], ['do' => 'RETRY', 'text' => '不想等：点「重新核对」'], ['do' => 'RESIDUALS', 'text' => '还不行：到「残留清理」看原因，找技术处理；急的话请企业的超级管理员在发布设置里自己改回来'], $reject],
            'STATUS_UNKNOWN' => [['do' => null, 'text' => '不用处理，系统会自己再试，最长一小时一次；一直这样请找技术看企业服务和用户服务'], ['do' => 'RETRY', 'text' => '不想等：点「重新核对」'], $reject],
            'COUNT_FAILED' => [['do' => null, 'text' => '系统会自己再试，最长一小时一次；一直这样请找技术看卸载任务'], ['do' => 'RETRY', 'text' => '不想等：点「重新核对」'], $reject],
            'NOT_REMOVED' => [['do' => null, 'text' => '系统会自己再试，间隔越来越长，最长一小时一次'], ['do' => 'RETRY', 'text' => '不想等：点「重新核对」，马上再清一次'], ['do' => 'RESIDUALS', 'text' => '还不行：到「残留清理」看每条的原因，找技术处理。点「忽略」没有用，系统还在就不能退'], $reject],
            'RESIDUAL' => [['do' => 'RETRY', 'text' => '点「重新核对」，马上再清一次；不点系统也会自己再试'], ['do' => 'RESIDUALS', 'text' => '还不行：到「残留清理」看原因，确认不影响客户的可以点「忽略」'], $reject],
            'UNINSTALL_FAILED' => [['do' => 'RETRY', 'text' => '点「重新核对」，会再卸载一次；还不行请找技术看卸载任务'], $reject],
            'LICENSE_ACTIVE' => [['do' => null, 'text' => '先查这份授权为什么又恢复了，比如客户刚续过费'], $reject],
            'INSTALLED' => [['do' => 'REJECT', 'text' => '点「驳回」，授权会恢复，应用不会被删'], ['do' => null, 'text' => '客户有别的理由要退的，驳回后走平台特批']],
            'INSTALLER_DOWN' => [['do' => null, 'text' => '不用处理，系统每分钟自动再试；半小时还不行请找技术看安装服务']],
        ][$code] ?? self::keptWords($code, ($r->approver_id ?? null) !== null)['can'] ?? null;

        return $can === null ? null : ['code' => $code, 'at' => (string) ($prep['blocked'] ?? ''), 'can' => $can];
    }

    public function prep(object $r): array
    {
        return Clock::decode($r->prep) + ['auto' => false, 'licenses' => [], 'installs' => [], 'cleaned' => [], 'blocked' => null, 'stuck' => null];
    }

    private function items(array $d): array
    {
        if (! isset($d['items']) || ! is_array($d['items'])) {
            throw new MarketException('INSTALL_UNVERIFIED', '安装服务回的内容不完整', 409);
        }

        return array_map(static fn ($x) => (array) $x, array_values($d['items']));
    }
}
