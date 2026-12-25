<?php

namespace App\Domain\Generation\Approver;

use App\Domain\Composer\DirectoryUnavailable;
use App\Domain\Composer\PeopleDirectory;
use App\Domain\CubeBuild\BoundSession;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Review\BlueprintEdit;
use App\Domain\Generation\SessionPhase;
use App\Models\AiGenMention;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 步骤没有审批人时的三条出路：选一个人、改成企业管理员审批、去掉这一步。
 *
 * 按钮（ApproverController）和打字（PublishChat）走的是同一段。不调模型、不发布；改完存成新的一版，可以撤回。
 */
class ApproverFix
{
    /** 提示卡的标记：上一条是它时，只回一个名字也认 */
    public const CARD = 'approver';

    public function __construct(
        private readonly PeopleDirectory $people,
        private readonly BlueprintRepository $blueprints,
        private readonly BlueprintEdit $edit,
    ) {}

    /** @return list<array{form: string, form_name: string, node: string, node_name: string, only: bool}> */
    public static function gaps(AiGenSession $session, ?Blueprint $bp = null): array
    {
        $open = $session->isStudio() && in_array($session->phaseOrDerived(), [SessionPhase::Ready, SessionPhase::Published, SessionPhase::NeedsFix], true)
            && ! BoundSession::bound((int) $session->company_id, (int) $session->id);

        if (! $open) {
            return [];
        }
        $bp ??= Blueprint::fromArray($session->latestBlueprint()?->blueprint_json);

        // 刚才点发布时查出人都离职了的步骤记在提示卡上：蓝图里看不出来
        return ApproverGap::of($bp, self::goneOnCard($session));
    }

    /** @return list<int> */
    private static function goneOnCard(AiGenSession $session): array
    {
        $p = self::lastPayload($session);

        return ($p['card'] ?? '') === self::CARD ? array_map('intval', (array) ($p['gone'] ?? [])) : [];
    }

    /** 怎么补，用文字也能补 */
    public static function howTo(array $gaps): string
    {
        $remove = array_filter($gaps, static fn (array $g): bool => ! $g['only']) !== [];

        return '这样回复我就能改（不扣点）：选一个人，比如「让张三审批」；或者说「改成管理员审批」'
            .($remove ? '；不需要这一步就说「去掉这一步」' : '').(count($gaps) > 1 ? '。有好几步时带上单据名，或者说「都改成管理员审批」' : '').'。';
    }

    /** 这句话是不是在回答「让谁批」。PublishChat::asks 问的就是它，要和 answer 的判断一致 */
    public function understands(AiGenSession $session, string $text): bool
    {
        return $this->parse($session, $text) !== null;
    }

    /** @return array{done: bool, reply: string} */
    public function answer(AiGenSession $session, string $text, ?int $userId): array
    {
        $p = $this->parse($session, $text);
        if ($p === null) {
            return ['done' => false, 'reply' => self::howTo(self::gaps($session))];
        }
        if ($p['unsure']) {
            return ['done' => false, 'reply' => '现在有 '.count($p['gaps'])." 步没有审批人，您说的是哪一步？\n"
                .implode("\n", array_map(static fn (array $g): string => '- '.ApproverGap::label($g), $p['gaps']))
                ."\n带上单据名再说一次，或者说「都」就全部照这样改。"];
        }

        try {
            $refs = array_map(static fn (AiGenMention $m): array => ['user_id' => $m->user_id, 'iam_user_id' => $m->iam_user_id], $p['people']);
            foreach ($p['names'] as $name) {
                $hits = $this->people->named((int) $session->company_id, (int) $userId, $name);
                if (count($hits) > 1) {
                    // 「王伟·生产部」：写了部门的按部门认
                    $exact = array_values(array_filter($hits, static fn (array $h): bool => $h['label'] !== $name && str_contains($text, $h['label'])));
                    $hits = count($exact) === 1 ? $exact : $hits;
                }
                if ($hits === []) {
                    return ['done' => false, 'reply' => "通讯录里没有找到叫「{$name}」的在职同事，没有改。".self::howTo($p['gaps'])];
                }
                if (count($hits) > 1) {
                    return ['done' => false, 'reply' => "有 ".count($hits)." 位「{$name}」，是哪一位？\n"
                        .implode("\n", array_map(static fn (array $h): string => '- '.$h['label'], $hits))."\n照上面的写法回复就行，比如「让".$hits[0]['label'].'审批」。'];
                }
                $refs[] = $hits[0];
            }
        } catch (DirectoryUnavailable) {
            return ['done' => false, 'reply' => '暂时查不到组织成员，没有改。请稍后再说一次'.($this->removable($p['gaps']) ? '；不需要这一步的话，说「去掉这一步」现在就能改。' : '。')];
        }

        return $this->apply($session, $p['gaps'], $p['way'], $refs, $userId, true);
    }

    /**
     * @param  list<array<string, mixed>>  $gaps  self::gaps() 里的几项
     * @param  list<array{user_id: int, iam_user_id: int}>  $refs  选的人；每次都重新核实在不在本企业
     * @return array{done: bool, reply: string}
     *
     * @throws StageConflictException
     */
    public function apply(AiGenSession $session, array $gaps, string $way, array $refs, ?int $userId, bool $inTurn = false): array
    {
        $bp = $this->blueprints->latest($session);
        $strategy = 'all';
        $who = '';
        try {
            if ($way === ApproverReply::ADMIN) {
                $found = $this->people->admins((int) $session->company_id, (int) $userId);
                if ($found === []) {
                    return ['done' => false, 'reply' => '没有查到企业管理员，没有改。请选一个人来审批。'];
                }
                $strategy = 'any';
                $who = '企业管理员（'.self::names($found).'）审批'.(count($found) > 1 ? '，其中一位批了就行' : '');
            } elseif ($way === ApproverReply::PERSON) {
                $found = [];
                foreach ($refs as $r) {
                    $p = $this->people->verify((int) $session->company_id, (int) $userId, (int) $r['user_id'], (int) $r['iam_user_id']);
                    if ($p === null) {
                        return ['done' => false, 'reply' => '选的这位同事现在选不了（可能已离职或停用），没有改，请换一位。'];
                    }
                    $found[$p['user_id']] = $p;
                }
                $found = array_values($found);
                if ($found === []) {
                    return ['done' => false, 'reply' => '还没有选人，没有改。'];
                }
                $who = '「'.self::names($found).'」审批'.(count($found) > 1 ? '，都要批' : '');
            }
        } catch (DirectoryUnavailable) {
            return ['done' => false, 'reply' => '暂时查不到组织成员，没有改，请稍后再试。'];
        }

        $did = [];
        $kept = [];
        foreach ($gaps as $g) {
            if ($way !== ApproverReply::REMOVE) {
                $members = array_map(static fn (array $p): array => ['id' => (string) $p['user_id'], 'name' => $p['name'], 'user_id' => $p['user_id'], 'iam_user_id' => $p['iam_user_id']], $found);
                $bp = ApproverGap::assign($bp, $g['form'], $g['node'], $members, $strategy);
                $did[] = ApproverGap::label($g).'改成由'.$who.'。';
            } elseif (($next = ApproverGap::remove($bp, $g['form'], $g['node'])) !== null) {
                $bp = $next;
                $did[] = ApproverGap::label($g).'已经去掉。';
            } else {
                $kept[] = ApproverGap::label($g).'不能直接去掉：去掉以后就没人审批了。请选一个人，或者说「改成管理员审批」。';
            }
        }
        if ($did === []) {
            return ['done' => false, 'reply' => implode("\n", $kept)];
        }

        $saved = $this->edit->save($session, $bp, $userId, $inTurn);
        Log::info('ai.approver_fix.done', ['session_id' => $session->id, 'way' => $way, 'steps' => count($did), 'blueprint_id' => $saved->id]);

        return ['done' => true, 'reply' => "改好了：\n".implode("\n", array_map(static fn (string $s): string => '- '.$s, [...$did, ...$kept]))];
    }

    /** 点了发布被拦下时在对话里留一条：老界面只弹一下提示，刷新就没了，这里要能照着回答 */
    public function remind(AiGenSession $session, Blueprint $bp, array $gone): void
    {
        try {
            $gaps = self::gaps($session, $bp) === [] && $gone === [] ? [] : ApproverGap::of($bp, $gone);
            if ($gaps === [] || self::lastCard($session) === self::CARD) {
                return;
            }
            AiGenMessage::query()->create([
                'session_id' => $session->id, 'stage' => $session->stage->value, 'role' => 'system', 'kind' => 'say', 'is_conversation' => true,
                'content' => "还没有发布：\n".implode("\n", array_map(static fn (array $g): string => '- '.ApproverGap::label($g).'还没有审批人', $gaps))."\n".self::howTo($gaps),
                'payload_json' => ['card' => self::CARD, 'gone' => array_values($gone)],
            ]);
        } catch (Throwable $e) {
            Log::warning('ai.approver_fix.remind_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    private function parse(AiGenSession $session, string $text): ?array
    {
        // 绝大多数话先用不查库的字面条件挡掉
        if (mb_strlen($text) > 60 || preg_match('/审|批|签|把关|管理员|去掉|删|取消|移除|去除|不要|不需要|跳过|选|让|由|给|找|改|换|设|@|^\s*\S{2,40}\s*$/u', $text) !== 1) {
            return null;
        }
        $bp = Blueprint::fromArray($session->latestBlueprint()?->blueprint_json);
        $gaps = self::gaps($session, $bp);
        if ($gaps === []) {
            return null;
        }
        $others = [];
        foreach ($bp->approvalFlows() as $flow) {
            $others[] = (string) ($bp->findColumn((string) ($flow['__columnKey'] ?? ''))['name'] ?? '');
            $others = [...$others, ...array_map(static fn (array $n): string => (string) ($n['name'] ?? ''), array_values(ChangeDiff::flat((array) ($flow['flow']['nodes'] ?? []))))];
        }
        $others = array_values(array_diff(array_filter(array_unique($others)), array_column($gaps, 'form_name'), array_column($gaps, 'node_name')));
        $p = ApproverReply::parse($session, $text, $gaps, $others, in_array(self::lastCard($session), [self::CARD, 'publish'], true));

        return $p !== null && ($p['bare'] ?? false) && ! $this->known($session, $p['names'][0]) ? null : $p;
    }

    /** 只用来认「这个词是不是一位同事」，会问好几遍，记一分钟 */
    private function known(AiGenSession $session, string $name): bool
    {
        return (bool) Cache::remember('ai_approver_name:'.$session->company_id.':'.md5($name), 60, function () use ($session, $name): int {
            try {
                return $this->people->named((int) $session->company_id, (int) $session->user_id, $name) !== [] ? 1 : 0;
            } catch (DirectoryUnavailable) {
                return 0;
            }
        });
    }

    private static function lastCard(AiGenSession $session): string
    {
        return (string) (self::lastPayload($session)['card'] ?? '');
    }

    private static function lastPayload(AiGenSession $session): array
    {
        $last = AiGenMessage::query()->where('session_id', $session->id)->where('role', 'system')->where('is_conversation', true)
            ->where(static fn ($q) => $q->whereNull('kind')->orWhere('kind', 'say'))->orderByDesc('id')->first(['id', 'payload_json']);

        return is_array($last?->payload_json) ? $last->payload_json : [];
    }

    private function removable(array $gaps): bool
    {
        return array_filter($gaps, static fn (array $g): bool => ! $g['only']) !== [];
    }

    private static function names(array $people): string
    {
        return implode('、', array_slice(array_column($people, 'name'), 0, 5)).(count($people) > 5 ? ' 等 '.count($people).' 人' : '');
    }
}
