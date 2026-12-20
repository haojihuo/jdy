<?php

namespace App\Domain\Guide\Config;

use App\Acl\AclService;
use App\Domain\Guide\Models\GuideCard;
use App\Domain\Guide\Models\GuideTurn;
use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\StaffReview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Jdy2\OpsClient\SameStaff;
use Throwable;

/**
 * 确认卡的一生：出卡 → 本人同意 → （L3 第二个人审核）→ 执行 → 回读真实值。
 * 执行的只有库里存的内容；请求里除了卡号和版本，什么都不读。
 */
class CardService
{
    /** 本功能自己的审核单；没有原生双审通道的 L3 走这里 */
    public const LOCAL = 'local';

    /** 本功能审核单：reviewApprove 一位通过就执行；改审核流程时一起改 */
    public const REQUIRED_APPROVALS = 1;

    private const MAX_STEPS = 10;

    private const NO_REVIEWER = ['reviewer_id' => null, 'reviewer_staff_id' => null, 'reviewer_name' => null, 'reviewed_at' => null, 'review_note' => null];

    public function __construct(private readonly CardStore $store) {}

    public static function enabled(): bool
    {
        return (bool) config('guide.config.enabled', false);
    }

    /**
     * 出一组卡：一张卡一件事，按顺序编号。有一项不合格就一张都不出，原因退给模型。
     *
     * @param  list<mixed>  $changes
     * @return list<GuideCard>
     */
    public function propose(Caller $by, GuideTurn $turn, array $changes, string $said, FileReader $files): array
    {
        if ($changes === [] || count($changes) > self::MAX_STEPS) {
            throw new ActionRejected('一次要有 1 到 '.self::MAX_STEPS.' 项改动');
        }
        if (GuideCard::query()->where('turn_id', $turn->id)->exists()) {
            throw new ActionRejected('这一轮已经出过卡了，请让用户先处理');
        }
        $drafts = [];
        $touched = [];
        foreach (array_values($changes) as $i => $c) {
            $c = is_array($c) ? $c : [];
            $n = $i + 1;
            try {
                $d = ConfigActions::draft($by->api, (string) (is_string($c['action'] ?? null) ? $c['action'] : ''), (string) (is_scalar($c['target'] ?? null) ? $c['target'] : ''), is_array($c['values'] ?? null) ? $c['values'] : []);
            } catch (ActionRejected $e) {
                throw new ActionRejected("第 {$n} 项不行：".$e->getMessage());
            }
            foreach (array_keys($d['after']) as $k) {
                if (isset($touched[$d['object_key'].'|'.$k])) {
                    throw new ActionRejected("第 {$n} 项和前面改的是同一个地方，请合并");
                }
                $touched[$d['object_key'].'|'.$k] = true;
            }
            $d['view'] = self::trace($d['view'], (array) $c['values'], $said, $files->contents());
            $d['view']['required_approvals'] = ConfigActions::requiredApprovals($by->api, $d['action']);
            $d['view']['unread'] = $files->gaps($d['view']['sources']);
            if ($d['view']['unread'] !== []) {
                $d['view']['warnings'][] = ['code' => 'PARTIAL_FILE', 'text' => implode('；', array_map(FileReader::say(...), $d['view']['unread'])).'。没读的内容没有算进这张卡，请核对'];
            }
            $reason = is_string($c['reason'] ?? null) ? trim(Forbidden::mask($c['reason'])) : '';
            $drafts[] = $d + ['reason' => mb_substr('平台 AI 配置助手：'.($reason !== '' ? $reason : $d['view']['title']), 0, 300)];
        }

        return DB::transaction(function () use ($by, $turn, $drafts): array {
            // 同一个对话里对同一个对象重新出卡：旧的没点过的作废，免得两张都能点
            foreach (GuideCard::query()->where('session_id', $turn->session_id)->where('status', 'pending')->whereIn('object_key', array_column($drafts, 'object_key'))->get() as $old) {
                $this->store->move($old, ['pending'], 'stale', ['error' => '已经有新的卡代替这一张，没有执行'], $by);
            }
            $cards = [];
            foreach ($drafts as $i => $d) {
                $cards[] = $card = GuideCard::query()->create([
                    'company_id' => $by->companyId, 'session_id' => $turn->session_id, 'turn_id' => $turn->id, 'user_id' => $by->userId, 'user_name' => $by->name,
                    'step' => $i + 1, 'steps' => count($drafts), 'status' => 'pending', 'version' => 1,
                    'expires_at' => $i === 0 ? now()->addMinutes(CardStore::ttl()) : null,
                ] + $d);
                $this->store->log($card, 'proposed', $by, ['said' => mb_substr($turn->question, 0, 1000), 'action' => $card->action, 'target' => $card->target, 'before' => $card->before, 'after' => $card->after, 'level' => $card->level, 'sources' => $card->view['sources'] ?? []]);
            }

            return $cards;
        });
    }

    /** 本人点「同意执行」 */
    public function approve(Caller $by, GuideCard $card, int $version): GuideCard
    {
        if ($card->version !== $version) {
            throw new ContentException(409, 'CARD_VERSION', '这张卡已经变了，请看最新内容再决定');
        }
        if ($card->status !== 'pending') {
            throw new ContentException(409, 'CARD_NOT_PENDING', '这张卡已经处理过了');
        }
        if (($why = $this->blocked($card)) !== '') {
            throw new ContentException(409, 'CARD_BLOCKED', $why);
        }
        if ($card->expires_at !== null && $card->expires_at->isPast()) {
            $this->store->move($card, ['pending'], 'expired');
            throw new ContentException(410, 'CARD_EXPIRED', '这张卡过期了，没有执行，请让助手重新准备');
        }
        if ($card->level >= 3) {
            StaffReview::assertRequester($by->userId); // 要第二个人审核的：发起人没登记就别提交，免得没人能批
        }
        if ($card->level >= 2) {
            $this->verified($by);
        }
        if (! $this->store->move($card, ['pending'], 'executing', ['open_key' => $card->object_key, 'decided_at' => now(), 'staff_id' => $by->verifiedStaffId], $by, ['agreed' => true])) {
            throw new ContentException(409, 'CARD_NOT_PENDING', '这张卡已经处理过了');
        }
        $now = $this->fresh($by, $card, 'pending');

        // 按现在的真实情况再算一次等级：只会升，不会降
        $judged = ConfigActions::judge($card->action, $now, $card->before, $card->after);
        if ($judged['level'] > $card->level) {
            if (($judged['level'] >= 2 && $by->verifiedStaffId === null) || ($judged['level'] >= 3 && SameStaff::problem($by->userId) !== null)) {
                $this->store->move($card, ['executing'], 'stale', ['error' => '影响范围变大了，这张卡作废，没有执行', 'next' => '请让助手按最新情况重新准备'], $by);
                throw new ContentException(409, 'STALE_VALUE', '影响范围变大了，这张卡作废，没有执行');
            }
            GuideCard::query()->whereKey($card->id)->toBase()->update(['level' => $judged['level'], 'view' => json_encode(['level_reason' => $judged['view']['level_reason'], 'warnings' => [...$judged['view']['warnings'], ...array_values(array_filter($card->view['warnings'] ?? [], static fn (array $w): bool => in_array($w['code'], ['DERIVED', 'PARTIAL_FILE'], true)))], 'impact' => $judged['view']['impact']] + $card->view, JSON_UNESCAPED_UNICODE)]);
            $card->refresh();
        }
        if ($card->level >= 3) {
            return ConfigActions::native($card->action) !== null ? $this->submitNative($by, $card, $now) : $this->submitLocal($by, $card);
        }

        return $this->perform($by, $card, $now);
    }

    public function decline(Caller $by, GuideCard $card, int $version): GuideCard
    {
        if ($card->version !== $version) {
            throw new ContentException(409, 'CARD_VERSION', '这张卡已经变了，请看最新内容再决定');
        }
        if (! $this->store->move($card, ['pending'], 'rejected', ['decided_at' => now()], $by)) {
            throw new ContentException(409, 'CARD_NOT_PENDING', '这张卡已经处理过了');
        }

        return $card;
    }

    /** 第二个人通过：用他自己的身份执行 */
    public function reviewApprove(Caller $by, GuideCard $card, ?string $note): GuideCard
    {
        $this->reviewable($card);
        $this->secondPerson($by, $card);
        StaffReview::assertPair((int) $card->user_id, $by->userId);
        $this->verified($by);
        if ($by->verifiedStaffId === $card->staff_id) {
            throw $this->twoPerson();
        }
        if (! $this->requesterStillAdmin($card)) {
            $this->store->move($card, ['reviewing'], 'failed', ['error' => '发起人已经不是平台管理员，没有执行', 'next' => '请由现任管理员重新发起'], $by);
            throw new ContentException(403, 'FORBIDDEN', '发起人已经不是平台管理员，这项改动作废，没有执行');
        }
        $who = ['reviewer_id' => $by->userId, 'reviewer_staff_id' => $by->verifiedStaffId, 'reviewer_name' => $by->name, 'reviewed_at' => now(), 'review_note' => $note === null ? null : mb_substr($note, 0, 500)];
        if (! $this->store->move($card, ['reviewing'], 'executing', $who, $by, ['review' => 'approved'])) {
            throw $this->notPending();
        }
        $now = $this->fresh($by, $card, 'reviewing');

        return $this->perform($by, $card, $now);
    }

    public function reviewReject(Caller $by, GuideCard $card, string $reason): GuideCard
    {
        $this->reviewable($card);
        $this->secondPerson($by, $card);
        $this->needReason($reason);
        if (! $this->store->move($card, ['reviewing'], 'review_rejected', ['reviewer_id' => $by->userId, 'reviewer_name' => $by->name, 'reviewed_at' => now(), 'review_note' => mb_substr($reason, 0, 500), 'next' => '原来的设置没有变；还想改就让助手按现在的情况重新准备'], $by)) {
            throw $this->notPending();
        }

        return $card;
    }

    /** 撤回和审核通过抢同一行：只有一个能成 */
    public function withdraw(Caller $by, GuideCard $card, string $reason): GuideCard
    {
        $this->reviewable($card);
        if ($card->user_id !== $by->userId) {
            throw new ContentException(403, 'NOT_REQUESTER', '只有发起人能撤回');
        }
        if (! $this->store->move($card, ['reviewing'], 'withdrawn', ['review_note' => $reason === '' ? null : mb_substr($reason, 0, 500), 'next' => '没有执行任何改动；还想改就让助手按现在的情况重新准备'], $by)) {
            throw $this->notPending();
        }

        return $card;
    }

    /** 页面来查状态时顺手对账：过期、结果不明、原生审核有没有结果。只读平台接口，从不重发写请求。 */
    public function refresh(Caller $by, GuideCard $card): GuideCard
    {
        try {
            if (in_array($card->status, ['pending', 'reviewing'], true) && $card->expires_at !== null && $card->expires_at->isPast()) {
                $this->store->move($card, [$card->status], 'expired', ['next' => '没有执行；还想改就让助手重新准备']);
            } elseif ($card->status === 'executing' && $card->updated_at->lt(now()->subSeconds(180))) {
                // 执行中进程没了：sent_at 为空说明写请求还没发出去
                $card->sent_at === null
                    ? $this->store->move($card, ['executing'], 'failed', ['error' => '执行前中断了，没有改动', 'next' => '请让助手重新准备'])
                    : $this->store->move($card, ['executing'], 'unknown', ['error' => '执行中断了，正在核对真实结果']);
            }
            if ($card->status === 'unknown' && Cache::add('guide-card:poll:'.$card->id, 1, 3)) {
                $this->settle($by, $card);
            } elseif ($card->status === 'reviewing' && $card->review_channel !== self::LOCAL && Cache::add('guide-card:poll:'.$card->id, 1, 10)) {
                $this->pollNative($by, $card);
            }
            if (in_array($card->status, ['pending', 'reviewing'], true) && ConfigActions::native($card->action) !== null && Cache::add('guide-card:approvals:'.$card->id, 1, 30)) {
                $this->syncApprovals($by, $card);
            }
        } catch (ContentException|ActionRejected $e) {
            Log::info('guide.config.refresh_skipped', ['card_id' => $card->id, 'error' => $e->getMessage()]);
        }

        return $card;
    }

    /** 审核人数以审核通道现在的规则为准；只改展示，不动版本 */
    private function syncApprovals(Caller $by, GuideCard $card): void
    {
        $n = ConfigActions::requiredApprovals($by->api, $card->action);
        if ($n !== ($card->view['required_approvals'] ?? null)) {
            GuideCard::query()->whereKey($card->id)->toBase()->update(['view' => json_encode(['required_approvals' => $n] + $card->view, JSON_UNESCAPED_UNICODE)]);
            $card->refresh();
        }
    }

    public function blocked(GuideCard $card): string
    {
        if ($card->step <= 1) {
            return '';
        }
        $prev = GuideCard::query()->where('turn_id', $card->turn_id)->where('step', '<', $card->step)->where('status', '!=', 'done')->orderBy('step')->first(['step', 'status']);

        return match (true) {
            $prev === null => '',
            in_array($prev->status, GuideCard::FINAL, true) => "第 {$prev->step} 步没有完成，这一步先停下",
            $prev->status === 'reviewing' => "等第 {$prev->step} 步审核通过后，才能做这一步",
            default => "先完成第 {$prev->step} 步，才能做这一步",
        };
    }

    /** @return array<string, mixed> 形状见 vueweb service/api/ai-guide-config.ts */
    public function present(GuideCard $c): array
    {
        $v = (array) $c->view;

        return [
            'id' => $c->id, 'version' => $c->version, 'session_id' => $c->session_id, 'turn_id' => $c->turn_id, 'step' => $c->step, 'steps' => $c->steps,
            'action' => $c->action, 'title' => $v['title'], 'summary' => $v['summary'], 'level' => 'L'.$c->level, 'level_reason' => $v['level_reason'], 'status' => $c->status,
            'rows' => $v['rows'], 'impact' => $v['impact'], 'effective' => $c->level === 3 ? '审核通过后执行。'.$v['effective'] : $v['effective'], 'undo' => $v['undo'], 'cost' => $v['cost'], 'warnings' => $v['warnings'],
            'sources' => $v['sources'] ?? [], 'unread' => $v['unread'] ?? [], 'verify' => $c->level >= 2, 'blocked' => $c->status === 'pending' ? $this->blocked($c) : '',
            'review' => $c->review_channel === null ? null : [
                'id' => $c->review_channel === self::LOCAL ? $c->id : $c->review_ref,
                'link' => $c->review_channel === self::LOCAL ? ['label' => '审核这项改动', 'path' => '/platform-manage/guide-chat?review='.$c->id] : ConfigActions::nativeLink($c->action),
                'submitted_at' => $c->review_at?->toIso8601String(), 'reviewer_name' => $c->reviewer_name, 'reviewed_at' => $c->reviewed_at?->toIso8601String(), 'note' => $c->review_note,
            ],
            'required_approvals' => $c->level < 3 ? null : (ConfigActions::native($c->action) === null ? self::REQUIRED_APPROVALS : ($v['required_approvals'] ?? null)),
            'result' => $c->result, 'error' => (string) $c->error, 'next' => (string) $c->next,
            'expires_at' => $c->expires_at?->toIso8601String(), 'decided_at' => $c->decided_at?->toIso8601String(), 'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> 平台通用双审组件的形状（product/admin-handoff/X4） */
    public function presentChange(GuideCard $c, Caller $viewer): array
    {
        $v = (array) $c->view;
        $mine = $c->user_id === $viewer->userId;
        $open = $c->status === 'reviewing';

        return [
            'id' => $c->id,
            'status' => match ($c->status) {
                'reviewing' => 'pending', 'review_rejected' => 'rejected', 'withdrawn', 'expired', 'stale' => 'withdrawn', default => 'approved',
            },
            'title' => $v['title'], 'summary' => $v['summary'],
            'effect' => $v['impact']['text'].'。'.$v['effective'].'。'.implode('；', array_column($v['warnings'], 'text')),
            'subject' => ['type' => 'guide_config', 'id' => $c->object_key, 'label' => $v['title']],
            'note' => $c->reason, 'requested_by' => $c->user_id, 'requested_by_name' => $c->user_name, 'requested_at' => $c->review_at?->toIso8601String(), 'requested_by_me' => $mine,
            'reviewed_by' => $c->reviewer_id, 'reviewed_by_name' => $c->reviewer_name, 'reviewed_at' => $c->reviewed_at?->toIso8601String(), 'review_note' => $c->review_note,
            'diff' => array_map(static fn (array $r): array => ['key' => $r['key'], 'label' => $r['label'], 'kind' => 'value', 'before' => $r['before'], 'after' => $r['after']], $v['rows']),
            'actions' => ['approve' => $open && ! self::same($viewer, $c), 'reject' => $open && ! self::same($viewer, $c), 'withdraw' => $open && $mine],
            'meta' => ['card_id' => $c->id, 'card_status' => $c->status, 'action' => $c->action, 'sources' => $v['sources'] ?? [], 'error' => $c->error],
        ];
    }

    // ---------- 执行 ----------

    /** 重新读现状并和卡上的「改前」比。读不到就退回原状态，变了就作废。 */
    private function fresh(Caller $by, GuideCard $card, string $back): array
    {
        try {
            $now = ConfigActions::current($by->api, $card->action, $card->target);
        } catch (ContentException $e) {
            if ($e->status === 403 && $back === 'pending') {
                $this->store->move($card, ['executing'], 'failed', ['error' => '没有这项操作的权限，没有执行', 'next' => '请让有权限的同事来操作'], $by);
            } elseif ($e->status === 404) {
                $this->stale($by, $card);
            } else {
                // 审核人没权限也走这里：单子还在，换一位有权限的人来审
                $this->store->move($card, ['executing'], $back, $back === 'pending' ? ['open_key' => null, 'decided_at' => null] : self::NO_REVIEWER, $by, ['read_failed' => true]);
            }
            throw $e;
        } catch (ActionRejected) {
            $this->stale($by, $card);
        }
        $before = array_filter($card->before, static fn ($v): bool => $v !== null);
        if (array_diff(array_keys($card->after), array_keys($now['fields'])) !== [] || ! ConfigActions::matches($now['state'], $before)) {
            $this->stale($by, $card);
        }

        return $now;
    }

    private function stale(Caller $by, GuideCard $card): never
    {
        $this->store->move($card, ['executing'], 'stale', ['error' => '这项设置刚被改过，这张卡作废了，没有执行', 'next' => '请让助手按现在的情况重新准备'], $by);
        throw new ContentException(409, 'STALE_VALUE', '这项设置刚被改过，这张卡作废了，没有执行');
    }

    private function perform(Caller $by, GuideCard $card, array $now): GuideCard
    {
        $r = $this->send($by, $card, $now);
        if ($r['unsure']) {
            $this->store->move($card, ['executing'], 'unknown', ['error' => '平台没有及时答复，正在核对真实结果'], $by);
            $this->settleQuietly($by, $card);

            return $card;
        }
        if (! $r['ok']) {
            if ($card->review_channel === self::LOCAL && in_array($r['status'], [401, 403, 428], true)) {
                // 平台在入口就拒了审核人，什么都没写：单子退回等审核，换一位有权限的人
                $this->store->move($card, ['executing'], 'reviewing', self::NO_REVIEWER + ['sent_at' => null], $by, ['code' => $r['code'], 'http' => $r['status']]);
                throw new ContentException(403, 'FORBIDDEN', '你没有这项操作的权限，没有执行；这张单还在等审核');
            }

            return $this->refused($by, $card, $r);
        }
        $id = $card->action === 'guide_entry.create' ? (string) ($r['data']['id'] ?? '') : '';
        try {
            $real = $id !== '' ? ConfigActions::current($by->api, 'guide_entry.update', $id)['state'] : $this->realState($by, $card);
        } catch (ContentException|ActionRejected) {
            $real = null;
        }
        if ($real === null || ! ConfigActions::matches($real, $card->after)) {
            $this->store->move($card, ['executing'], 'unknown', ['error' => '平台说改好了，但还没核对到新值'], $by);

            return $card;
        }
        $this->finish($by, $card, ['executing']);

        return $card;
    }

    /** 写请求只在这里发出，一张卡最多发一次：sent_at 为空才发 */
    private function send(Caller $by, GuideCard $card, array $now): array
    {
        [$method, $path, $body] = ConfigActions::request($card->action, $card->target, $card->before, $card->after, $now, $card->reason);
        if (GuideCard::query()->whereKey($card->id)->whereNull('sent_at')->toBase()->update(['sent_at' => now()]) !== 1) {
            throw new ContentException(409, 'CARD_NOT_PENDING', '这张卡已经执行过了');
        }
        $card->refresh();

        return $by->api->write($method, $path, $body);
    }

    /** @param array{code: string, message: string, status: int} $r */
    private function refused(Caller $by, GuideCard $card, array $r): GuideCard
    {
        $stale = in_array($r['code'], ['STALE_VALUE', 'STALE_VERSION', 'GUIDE_STALE'], true);
        $next = match (true) {
            $stale => '请让助手按现在的情况重新准备',
            in_array($r['status'], [401, 403, 428], true) => '请让有权限的同事来操作',
            default => '按提示调整后，让助手重新准备',
        };
        $this->store->move($card, ['executing'], $stale ? 'stale' : 'failed', ['error' => $stale ? '这项设置刚被改过，这张卡作废了，没有执行' : mb_substr(ConfigActions::plain($r['message']), 0, 400), 'next' => $next], $by, ['code' => $r['code'], 'http' => $r['status']]);

        return $card;
    }

    /** 结果不明：只看真实值。两分钟内还是旧值就继续等，免得请求还在路上就说失败 */
    private function settle(Caller $by, GuideCard $card): void
    {
        $late = $card->sent_at === null || $card->sent_at->lt(now()->subSeconds(120));
        if ($card->review_channel !== null && $card->review_channel !== self::LOCAL) {
            $s = ConfigActions::nativeStatus($by->api, $card->action, $card->target, $card->after, $card->review_ref, $card->user_id);
            if ($s !== null) {
                $this->store->move($card, ['unknown'], 'reviewing', ['review_ref' => $s['ref'], 'error' => null], $by);
            } elseif ($late) {
                $this->store->move($card, ['unknown'], 'failed', ['error' => '没有提交成功，原来的设置没有变', 'next' => '请让助手重新准备'], $by);
            }

            return;
        }
        $real = $this->realState($by, $card);
        if ($real !== null && ConfigActions::matches($real, $card->after)) {
            $this->finish($by, $card, ['unknown']);
        } elseif ($late) {
            $same = $real === null || ConfigActions::matches($real, array_filter($card->before, static fn ($v): bool => $v !== null));
            $this->store->move($card, ['unknown'], 'failed', $same
                ? ['error' => '没有改成，原来的设置没有变', 'next' => '请让助手重新准备']
                : ['error' => '现在的值既不是改前的，也不是要改成的，可能有人同时改了', 'next' => '请到对应页面看一下现在的值，再决定要不要改'], $by);
        }
    }

    private function settleQuietly(Caller $by, GuideCard $card): void
    {
        try {
            $this->settle($by, $card);
        } catch (ContentException|ActionRejected) {
            // 现在读不到，等页面下次来查
        }
    }

    private function realState(Caller $by, GuideCard $card): ?array
    {
        return ConfigActions::creates($card->action)
            ? ConfigActions::created($by->api, $card->action, $card->target, $card->after)
            : ConfigActions::current($by->api, $card->action, $card->target)['state'];
    }

    /** 结果里的值都是核对过真实现状的 @param list<string> $from */
    private function finish(Caller $by, GuideCard $card, array $from): void
    {
        $this->store->move($card, $from, 'done', ['result' => ['message' => '改好了，已核对真实值', 'rows' => $card->view['rows']], 'error' => null, 'next' => null], $by);
    }

    // ---------- 审核 ----------

    private function submitLocal(Caller $by, GuideCard $card): GuideCard
    {
        $this->store->move($card, ['executing'], 'reviewing', ['review_channel' => self::LOCAL, 'review_at' => now(), 'expires_at' => now()->addDays(max(1, (int) config('guide.config.review_ttl_days', 7))), 'next' => '已提交，等第二个人审核'], $by);

        return $card;
    }

    private function submitNative(Caller $by, GuideCard $card, array $now): GuideCard
    {
        GuideCard::query()->whereKey($card->id)->toBase()->update(['review_channel' => ConfigActions::native($card->action), 'review_at' => now()]);
        $r = $this->send($by, $card, $now);
        $ref = $r['ok'] ? ConfigActions::nativeRef($card->action, $r['data']) : null;
        if ($r['unsure'] || ($r['ok'] && $ref === null)) {
            $this->store->move($card, ['executing'], 'unknown', ['error' => '还不确定有没有提交成功，正在核对'], $by);
            $this->settleQuietly($by, $card);

            return $card;
        }
        if (! $r['ok']) {
            return $this->refused($by, $card, $r);
        }
        $this->store->move($card, ['executing'], 'reviewing', ['review_ref' => $ref, 'expires_at' => null, 'next' => '已提交，等审核人通过'], $by);

        return $card;
    }

    private function pollNative(Caller $by, GuideCard $card): void
    {
        $s = ConfigActions::nativeStatus($by->api, $card->action, $card->target, $card->after, $card->review_ref, $card->user_id);
        if ($s === null || $s['status'] === 'pending') {
            return;
        }
        $who = ['reviewer_id' => $s['by'], 'reviewer_name' => $s['name'], 'reviewed_at' => $s['at'] === null ? null : \Illuminate\Support\Carbon::parse($s['at']), 'review_note' => $s['note'] === null ? null : mb_substr((string) $s['note'], 0, 500)];
        if ($s['status'] === 'approved') {
            $real = $this->realState($by, $card);
            if ($real !== null && ConfigActions::matches($real, $card->after)) {
                GuideCard::query()->whereKey($card->id)->toBase()->update($who);
                $this->finish($by, $card, ['reviewing']);
            } elseif ($card->review_at->lt(now()->subMinutes(10)) && ($who['reviewed_at'] === null || $who['reviewed_at']->lt(now()->subMinutes(10)))) {
                $this->store->move($card, ['reviewing'], 'failed', $who + ['error' => '审核通过了，但现在的值不是要改成的值，可能后来又被改过', 'next' => '请到审核页面看一下'], $by);
            }

            return;
        }
        $to = ['rejected' => 'review_rejected', 'withdrawn' => 'withdrawn'][$s['status']] ?? 'failed';
        $this->store->move($card, ['reviewing'], $to, $who + ($to === 'failed' ? ['error' => '审核通过后没有执行成功，原来的设置没有变', 'next' => '请到配置变更单看具体原因'] : ['next' => '原来的设置没有变；还想改就让助手重新准备']), $by);
    }

    private function reviewable(GuideCard $card): void
    {
        if ($card->review_channel !== self::LOCAL) {
            throw new ContentException(404, 'CHANGE_NOT_FOUND', '没有这张审核单');
        }
        if ($card->status === 'reviewing' && $card->expires_at !== null && $card->expires_at->isPast()) {
            $this->store->move($card, ['reviewing'], 'expired');
        }
        if ($card->status !== 'reviewing') {
            throw $this->notPending();
        }
    }

    private function secondPerson(Caller $by, GuideCard $card): void
    {
        if ($by->userId <= 0 || self::same($by, $card)) {
            throw $this->twoPerson();
        }
    }

    private static function same(Caller $by, GuideCard $card): bool
    {
        return $by->userId === $card->user_id || ($by->verifiedStaffId !== null && $by->verifiedStaffId === $card->staff_id) || SameStaff::same($by->userId, $card->user_id);
    }

    private function requesterStillAdmin(GuideCard $card): bool
    {
        if (! (bool) config('atomic.acl_enabled', true)) {
            return true;
        }
        try {
            $a = app(AclService::class)->resolve($card->company_id, $card->user_id);

            return $a['is_platform'] && AclService::allows($a['role'], 'experts');
        } catch (Throwable $e) {
            Log::warning('guide.config.requester_check_failed', ['card_id' => $card->id, 'error' => $e::class]);
            throw new ContentException(503, 'PLATFORM_UNAVAILABLE', '现在核对不了发起人的身份，没有执行，请稍后再试');
        }
    }

    private function verified(Caller $by): void
    {
        if ($by->verifiedStaffId === null) {
            throw new ContentException(428, 'OPS_STEP_UP_REQUIRED', '这个操作要先验证是你本人');
        }
    }

    private function needReason(string $reason): void
    {
        if ($reason === '') {
            throw new ContentException(422, 'REASON_REQUIRED', '请写明原因');
        }
    }

    private function twoPerson(): ContentException
    {
        return new ContentException(403, 'TWO_PERSON_REQUIRED', '不能审核自己发起的改动，要另一位同事来审');
    }

    private function notPending(): ContentException
    {
        return new ContentException(409, 'CHANGE_NOT_PENDING', '这张审核单已经处理过了，请刷新');
    }

    // ---------- 每个值从哪来 ----------

    /**
     * 新值是用户说的、附件里的，还是模型自己算的。程序判断，不听模型的。
     *
     * @param  list<array{name: string, uncertain: bool, sheets: list<array{name: string, rows: list<string>}>}>  $files
     */
    private static function trace(array $view, array $values, string $said, array $files): array
    {
        $sources = [];
        $derived = [];
        foreach ($view['rows'] as $i => $row) {
            $v = $values[$row['key']] ?? null;
            $view['rows'][$i] += ['source' => null, 'uncertain' => false];
            if (! is_scalar($v) || is_bool($v) || in_array((string) $v, ['0', '1', '-1'], true) || self::line(preg_split('/\R/u', $said) ?: [], (string) $v) > 0) {
                continue;
            }
            $hit = false;
            foreach ($files as $f) {
                foreach ($f['sheets'] as $s) {
                    if (($n = self::line($s['rows'], (string) $v)) > 0) {
                        $view['rows'][$i]['source'] = '附件「'.$f['name'].'」'.($s['name'] === '' ? '' : '「'.$s['name'].'」').'第 '.$n.' 行';
                        $view['rows'][$i]['uncertain'] = $f['uncertain'];
                        $sources[$f['name']] = true;
                        $hit = true;
                        break 2;
                    }
                }
            }
            if (! $hit && is_numeric($v)) {
                $derived[] = $row['label'];
                $view['rows'][$i]['uncertain'] = $files !== [];
            }
        }
        if ($derived !== []) {
            $view['warnings'][] = ['code' => 'DERIVED', 'text' => '「'.implode('、', array_slice($derived, 0, 5)).'」这个数你没有直接说过，是助手推算的，请核对'];
        }
        $view['sources'] = array_keys($sources);

        return $view;
    }

    /** 值在第几行出现（空行不算）；0 = 没有。数字按完整数字比，199 里的 99 不算 @param list<string> $lines */
    private static function line(array $lines, string $v): int
    {
        $v = trim($v);
        if ($v === '') {
            return 0;
        }
        $num = is_numeric($v);
        $core = $num && str_contains($v, '.') ? rtrim(rtrim($v, '0'), '.') : $v;
        foreach ($lines as $i => $line) {
            $line = $num ? (string) preg_replace('/(?<=\d),(?=\d{3})/', '', $line) : $line;
            $found = $num ? preg_match('/(?<![\d.])'.preg_quote($core, '/').(str_contains($core, '.') ? '0*' : '(?:\.0+)?').'(?![\d]|\.\d)/', $line) === 1 : mb_strpos($line, $v) !== false;
            if ($found) {
                return $i + 1;
            }
        }

        return 0;
    }
}
