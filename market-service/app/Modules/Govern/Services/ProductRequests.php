<?php

namespace App\Modules\Govern\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\PlatformStaff;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 商品处理单（契约 61 §4.3~§4.6）。存 mkt_dual_reviews，执行器仍由 DualReview 按动作登记。
 *
 * 并发：凡是会改商品或单子的，一律「先锁商品行，再锁单子行」。批准是一个事务：检查、执行、记结果要么都成，要么都没发生，
 * 所以两个人同时批、批准和撤回 / 到期撞在一起，都只有一个能成；进程中途死掉，单子还是待审批。
 */
final class ProductRequests
{
    use DetectsConcurrencyErrors;

    public const DAYS = 3;

    public const URGENT_HOURS = 24;

    /** 稍后再试就可能成的错误：单子留在待审批，不标失败 */
    private const RETRYABLE = ['PRODUCT_BUSY', 'UPSTREAM_UNAVAILABLE'];

    public function __construct(private readonly PlatformStaff $staff, private readonly GovernNotifier $notify, private readonly AuditLogger $audit) {}

    // ───────────── 发起 ─────────────

    /** 新接口：校验后走 DualReview::request（它再调回 open） */
    public function create(Request $r, array $in): array
    {
        [$p, $action, $n, $payload] = $this->checked($in);
        $isRecall = $action === Actions::RECALL;
        // 有人付了钱还没装：必须写清怎么安排。旧的强制下架、旧召回入口不走这里，保持原样
        $plan = trim((string) ($in['stranded_plan'] ?? ''));
        if ($plan === '' && ($s = app(PaidNotInstalled::class)->forAction($action, $p, $payload)) !== null && $s['need_plan']) {
            throw MarketException::validation(['stranded_plan' => ['请写明这些客户怎么安排']], '有 '.$s['companies'].' 家客户付了钱还没装，请写明怎么安排');
        }
        $plan !== '' && in_array($action, [Actions::FORCE_DELETE, Actions::RECALL], true) && $payload['stranded_plan'] = mb_substr($plan, 0, 300);
        $id = app(DualReview::class)->request($r, $action, $isRecall ? 'version' : 'product', (string) ($isRecall ? $payload['version_id'] : $p->id), $payload, $n['reason'],
            $n + ['internal_note' => $in['internal_note'] ?? null, 'evidence' => $in['evidence'] ?? null, 'checked' => true]);

        return ['review_id' => $id, 'expires_at' => DB::table('mkt_dual_reviews')->where('id', $id)->value('expires_at')];
    }

    /** 不建单：批准后会发生什么 */
    public function preview(array $in): array
    {
        [$p, $action, $n, $payload] = $this->checked($in);
        $id = (int) $p->id;
        $s = Snapshot::take($p);
        $will = [];
        $out = ['action' => $action, 'action_text' => Actions::label($action), 'level' => $n['level'], 'urgent' => $n['urgent'], 'installs' => $s['installs'], 'orders' => $s['orders'], 'now' => $s];
        $appeal = '伙伴可以在 7 天内申诉';
        switch ($action) {
            case Actions::OFF_SHELF:
                $will = ['商品变成「'.($n['level'] === 'NONE' ? '已下架' : '违规下架').'」，伙伴不能自己重新上架', '已购买的客户照常使用', $appeal];
                break;
            case Actions::PAUSE:
                $will = ['商品变成「暂停销售」，伙伴不能自己重新上架', '已购买的客户照常使用', $appeal];
                break;
            case Actions::RELIST:
                $will = ['解除平台限制，商品马上重新在售', '价格不符合定价规则时会失败'];
                break;
            case Actions::FORCE_DELETE:
                $will = $n['urgent'] ? ['马上下架并删除，停止新装和升级', '已经装好的照常使用，还没装的不能再装', '通知 '.$s['installs'].' 家已安装的企业', $appeal.'，成立可以找回'] : ['先下架，7 天后删除，期间伙伴可以申诉', '已经装好的照常使用；还没装的客户 7 天内仍可安装，删除后不能再装', '删除以后仍然可以找回'];
                $out['impact'] = app(ProductDeletion::class)->impact($id);
                break;
            case Actions::RESTORE:
                $will = ['找回商品并解除平台限制', '商品不会自动上架，由伙伴自己上架'];
                break;
            case Actions::RECALL:
                $out['recall'] = $rc = $this->recallPreview($p, (int) $payload['version_id'], $payload['stop_sale']);
                $will = array_values(array_filter(['版本 '.$rc['version'].' 不能再买、再装', $rc['is_current'] ? ($rc['replacement'] !== null ? '改用版本 '.$rc['replacement']['version'] : '没有可以替代的版本，商品会下架') : '不是当前版本，商品照常销售',
                    '通知 '.$rc['companies'].' 家装了这个版本的企业']));
                break;
        }

        $s = app(PaidNotInstalled::class)->forAction($action, $p, $payload);
        if ($s !== null) {
            $out['stranded'] = $s;
            $who = '有 '.$s['companies'].' 家客户付了钱还没装';
            $s['need_plan'] && $will[] = $action === Actions::FORCE_DELETE && ! $n['urgent'] ? $who.'：批准后先提醒他们尽快安装，删除时还没装的会通知申请售后' : $who.'，批准后装不了，会通知他们申请售后';
        }

        return $out + ['will' => $will, 'open_request' => ($o = $this->openRow($id)) ? $this->brief($o) : null];
    }

    /**
     * DualReview::request 对商品处理类动作都转到这里（旧的强制下架、召回、A 的终止联合协议也是）：
     * 锁商品 → 补商品编号、快照、有效期 → 一个商品同时只能有一张。
     */
    public function open(Request $r, string $action, string $targetType, string $targetId, array $payload, string $reason, array $extra = []): int
    {
        $pid = (int) $payload['product_id'];
        $n = empty($extra['checked']) ? Actions::normalize($action, $extra + ['reason' => $reason], true) : $extra;
        $cols = DualReview::extraColumns(['reason_code' => $n['reason_code'], 'level' => $n['level'], 'urgent' => $n['urgent'], 'internal_note' => $extra['internal_note'] ?? null, 'evidence' => $extra['evidence'] ?? null]);
        $by = MarketContext::userId($r);
        try {
            return DB::transaction(function () use ($r, $action, $targetType, $targetId, $payload, $reason, $cols, $n, $pid, $by) {
                $p = ProductDeletion::lock($pid);
                if ($o = $this->openRow($pid)) {
                    if ($o->expires_at <= Clock::ts()) {
                        DualReview::finish($o, 'EXPIRED', null, null) && $this->tellRequester($o, 'EXPIRED');
                    } else {
                        throw $this->exists($o);
                    }
                }
                $id = (int) DB::table('mkt_dual_reviews')->insertGetId($cols + [
                    'action' => $action, 'target_type' => mb_substr($targetType, 0, 32), 'target_id' => mb_substr($targetId, 0, 64), 'payload' => Clock::json($payload), 'reason' => mb_substr($reason, 0, 500),
                    'requested_by' => $by, 'status' => 'PENDING', 'open_key' => 1, 'product_id' => $pid, 'guard_key' => 'product:'.$pid,
                    'snapshot' => Clock::json(Snapshot::take($p) + ['requested_by_name' => self::userName($r)]), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $exp = Clock::ts($n['urgent'] ? Clock::now()->addHours(self::URGENT_HOURS) : Clock::now()->addDays(self::DAYS));
                DB::table('mkt_dual_reviews')->where('id', $id)->update(['expires_at' => $exp]);
                $this->audit->log($r, 'dual_review.request', 'dual_review', $id, null, ['action' => $action, 'target' => $targetType.':'.$targetId, 'product_id' => $pid, 'payload' => $payload, 'urgent' => $n['urgent']], reason: $reason);
                $this->notify->platform('govern.request.created', ($n['urgent'] ? '【紧急】' : '').'商品「'.$p->title.'」申请'.Actions::label($action),
                    (self::userName($r) ?? '一位同事').'申请'.Actions::label($action).'，原因：'.(Actions::REASONS[$n['reason_code']] ?? '其他').'。请在 '.Disposals::day($exp).' 前处理，过期自动作废。', 'gr:'.$id, GovernNotifier::ADMIN_TODO.'?id='.$id);

                return $id;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ($o = $this->openRow($pid)) ? $this->exists($o) : MarketException::duplicate('这个对象已有一张同类的待审单');
        }
    }

    // ───────────── 批准 / 驳回 / 撤回 ─────────────

    /**
     * $legacy：从旧的双人审批入口来（新页面的开关没开时才走得到），保持旧样子：
     *   查不到员工状态时照旧能批（查到确实离职的仍然拦）；执行不了时报错、单子留着，不标失败。
     */
    public function approve(Request $r, int $id, ?string $note, bool $ack, bool $legacy = false): array
    {
        $me = $this->platformUser($r);
        $cid = MarketContext::companyId($r);
        $pid = (int) $this->row($id)->product_id;
        $out = DB::transaction(function () use ($r, $id, $pid, $me, $cid, $note, $ack, $legacy) {
            $p = ProductDeletion::lock($pid);
            $rv = $this->lockPending($id);
            if (self::same((int) $rv->requested_by, $me)) {
                throw new MarketException('DUAL_REVIEW_REQUIRED', '不能批准自己发起的单，请另一位同事处理', 409);
            }
            if ($rv->expires_at !== null && $rv->expires_at <= Clock::ts()) {
                return $this->end($rv, 'EXPIRED', null, null);
            }
            if (! $this->working($me, $cid, $legacy)) {
                throw MarketException::platformOnly();
            }
            if (! $this->working((int) $rv->requested_by, $cid, $legacy)) {
                return $this->end($rv, 'STALE', $me, '发起人已不是平台的有效管理员');
            }
            $diff = Snapshot::diff(Clock::decode($rv->snapshot), Snapshot::take($p));
            if ($diff !== [] && in_array($rv->action, Actions::LOOSEN, true)) {
                return $this->end($rv, 'STALE', $me, '发起之后商品有变化：'.implode('、', array_column($diff, 'label'))) + ['diff' => $diff];
            }
            if ($diff !== [] && ! $ack) {
                throw new MarketException('CHANGES_NEED_ACK', '发起之后商品有变化，请看过再批准', 409, ['diff' => $diff]);
            }
            $rv->reviewer_id = $me;
            $status = 'EXECUTED';
            try {
                $result = DB::transaction(fn () => DualReview::execute($rv->action, Clock::decode($rv->payload), $rv));
            } catch (Throwable $e) {
                if ($e instanceof DeadlockException || $this->causedByConcurrencyError($e)) {
                    throw $e; // 数据库让我们重来：整个事务重跑，不能当成执行失败
                }
                if ($e instanceof MarketException && ($legacy || in_array($e->errorCode, self::RETRYABLE, true) || $e->status >= 500)) {
                    throw $e;
                }
                $status = 'FAILED';
                $e instanceof MarketException || report($e);
                $result = ['error' => $e instanceof MarketException ? $e->getMessage() : '系统错误，请联系技术人员', 'code' => $e instanceof MarketException ? $e->errorCode : 'INTERNAL_ERROR'];
            }
            $result = (array) $result + ['reviewed_by_name' => self::userName($r)];
            DB::table('mkt_dual_reviews')->where('id', $id)->update(['status' => $status, 'reviewed_by' => $me, 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null,
                'result' => Clock::json($result), 'open_key' => null, 'guard_key' => null, 'updated_at' => now()]);
            $this->audit->log($r, 'dual_review.approve', 'dual_review', $id, ['status' => 'PENDING'], ['status' => $status, 'result' => $result, 'ack_changes' => $diff !== []], reason: $note);
            DualReview::closed($rv, $status);
            $this->tellRequester($rv, $status, $status === 'FAILED' ? (string) $result['error'] : null);

            return ['id' => $id, 'status' => $status, 'result' => $result];
        }, 3);

        app(Emergency::class)->settle($pid);
        if ($out['status'] === 'EXPIRED') {
            throw new MarketException('REQUEST_EXPIRED', '这张单已过期，请重新发起', 409);
        }
        if ($out['status'] === 'STALE') {
            throw new MarketException('REQUEST_STALE', isset($out['diff']) ? '发起之后商品有变化，这张单已失效，请重新发起' : '发起人已不是平台的有效管理员，这张单已失效，请重新发起', 409, ['diff' => $out['diff'] ?? []]);
        }

        return $out;
    }

    private function working(int $userId, int $companyId, bool $legacy): bool
    {
        try {
            return $this->staff->active($userId, $companyId);
        } catch (MarketException $e) {
            if (! $legacy) {
                throw $e;
            }
            Log::warning('govern.legacy_approve_without_staff_check', ['user_id' => $userId]);

            return true;
        }
    }

    /** $legacy：旧页面驳回可以不写原因，也允许发起人自己驳回（等于撤回） */
    public function reject(Request $r, int $id, ?string $note, bool $legacy = false): array
    {
        $me = $this->platformUser($r);
        $note = trim((string) $note);
        if ($note === '' && ! $legacy) {
            throw MarketException::validation(['note' => ['请填写驳回原因']], '请填写驳回原因');
        }

        return $this->closeBy($r, $id, function (object $rv) use ($me, $legacy, $note) {
            $own = self::same((int) $rv->requested_by, $me);
            if ($own && ! $legacy) {
                throw new MarketException('DUAL_REVIEW_REQUIRED', '不能驳回自己发起的单，请用「撤回」', 409);
            }

            return [$own ? 'WITHDRAWN' : 'REJECTED', $me, $note === '' ? null : $note];
        });
    }

    public function withdraw(Request $r, int $id): array
    {
        $me = $this->platformUser($r);

        return $this->closeBy($r, $id, function (object $rv) use ($me) {
            if (! self::same((int) $rv->requested_by, $me)) {
                throw new MarketException('STAFF_FORBIDDEN', '只有发起人能撤回', 403);
            }

            return ['WITHDRAWN', $me, null];
        });
    }

    /** 到期（定时任务）。重复跑、两个进程同时跑都只有一次生效 */
    public function expire(int $id): bool
    {
        $pid = (int) $this->row($id)->product_id;
        $did = DB::transaction(function () use ($id, $pid) {
            ProductDeletion::lock($pid);
            $rv = DB::table('mkt_dual_reviews')->where('id', $id)->lockForUpdate()->first();
            if ($rv->status !== 'PENDING' || $rv->expires_at === null || $rv->expires_at > Clock::ts()) {
                return false;
            }
            $this->end($rv, 'EXPIRED', null, null);

            return true;
        }, 3);
        $did && app(Emergency::class)->settle($pid);

        return $did;
    }

    private function closeBy(Request $r, int $id, callable $decide): array
    {
        $pid = (int) $this->row($id)->product_id;
        $out = DB::transaction(function () use ($r, $id, $pid, $decide) {
            ProductDeletion::lock($pid);
            $rv = $this->lockPending($id);
            [$status, $by, $note] = $decide($rv);
            $out = $this->end($rv, $status, $by, $note);
            $this->audit->log($r, $status === 'REJECTED' ? 'dual_review.reject' : 'dual_review.withdraw', 'dual_review', $id, ['status' => 'PENDING'], ['status' => $status], reason: $note);

            return $out;
        }, 3);
        app(Emergency::class)->settle($pid);

        return $out;
    }

    private function end(object $rv, string $status, ?int $by, ?string $note): array
    {
        if (! DualReview::finish($rv, $status, $by, $note)) {
            throw new MarketException('REQUEST_CLOSED', '这张单已处理', 409);
        }
        $status === 'WITHDRAWN' || $this->tellRequester($rv, $status, $note);

        return ['id' => (int) $rv->id, 'status' => $status];
    }

    // ───────────── 查询 ─────────────

    /** @return array{items: list<array>, total: int, page: int, per_page: int} */
    public function list(Request $r): array
    {
        $tab = (string) $r->query('tab', 'todo');
        $me = MarketContext::userId($r);
        $q = DB::table('mkt_dual_reviews as v')->join('mkt_products as p', 'p.id', '=', 'v.product_id')->select('v.*');
        $mine = $this->sameIds($me);
        switch ($tab) {
            case 'todo':
                $q->where('v.status', 'PENDING')->whereNotIn('v.requested_by', $mine)->where('v.expires_at', '>', Clock::ts())->orderByDesc('v.urgent')->orderBy('v.expires_at');
                break;
            case 'mine':
                $q->whereIn('v.requested_by', $mine)->orderByDesc('v.id');
                break;
            case 'done':
                $q->whereNotIn('v.status', ['PENDING', 'EXECUTING'])->orderByDesc('v.reviewed_at')->orderByDesc('v.id');
                break;
            case 'due_delete':
                $q->join('mkt_product_holds as h', 'h.review_id', '=', 'v.id')->where('h.kind', 'DELETE')->where('h.status', 'ACTIVE')->where('h.delete_due_at', '<=', Clock::ts())->whereNull('p.deleted_at')->orderBy('h.delete_due_at');
                break;
            case 'all':
                $q->orderByDesc('v.id');
                break;
            default:
                throw MarketException::validation(['tab' => ['标签页不对']], '标签页不对');
        }
        foreach (['action' => 'v.action', 'status' => 'v.status', 'product_id' => 'v.product_id'] as $k => $col) {
            $r->filled($k) && $q->whereIn($col, array_slice(explode(',', (string) $r->query($k)), 0, 50));
        }
        $kw = trim((string) $r->query('q', ''));
        $kw !== '' && ProductBoard::whereLike($q, 'p.title', $kw);

        return \App\Support\Api::page($q, $r, fn ($v) => $this->shape($v, $me));
    }

    public function show(int $id, int $me): array
    {
        return $this->shape($this->row($id), $me, true);
    }

    public function shape(object $v, int $me, bool $full = false): array
    {
        $p = DB::table('mkt_products')->where('id', $v->product_id)->first();
        $snap = Clock::decode($v->snapshot);
        $open = $v->status === 'PENDING';
        $now = $open || $full ? Snapshot::take($p) : null;
        $diff = $open ? Snapshot::diff($snap, $now) : [];
        $why = match (true) {
            ! $open => '这张单'.(Actions::REQUEST_STATUS[$v->status] ?? '已处理'),
            $v->expires_at !== null && $v->expires_at <= Clock::ts() => '已过期，请重新发起',
            self::same((int) $v->requested_by, $me) => '不能批准自己发起的单',
            $diff !== [] && in_array($v->action, Actions::LOOSEN, true) => '发起之后商品有变化，批准会失效，请重新发起',
            default => null,
        };
        $due = null;
        if ($v->action === Actions::FORCE_DELETE && $v->status === 'EXECUTED') {
            $h = DB::table('mkt_product_holds')->where('review_id', $v->id)->where('kind', 'DELETE')->first();
            $due = $h === null ? null : app(DueDeletion::class)->state($h, $p, $me);
        }

        $payload = Clock::decode($v->payload);

        return ['id' => (int) $v->id, 'action' => $v->action, 'action_text' => Actions::label($v->action), 'status' => $v->status, 'status_text' => Actions::REQUEST_STATUS[$v->status] ?? $v->status,
            'product' => ['id' => (int) $p->id, 'code' => $p->code, 'title' => $p->title, 'icon' => $p->icon, 'product_type' => $p->product_type, 'status' => $p->status, 'status_text' => Actions::status($p->status), 'deleted_at' => $p->deleted_at,
                'owner' => ProductBoard::owner((int) $p->owner_partner_id)],
            'reason_code' => $v->reason_code, 'reason_text' => Actions::REASONS[$v->reason_code] ?? null, 'reason' => $v->reason, 'internal_note' => $v->internal_note, 'level' => $v->level, 'level_text' => Actions::LEVELS[$v->level] ?? null,
            'evidence' => Clock::decode($v->evidence), 'urgent' => (bool) $v->urgent, 'payload' => $payload,
            'stranded' => $full ? app(PaidNotInstalled::class)->forAction((string) $v->action, $p, $payload) : null, 'stranded_plan' => $payload['stranded_plan'] ?? null,
            'requested_by' => (int) $v->requested_by, 'requested_by_name' => $snap['requested_by_name'] ?? null, 'is_mine' => self::same((int) $v->requested_by, $me), 'created_at' => (string) $v->created_at, 'expires_at' => $v->expires_at,
            'reviewed_by' => $v->reviewed_by !== null ? (int) $v->reviewed_by : null, 'reviewed_by_name' => Clock::decode($v->result)['reviewed_by_name'] ?? null, 'reviewed_at' => $v->reviewed_at, 'review_note' => $v->review_note,
            'result' => $v->result !== null ? Clock::decode($v->result) : null, 'snapshot' => $snap, 'now' => $now, 'diff' => $diff, 'can_approve' => $why === null, 'why_not' => $why,
            'can_withdraw' => $open && self::same((int) $v->requested_by, $me), 'due_delete' => $due];
    }

    public function brief(object $o): array
    {
        return ['review_id' => (int) $o->id, 'action' => $o->action, 'action_text' => Actions::label($o->action), 'requested_by' => (int) $o->requested_by,
            'requested_by_name' => Clock::decode($o->snapshot)['requested_by_name'] ?? null, 'urgent' => (bool) $o->urgent, 'expires_at' => $o->expires_at];
    }

    public function openRow(int $productId): ?object
    {
        return DB::table('mkt_dual_reviews')->where('guard_key', 'product:'.$productId)->first();
    }

    public static function same(int $a, int $b): bool
    {
        return $a > 0 && ($a === $b || \Jdy2\OpsClient\SameStaff::same($a, $b));
    }

    /** 网关按登录身份写的显示名（rawurlencode）；只用来显示，判断身份只认编号 */
    public static function userName(Request $r): ?string
    {
        $n = trim(strip_tags(rawurldecode((string) $r->headers->get('X-User-Name', ''))));

        return $n !== '' && mb_check_encoding($n, 'UTF-8') ? mb_substr($n, 0, 40) : null;
    }

    public function tellRequester(object $rv, string $status, ?string $why = null): void
    {
        $t = DB::table('mkt_products')->where('id', $rv->product_id)->value('title');
        $this->notify->user('govern.request.closed', (int) $rv->requested_by, '您发起的「'.Actions::label($rv->action).'」：'.(Actions::REQUEST_STATUS[$status] ?? $status),
            '商品「'.$t.'」。'.($why !== null && $why !== '' ? '说明：'.$why : '').($status === 'EXPIRED' || $status === 'STALE' || $status === 'FAILED' ? ' 需要的话请重新发起。' : ''), 'grc:'.$rv->id, GovernNotifier::ADMIN_TODO.'?id='.$rv->id);
    }

    // ───────────── 内部 ─────────────

    /** @return array{0: object, 1: string, 2: array, 3: array} 商品、动作、规范后的原因、payload */
    private function checked(array $in): array
    {
        $action = (string) ($in['action'] ?? '');
        if (! in_array($action, Actions::REQUESTABLE, true)) {
            throw MarketException::validation(['action' => ['不支持的动作']], '不支持的动作');
        }
        $p = DB::table('mkt_products')->where('id', (int) ($in['product_id'] ?? 0))->first() ?? throw MarketException::productNotFound();
        $n = Actions::normalize($action, $in);
        Actions::evidence($in['evidence'] ?? null);
        $payload = ['product_id' => (int) $p->id];
        if ($action === Actions::RECALL) {
            $v = DB::table('mkt_product_versions')->where('id', (int) ($in['version_id'] ?? 0))->where('product_id', $p->id)->first() ?? throw MarketException::validation(['version_id' => ['请选择要召回的版本']], '请选择要召回的版本');
            if (! in_array($v->review_status, ['RELEASED', 'SUPERSEDED'], true)) {
                throw MarketException::stateConflict((string) $v->review_status, ['RELEASED', 'SUPERSEDED'], $v->review_status === 'YANKED' ? '这个版本已经召回了' : '只能召回已发布的版本');
            }
            $payload += ['version_id' => (int) $v->id, 'stop_sale' => filter_var($in['stop_sale'] ?? false, FILTER_VALIDATE_BOOL)];
            // 给客户看的说明；没填就用原因分类，不能留空——留空时召回会把内部说明发给客户
            $pub = GovernNotifier::plain((string) ($in['public_reason'] ?? ''));
            $payload['public_reason'] = $pub !== '' ? mb_substr($pub, 0, 300) : ($n['reason_code'] === 'OTHER' ? '这个版本有问题' : Actions::REASONS[$n['reason_code']]);
        } else {
            if ((int) $p->owner_partner_id === 0) {
                throw MarketException::stateConflict((string) $p->status, [], '平台自己的商品直接操作，不用申请');
            }
            if ($why = self::whyNot($p, $action, app(ProductHolds::class)->active((int) $p->id))) {
                throw MarketException::stateConflict((string) $p->status, [], $why);
            }
            $action === Actions::FORCE_DELETE && $n['urgent'] && $payload['immediate'] = true;
            $pub = GovernNotifier::plain((string) ($in['public_reason'] ?? ''));
            $action === Actions::FORCE_DELETE && $pub !== '' && $payload['public_reason'] = mb_substr($pub, 0, 300);
        }

        return [$p, $action, $n, $payload];
    }

    /** 这个动作现在能不能发起；列表按钮和发起校验共用。返回 null = 可以 @param array<string, object> $holds */
    public static function whyNot(object $p, string $action, array $holds): ?string
    {
        $del = $p->deleted_at !== null;
        $st = (string) $p->status;

        return match ($action) {
            Actions::OFF_SHELF => match (true) {
                $del => '商品已删除',
                isset($holds['OFF']) || isset($holds['DELETE']) => '平台已经下架了',
                ! in_array($st, ['ON_SALE', 'PAUSED', 'OFF_SHELF', 'APPROVED', 'FORCE_DELISTED'], true) => '商品现在是「'.Actions::status($st).'」，不用下架',
                default => null,
            },
            Actions::PAUSE => match (true) {
                $del => '商品已删除',
                isset($holds['EMERGENCY']) && $st === 'PAUSED' => null,
                $st !== 'ON_SALE' => '只有在售的商品能暂停',
                default => null,
            },
            Actions::RELIST => match (true) {
                $del => '商品已删除，请先找回',
                isset($holds['DELETE']) => '商品等待删除，请先走「找回」',
                isset($holds['EMERGENCY']) => '商品正在紧急暂停，请先处理那张单',
                ! in_array($st, ['APPROVED', 'PAUSED', 'OFF_SHELF', 'FORCE_DELISTED'], true) => '商品现在是「'.Actions::status($st).'」，不能上架',
                default => SaleCheck::blocker($p),
            },
            Actions::FORCE_DELETE => match (true) {
                $del => '商品已删除',
                isset($holds['DELETE']) => '已经在等待删除了',
                default => null,
            },
            Actions::RESTORE => $del || isset($holds['DELETE']) ? null : '商品没有删除',
            default => null,
        };
    }

    /** 召回当前版本后会换成哪个；和 VersionRecall 的选法一样 */
    public static function replacement(object $p, int $versionId): ?object
    {
        $v = DB::table('mkt_product_versions')->where('id', $versionId)->first();

        return DB::table('mkt_product_versions')->where('product_id', $p->id)->where('id', '<>', $v->id)->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])
            ->where(fn ($q) => $v->edition === null ? $q->whereNull('edition') : $q->where('edition', $v->edition))->whereNotNull('package_sha256')->where('package_sha256', '<>', '')
            ->orderByDesc('version_no')->orderByDesc('id')->first(['id', 'version']);
    }

    private function recallPreview(object $p, int $versionId, bool $stop): array
    {
        $v = DB::table('mkt_product_versions')->where('id', $versionId)->first();
        $cur = (int) $p->current_version_id === $versionId;
        $rep = $cur && ! $stop ? self::replacement($p, $versionId) : null;

        return ['version_id' => $versionId, 'version' => $v->version, 'is_current' => $cur, 'stop_sale' => $stop, 'replacement' => $rep !== null ? ['id' => (int) $rep->id, 'version' => $rep->version] : null,
            'companies' => DB::table('lic_installations')->where('product_id', $p->id)->where('version_id', $versionId)->whereIn('state', ['INSTALLING', 'ACTIVE', 'PARTIAL'])->distinct()->count('company_id')];
    }

    private function exists(object $o): MarketException
    {
        $who = Clock::decode($o->snapshot)['requested_by_name'] ?? null;

        return new MarketException('REQUEST_EXISTS', '这个商品已有一张待审批的单'.($who !== null ? '（'.$who.'发起）' : '').'，请先处理它', 409, $this->brief($o));
    }

    private function row(int $id): object
    {
        return DB::table('mkt_dual_reviews')->where('id', $id)->whereNotNull('product_id')->first() ?? throw MarketException::notFound('处理单不存在');
    }

    private function lockPending(int $id): object
    {
        $rv = DB::table('mkt_dual_reviews')->where('id', $id)->lockForUpdate()->first();
        if ($rv->status !== 'PENDING') {
            throw new MarketException($rv->status === 'EXPIRED' ? 'REQUEST_EXPIRED' : 'REQUEST_CLOSED', $rv->status === 'EXPIRED' ? '这张单已过期，请重新发起' : '这张单已处理', 409, ['status' => $rv->status]);
        }

        return $rv;
    }

    private function platformUser(Request $r): int
    {
        $me = MarketContext::userId($r);
        if ($me <= 0 || $r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }

        return $me;
    }

    /** 自己的编号 + 同一员工的其他账号（只在出现过的发起人里找） @return list<int> */
    private function sameIds(int $me): array
    {
        $ids = DB::table('mkt_dual_reviews')->whereNotNull('product_id')->distinct()->pluck('requested_by')->map(fn ($x) => (int) $x)->filter(fn ($x) => self::same($x, $me))->values()->all();

        return array_values(array_unique([$me, ...$ids]));
    }
}
