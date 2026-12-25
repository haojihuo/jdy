<?php

namespace App\Domain\Composer;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Followthrough\ApprovalWish;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Models\AiGenMention;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Throwable;

/**
 * 用户点名要谁审批、抄送给谁（只看用 @ 选出来的人），以及最后到底设上了没有。
 *
 * 首次生成时程序照原话直接设（enforce）；对话修改由 AI 设，设没设上由这里核（unmet），没设上照实告诉用户。
 * 认不准是哪张单子的不猜，也当作没设上说出来。
 */
final class MentionWishes
{
    public const APPROVE = 'approve';

    public const CC = 'cc';

    /** 没 @ 人、但说了要改这张单的审批：前面点名的那些不再算数 */
    private const RESET = 'reset';

    /**
     * @param  iterable<AiGenMention>  $known
     * @return list<array{kind: string, people: list<AiGenMention>, clause: string, form: ?string, form_unclear: bool, strategy: string, tier: ?array, off: bool}>
     */
    public static function parse(string $text, iterable $known, Blueprint $bp): array
    {
        $out = [];
        $form = null;
        $unclear = false;
        foreach (preg_split('/[。；;！!？?\n，,]+/u', $text) ?: [] as $clause) {
            $clause = trim($clause);
            if ($clause === '') {
                continue;
            }
            $people = Mentions::in($clause, $known instanceof \Illuminate\Support\Collection ? $known : collect($known));
            [$named, $many] = self::formIn($bp, $clause, $people !== []);
            if ($named !== null || $many) {
                [$form, $unclear] = [$named, $many];
            }
            if ($people === []) {
                if ($form !== null && preg_match('/审批|审核|抄送|批/u', $clause) === 1 && preg_match('/改成|改为|换成|换|不用|不要|取消|去掉|删/u', $clause) === 1) {
                    $out[] = ['kind' => self::RESET, 'people' => [], 'clause' => $clause, 'form' => $form, 'form_unclear' => false, 'strategy' => 'all', 'tier' => null, 'off' => true];
                }

                continue;
            }
            $people = array_values(collect($people)->unique('user_id')->all());
            // 名字里可能有「批」「审」这样的字，先把 @谁 换掉再认动作
            $plain = $clause;
            foreach (Mentions::spelled($people) as $s => $m) {
                $plain = str_replace('@'.$s, '＠', $plain);
            }
            $off = preg_match('/(?:不用|不要|不让|不再|别让|别给|取消|去掉|删掉|撤掉).{0,8}＠|＠.{0,6}(?:不用|不要|不再|去掉|取消)/u', $plain) === 1;
            // 「让 @甲 审批并抄送 @乙」：抄送以前的归审批，以后的归抄送
            $cut = preg_match('/抄送|知会/u', $plain, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : null;
            $before = $cut === null ? substr_count($plain, '＠') : substr_count(substr($plain, 0, $cut), '＠');
            $acts = preg_match('/审批|审核|复审|终审|审|批|复核|签字|把关|确认/u', $cut === null ? $plain : substr($plain, 0, $cut)) === 1;
            $groups = [];
            if ($acts && $before > 0) {
                $groups[] = [self::APPROVE, array_slice($people, 0, $before)];
            }
            if ($cut !== null && $before < count($people)) {
                $groups[] = [self::CC, array_slice($people, $before)];
            } elseif ($cut !== null && $before === count($people) && ! $acts) {
                $groups[] = [self::CC, $people]; // 「把 @乙 设成抄送人」
            }
            foreach ($groups as [$kind, $who]) {
                // 「先 @甲 再 @乙」是两步；「@甲 和 @乙」是一步里一起审
                $steps = $kind === self::APPROVE && count($who) > 1 && preg_match('/＠.*(?:再|然后|之后|最后|→|->).*＠/u', $plain) === 1
                    ? array_map(static fn ($p): array => [$p], $who) : [$who];
                foreach ($steps as $step) {
                    $out[] = [
                        'kind' => $kind, 'people' => $step, 'clause' => $clause, 'form' => $form, 'form_unclear' => $unclear,
                        'strategy' => preg_match('/＠\s*(?:或者|或)\s*＠|任意一|任何一|其中一|一人(?:同意|通过)|有一个/u', $plain) === 1 ? 'any' : 'all',
                        'tier' => $kind === self::APPROVE ? ApprovalWish::tier($plain) : null, 'off' => $off,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * 首次生成：照原话设上。设不上的不硬来，留给 unmet 去说。
     *
     * @return array{blueprint: Blueprint, notes: list<string>}
     */
    public static function enforce(AiGenSession $session, Blueprint $bp, BlueprintPatcher $patcher): array
    {
        $notes = [];
        $fresh = [];
        foreach (self::standing((int) $session->id, $bp) as $w) {
            try {
                $form = self::targetForm($bp, $w);
                if ($form === null || self::met($bp, $w)) {
                    continue;
                }
                $next = Mentions::within((int) $session->id, static fn (): ?array => self::apply($bp, $form, $w, $patcher, $fresh[$form] ?? []));
                if ($next === null || ! self::met($next[0], $w)) {
                    continue;
                }
                $bp = $next[0];
                $fresh[$form] = array_merge($fresh[$form] ?? [], $next[1]);
                $notes[] = '「'.self::formName($bp, $form).'」'.($w['kind'] === self::CC ? '抄送给' : '由').self::names($w).($w['kind'] === self::CC ? '' : '审批').'，按您 @ 的人设好了。';
            } catch (Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('ai.mention.enforce_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return ['blueprint' => $bp, 'notes' => $notes];
    }

    /**
     * 这句话里点了名、最后却没设上的。
     *
     * @return list<string>
     */
    public static function unmet(?int $sessionId, string $said, Blueprint $after): array
    {
        $known = Mentions::of($sessionId);

        return $known->isEmpty() ? [] : self::explain(self::parse($said, $known, $after), $after);
    }

    /**
     * 整个会话里还算数的要求，有哪些没设上（发布前用）。
     *
     * @return list<string>
     */
    public static function unmetInSession(int $sessionId, Blueprint $bp): array
    {
        $left = self::leftovers($sessionId, $bp);

        return [...array_values($left), ...self::explain(array_values(array_filter(
            self::standing($sessionId, $bp), static fn (array $w): bool => $w['kind'] !== self::APPROVE || ! isset($left[(string) $w['form']]),
        )), $bp)];
    }

    /**
     * 还没发布的系统：客户后来换掉、说了不要的人，或者他没说过是这张单子的人，还在审批流里。只说出来，不替他改。
     * 已经在用的不提：审批人可能早就在系统里另外调过，那时说的话不能拿来拦他同步。
     *
     * @return array<string, string> 单子编号 => 一句话
     */
    private static function leftovers(int $sessionId, Blueprint $bp): array
    {
        $known = Mentions::of($sessionId);
        $session = $known->isEmpty() ? null : AiGenSession::query()->whereKey($sessionId)->first(['id', 'target_system_app_id', 'published_blueprint_id']);
        if ($session === null || $session->target_system_app_id !== null || $session->published_blueprint_id !== null) {
            return [];
        }
        $dropped = [];
        $keep = $now = $out = [];
        foreach (self::tally(self::sayings($sessionId), $known, $bp, $dropped) as $w) {
            $form = self::targetForm($bp, $w);
            if ($form !== null && $w['kind'] === self::APPROVE) {
                $keep[$form] = [...$keep[$form] ?? [], ...self::ids($w)];
                $now[$form][] = self::names($w);
            }
        }
        $set = [];
        foreach ((array) $bp->get('artifact_notes', []) as $n) {
            if (is_array($n) && ($n['code'] ?? '') === 'approval.named_by_mention' && preg_match('/^「(.+)」由(.+)审批，按您 @ 的人设好了。$/u', (string) ($n['message'] ?? ''), $m) === 1) {
                $set[$m[1]] = [...$set[$m[1]] ?? [], ...explode('、', $m[2])];
            }
        }
        foreach ($bp->approvalFlows() as $flow) {
            $form = (string) ($flow['__columnKey'] ?? '');
            $name = self::formName($bp, $form);
            $steps = self::nodes($flow);
            $there = [];
            foreach ($steps as $node) {
                foreach (($node['approver']['mode'] ?? '') === 'member' ? (array) ($node['approver']['members'] ?? []) : [] as $m) {
                    $there[] = (int) ($m['user_id'] ?? 0);
                }
            }
            $extra = array_diff($there, $keep[$form] ?? []);
            $was = [];
            foreach ($dropped as $w) {
                $w['kind'] === self::APPROVE && $w['form'] === $form && array_push($was, ...self::ids($w));
            }
            $old = $known->whereIn('user_id', array_intersect($extra, $was))->pluck('name')->unique()->implode('、');
            if ($old !== '') {
                $new = implode('、', array_unique($now[$form] ?? []));
                $done = array_diff($keep[$form] ?? [], $there) === [];
                $out[$form] = $new !== ''
                    ? '「'.$name.'」您后来改成了由'.$new.'审批，现在流程里'.($done ? '还有' : '还是').$old.'。要改过来，跟我说「'.$name.($done ? '去掉'.$old.'那一步' : '改成由 @'.$new.' 审批').'」；要留着'.$old.'，直接继续发布就行。'
                    : '「'.$name.'」您后来说了不用'.$old.'审批，现在流程里还有'.$old.'。'.(count($steps) > 1 ? '要改过来，跟我说「'.$name.'去掉'.$old.'那一步」' : '审批至少要留一步，想换人就跟我说「'.$name.'改成由 @同事 审批」').'；要留着'.$old.'，直接继续发布就行。';

                continue;
            }
            $odd = $known->whereIn('user_id', $extra)->whereIn('name', $set[$name] ?? [])->pluck('name')->unique()->implode('、');
            if ($odd !== '') {
                $out[$form] = '您说由'.$odd.'审批时没说是哪张单子，现在设在了「'.$name.'」上。不对的话，跟我说「'.$name.'改成由 @同事 审批」；就是这张的话，直接继续发布就行。';
            }
        }

        return $out;
    }

    /**
     * 目录排好、还没生成时，这句话到底记下了什么。
     *
     * 这时还没有审批流，AI 改不动审批人，就会回「没有改动」；可是 @ 的人已经记下了，生成时 enforce 会照着设。
     * 这里读的是库里真存下的话和人，按生成时用的同一套规矩核一遍，只说真记下的；认不出哪张单、@ 了却没选人的，照实说没记下。
     *
     * @return array{noted: list<string>, missed: list<string>, forms: list<string>, only: bool, tier: bool} only = 这句话除了审批 / 抄送没说别的
     */
    public static function noted(int $sessionId, string $text, Blueprint $bp): array
    {
        $said = self::sayings($sessionId);
        $at = array_keys(array_map('trim', $said), trim($text), true);
        $known = Mentions::of($sessionId);
        $missed = self::unpicked($text, $known);
        $none = ['noted' => [], 'missed' => $missed, 'forms' => [], 'only' => self::nothingElse($text, $known, $bp), 'tier' => false];
        if ($at === []) {
            return $none;
        }

        $key = static fn (array $w): string => (string) json_encode([$w['kind'], $w['form'], self::ids($w), $w['tier']['number'] ?? null]);
        $before = self::tally(array_slice($said, 0, (int) end($at)), $known, $bp);
        $after = self::tally(array_slice($said, 0, (int) end($at) + 1), $known, $bp);
        $kept = array_map($key, $after);
        $flows = array_values(array_filter($bp->formColumns(), static fn (array $c): bool => ($c['node_type'] ?? '') === 'flow_form'));
        $noted = $forms = [];
        $tier = false;

        foreach (self::parse($text, $known, $bp) as $w) {
            if ($w['off'] || ! in_array($key($w), $kept, true)) {
                continue;
            }
            // 没说是哪张：和生成时一样，整套只有一张要审批的单子才算它
            $form = $w['form'] ?? (! $w['form_unclear'] && count($flows) === 1 ? (string) $flows[0]['key'] : null);
            $what = ($w['kind'] === self::CC ? '抄送给' : '由').self::labels($w).($w['kind'] === self::CC ? '' : '审批');
            if ($form === null) {
                $missed[] = '您说'.$what.'，是哪张单子？没认出来，这条没有记下。请带上单子的名字再说一次，比如「'
                    .(string) ($flows[0]['name'] ?? '请假单').'让 @'.$w['people'][0]->label.' 审批」。';

                continue;
            }
            $name = '「'.self::formName($bp, $form).'」';
            $approved = ($bp->findColumn($form)['node_type'] ?? '') === 'flow_form'
                || array_filter($after, static fn (array $o): bool => $o['kind'] === self::APPROVE && $o['form'] === $form) !== [];
            if ($w['kind'] === self::CC && ! $approved) {
                $missed[] = $name.'不用审批，没有抄送这一步，'.$what.'这条没有记下。';

                continue;
            }
            // 「请假单让 @甲 审批，加班单让 @乙 审批」：目录里没有加班单，@乙 会跟着前一句落到请假单上，得让客户知道
            $stray = $w['form'] !== null && preg_match('/([\x{4e00}-\x{9fa5}]{2,8}(?:单|表|申请|记录|台账))(?:让|由|给|的|找|请|，|\s|@)/u', $w['clause'], $x) === 1 && self::formIn($bp, $w['clause'], true) === [null, false] ? $x[1] : '';
            if ($stray !== '') {
                $missed[] = '目录里没有「'.$stray.'」，'.$what.'这条现在记在'.$name.'上了；不对的话，跟我说「'.self::formName($bp, $form).'不用 @'.$w['people'][0]->label.' 审批」。';
                $forms[] = $form;

                continue;
            }
            $forms[] = $form;
            $tier = $tier || $w['tier'] !== null;
            $noted[] = $name.($w['tier'] === null ? '' : self::tierText($w['tier']).'时').$what;
        }
        foreach ($before as $w) {
            if ($w['form'] !== null && ! in_array($key($w), $kept, true)) {
                $forms[] = $w['form'];
                $noted[] = '「'.self::formName($bp, $w['form']).'」不再'.($w['kind'] === self::CC ? '抄送给' : '由').self::labels($w).($w['kind'] === self::CC ? '' : '审批');
            }
        }

        return [
            'noted' => array_values(array_unique($noted)), 'missed' => array_values(array_unique($missed)),
            'forms' => array_values(array_unique(array_map(static fn (string $f): string => self::formName($bp, $f), $forms))),
            'only' => $none['only'], 'tier' => $tier,
        ];
    }

    /** @return list<string> 手打了「@王伟」让人审批，却没在名单里选人：系统不知道是谁 */
    private static function unpicked(string $text, iterable $known): array
    {
        foreach (array_keys(Mentions::spelled($known)) as $s) {
            $text = str_replace('@'.$s, '', $text);
        }
        $out = [];
        foreach (preg_split('/[。；;！!？?\n，,]+/u', $text) ?: [] as $clause) {
            if (preg_match('/(?<![A-Za-z0-9._])@\s*([\x{4e00}-\x{9fa5}]{2,4}?)(?=\s|·|来|去|审|批|复核|签|把关|和|、|$)/u', $clause, $m) === 1
                && preg_match('/审|批|复核|签字|把关|抄送/u', $clause) === 1) {
                $out[] = '「@'.$m[1].'」没有对上是哪位同事，这条没有记下。请打 @ 之后在弹出的名单里点一下人，再说一次。';
            }
        }

        return $out;
    }

    /** 这句话去掉单子名、人名和审批的说法，还剩不剩别的要求。拿不准就当还有，免得把别的事说没了 */
    private static function nothingElse(string $text, iterable $known, Blueprint $bp): bool
    {
        $names = array_filter(array_map(static fn (array $c): string => trim((string) ($c['name'] ?? '')), $bp->formColumns()));
        $names = [...$names, ...array_map(static fn (string $n): string => (string) preg_replace('/(?:申请单|审批单|登记表|登记单|申请表|申请|单据|记录|单|表)$/u', '', $n), $names)];
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_keys(Mentions::spelled($known)) as $s) {
            $text = str_replace('@'.$s, '', $text);
        }
        $text = (string) preg_replace('/@\s*[\x{4e00}-\x{9fa5}]{2,4}?(?=\s|·|来|去|审|批|$)/u', '', $text);
        $text = str_replace(array_filter($names, static fn (string $n): bool => mb_strlen($n) >= 2), '', $text);
        $text = (string) preg_replace('/(?:金额|总价|总额|费用)?(?:大于|超过|超出|高于|不低于|不超过|达到|满|小于|低于)[\d一二两三四五六七八九十百千万零.,]+(?:元|块钱?)?(?:以上|以下|以内)?(?:的话|的|时候?)?/u', '', $text);
        $text = (string) preg_replace('/审批人|抄送人|审批|审核|复审|终审|复核|签字|把关|抄送|确认|知会|第[一二三四五六七八九十\d]步|或者|然后|之后|最后|不用|不要|不再|取消|去掉|改成|改为|换成|设成|设为|定为|负责|另外|还有|记得|麻烦|帮我|谢谢|一下|一起|同时/u', '', $text);

        return preg_match('/[\x{4e00}-\x{9fa5}A-Za-z0-9]/u', (string) preg_replace('/[让由给找请来去审批先再加后和跟与及并或是为把的了吧要就这那张单表也都在里您你我]/u', '', $text)) !== 1;
    }

    /** @param array<string, mixed> $tier */
    private static function tierText(array $tier): string
    {
        $n = (float) $tier['number'];
        $n = $n >= 10000 && fmod($n, 1000) === 0.0 ? rtrim(rtrim(sprintf('%.1F', $n / 10000), '0'), '.').' 万' : ' '.round($n, 2).' ';

        return (preg_match('/额|价|款|费|钱/u', (string) ($tier['subject'] ?? '')) === 1 ? $tier['subject'] : '金额').(['gt' => '超过', 'gte' => '达到', 'lt' => '低于', 'lte' => '不超过'][$tier['op']] ?? '到').(str_ends_with($n, '万') ? ' '.$n : rtrim($n));
    }

    private static function labels(array $w): string
    {
        return implode('、', array_map(static fn (AiGenMention $m): string => $m->label ?: $m->name, $w['people']));
    }

    // ---------- 要求 ----------

    /**
     * 从头到尾说过的话里还算数的：后面说了不要的、同一张单同一档换成别人的，前面那条就不算了。
     *
     * @return list<array<string, mixed>>
     */
    private static function standing(int $sessionId, Blueprint $bp): array
    {
        $known = Mentions::of($sessionId);
        if ($known->isEmpty()) {
            return [];
        }

        return self::tally(self::sayings($sessionId), $known, $bp);
    }

    /** @return list<string> 客户在这个会话里说过的话，按先后 */
    private static function sayings(int $sessionId): array
    {
        // 发给 AI 的提示词也记成 role=user，里面抄着前面的原话和目录：当成他又说了一遍，换掉、取消的人就又回来了。
        // 只有一样要从提示词里取：手机上看过需求卡后补的那几句，没有单独记成对话，只写在「客户补充说明」里
        $said = [];
        $rows = AiGenMessage::query()->where('session_id', $sessionId)->where('role', 'user')
            ->where(static fn ($q) => $q->where('is_conversation', true)->orWhere('content', 'like', '%客户补充说明：%'))
            ->orderBy('id')->get(['id', 'is_conversation', 'content']);
        foreach ($rows as $m) {
            $text = (string) $m->content;
            if (! $m->is_conversation) {
                if (preg_match_all('/客户补充说明：\n"""\n(.*?)\n"""/us', $text, $x) < 1) {
                    continue;
                }
                $text = (string) end($x[1]);
            }
            if ($m->is_conversation || trim($text) !== trim((string) end($said))) {
                $said[] = $text;
            }
        }
        $intent = trim((string) AiGenSession::query()->whereKey($sessionId)->value('intent_text'));
        if ($intent !== '' && ! in_array($intent, array_map('trim', $said), true)) {
            array_unshift($said, $intent);
        }

        return $said;
    }

    /**
     * @param  list<string>  $said
     * @param  iterable<AiGenMention>  $known
     * @param  list<array<string, mixed>>  $dropped  后来被换掉、说了不要的
     * @return list<array<string, mixed>>
     */
    private static function tally(array $said, iterable $known, Blueprint $bp, array &$dropped = []): array
    {
        $list = [];
        foreach ($said as $text) {
            $now = self::parse($text, $known, $bp);
            foreach ($now as $w) {
                array_push($dropped, ...array_values(array_filter($list, static fn (array $old): bool => self::replaces($w, $old))));
                $list = array_values(array_filter($list, static fn (array $old): bool => ! self::replaces($w, $old)));
            }
            array_push($list, ...array_values(array_filter($now, static fn (array $w): bool => ! $w['off'])));
        }

        return $list;
    }

    private static function replaces(array $new, array $old): bool
    {
        $sameForm = $new['form'] === null || $old['form'] === null || $new['form'] === $old['form'];
        if ($new['kind'] === self::RESET) {
            return $new['form'] === $old['form'];
        }
        if (! $sameForm || $new['kind'] !== $old['kind']) {
            return false;
        }
        if ($new['off']) {
            return array_intersect(self::ids($new), self::ids($old)) !== [];
        }

        // 「改成 @乙 审批」：同一张单、同一档的旧人不算了；「再加 @乙 审」不动旧人
        return $new['form'] === $old['form'] && json_encode($new['tier']['number'] ?? null) === json_encode($old['tier']['number'] ?? null)
            && preg_match('/改|换/u', $new['clause']) === 1;
    }

    /** @return list<string> */
    private static function explain(array $wishes, Blueprint $bp): array
    {
        $out = [];
        foreach ($wishes as $w) {
            if ($w['off'] || self::met($bp, $w)) {
                continue;
            }
            $form = self::targetForm($bp, $w);
            $what = $w['kind'] === self::CC ? '抄送给'.self::names($w) : '由'.self::names($w).'审批';
            $out[] = $form !== null
                ? '「'.self::formName($bp, $form).'」'.$what.'还没有设上。'
                : '您要求'.$what.'，但没认出是哪张单子，还没有设上。请说清楚单子的名字，比如「采购申请让 @'.$w['people'][0]->name.' 审批」。';
        }

        return array_values(array_unique($out));
    }

    /** 点名的人是不是都在这张单的流程里（认不准哪张单时，任何一条流程里有就算） */
    private static function met(Blueprint $bp, array $w): bool
    {
        $form = self::targetForm($bp, $w);
        foreach ($bp->approvalFlows() as $flow) {
            if ($form !== null && (string) ($flow['__columnKey'] ?? '') !== $form) {
                continue;
            }
            $have = [];
            foreach (self::nodes($flow) as $node) {
                $src = $w['kind'] === self::CC ? ($node['cc'] ?? []) : ($node['approver'] ?? []);
                if (($src['mode'] ?? '') === 'member') {
                    foreach ((array) ($src['members'] ?? []) as $m) {
                        $have[(int) ($m['user_id'] ?? 0)] = true;
                    }
                }
            }
            if (array_diff(self::ids($w), array_keys($have)) === []) {
                return true;
            }
        }

        return false;
    }

    // ---------- 设上 ----------

    /**
     * @param  list<string>  $mine  这张单里刚才已经按 @ 设过的步骤，别再覆盖
     * @return array{0: Blueprint, 1: list<string>}|null
     */
    private static function apply(Blueprint $bp, string $form, array $w, BlueprintPatcher $patcher, array $mine): ?array
    {
        $who = ['mode' => 'member', 'mentions' => array_map(static fn (AiGenMention $m): string => $m->token, $w['people']), 'strategy' => $w['strategy']];
        $flow = self::flow($bp, $form);
        if ($flow === null) {
            if ($w['kind'] === self::CC) {
                return null; // 不审批的单子没有抄送这回事
            }
            $r = $patcher->apply($bp, [['op' => 'convert_to_flow', 'formKey' => $form, 'patternCode' => 'single_approver', 'params' => []]]);
            $bp = $r['blueprint'];
            $flow = self::flow($bp, $form);
            if ($flow === null) {
                return null;
            }
        }
        $top = array_values(array_filter((array) ($flow['flow']['nodes'] ?? []), static fn ($n): bool => is_array($n) && ($n['type'] ?? '') === 'approval'));
        $title = mb_substr(self::names($w), 0, 20).'审批';

        if ($w['kind'] === self::CC) {
            $all = self::nodes($flow);
            $node = $top !== [] ? end($top) : end($all);
            if (! is_array($node)) {
                return null;
            }
            // 已经抄送给别的 @ 的人时并进去，不顶掉
            $had = ($node['cc']['mode'] ?? '') === 'member' ? array_map(static fn ($m): int => (int) ($m['user_id'] ?? 0), (array) ($node['cc']['members'] ?? [])) : [];
            foreach (Mentions::of((int) $w['people'][0]->session_id) as $m) {
                if (in_array($m->user_id, $had, true) && ! in_array($m->token, $who['mentions'], true)) {
                    $who['mentions'][] = $m->token;
                }
            }

            return self::run($patcher, $bp, [['op' => 'set_node_cc', 'formKey' => $form, 'nodeId' => $node['id'], 'cc' => $who]], $form, []);
        }

        if ($w['tier'] !== null) {
            $field = self::amount($bp, $form, (string) ($w['tier']['subject'] ?? ''));

            return $field === null ? null : self::run($patcher, $bp, [[
                'op' => 'add_condition_branch', 'formKey' => $form, 'fieldId' => $field['id'], 'operator' => $w['tier']['op'],
                'value' => rtrim(rtrim(sprintf('%.4F', $w['tier']['number']), '0'), '.'), 'steps' => [['name' => $title, 'approver' => $who]],
            ]], $form, $mine);
        }

        // 骨架自带、按上级找人的步骤由点名的人顶上；单据上填的人（仓管、验收人）和已经按 @ 设好的不动。
        // 话里另外说了上级 / 主管也要审的，骨架步骤都留着，点名的人加在后面
        $leaders = array_values(array_filter($top, static fn (array $n): bool => in_array($n['approver']['mode'] ?? '', ['deptLeader', 'initiator'], true) && ! in_array($n['id'], $mine, true)));
        if ($leaders === [] || $mine !== [] || preg_match('/上级|主管|领导|经理|负责人|老板|再|最后|加/u', $w['clause']) === 1) {
            return self::run($patcher, $bp, [['op' => 'insert_node', 'formKey' => $form, 'name' => $title, 'approver' => $who]], $form, $mine);
        }
        $ops = [
            ['op' => 'update_node_approver', 'formKey' => $form, 'nodeId' => $leaders[0]['id'], 'approver' => $who],
            ['op' => 'rename_node', 'formKey' => $form, 'nodeId' => $leaders[0]['id'], 'name' => $title],
        ];
        foreach (array_slice($leaders, 1) as $n) {
            $ops[] = ['op' => 'remove_node', 'formKey' => $form, 'nodeId' => $n['id']];
        }

        return self::run($patcher, $bp, $ops, $form, [...$mine, $leaders[0]['id']]);
    }

    private static function run(BlueprintPatcher $patcher, Blueprint $bp, array $ops, string $form, array $mine): ?array
    {
        $old = array_column(self::nodes(self::flow($bp, $form) ?? []), 'id');
        $r = $patcher->apply($bp, $ops);
        if (! $r['validation']->passed()) {
            return null;
        }
        $after = $r['blueprint'];
        $new = array_column(self::nodes(self::flow($after, $form) ?? []), 'id');

        return [$after, array_values(array_unique([...$mine, ...array_diff($new, $old)]))];
    }

    // ---------- 小件 ----------

    /**
     * @param  bool  $short  可不可以只凭「采购」「请假」这样的简称认（「做一套采购系统」说的是系统，不是采购申请单）
     * @return array{0: ?string, 1: bool} [哪张单, 是不是几张都像]
     */
    private static function formIn(Blueprint $bp, string $clause, bool $short): array
    {
        $names = [];
        foreach ($bp->formColumns() as $c) {
            $name = trim((string) ($c['name'] ?? ''));
            if ($name !== '') {
                $names[(string) $c['key']] = $name;
            }
        }
        // 完整名字优先，长的先认（「采购申请单」不能被「申请单」抢走）
        uasort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($names as $key => $name) {
            if (str_contains($clause, $name)) {
                return [(string) $key, false];
            }
        }
        // 「采购单」「请假」：去掉尾巴后的词干出现在话里
        $hits = [];
        foreach ($names as $key => $name) {
            $stem = (string) preg_replace('/(?:申请单|审批单|登记表|登记单|申请表|申请|单据|记录|单|表)$/u', '', $name);
            if (mb_strlen($stem) >= 2 && ($short ? str_contains($clause, $stem) : preg_match('/'.preg_quote($stem, '/').'(?:单|申请|表|记录|审批)/u', $clause) === 1)) {
                $hits[(string) $key] = mb_strlen($stem);
            }
        }
        if ($hits === []) {
            return [null, false];
        }
        $best = array_keys($hits, max($hits), true);

        // 几张都像时，正好只有一张是要审批的单子就是它
        if (count($best) > 1) {
            $flows = array_values(array_filter($best, static fn ($k): bool => self::flow($bp, (string) $k) !== null));
            $best = count($flows) === 1 ? $flows : $best;
        }

        return count($best) === 1 ? [(string) $best[0], false] : [null, true];
    }

    private static function targetForm(Blueprint $bp, array $w): ?string
    {
        if ($w['form'] !== null) {
            return $w['form'];
        }
        $flows = array_values($bp->approvalFlows());

        // 没说是哪张：整套系统只有一条审批时就是它，否则不猜
        return ! $w['form_unclear'] && count($flows) === 1 ? ((string) ($flows[0]['__columnKey'] ?? '') ?: null) : null;
    }

    private static function amount(Blueprint $bp, string $form, string $subject): ?array
    {
        $nums = array_values(array_filter($bp->fields($form), static fn (array $f): bool => ($f['type'] ?? '') === 'number' && ($f['parentId'] ?? null) === null));
        if (mb_strlen($subject) >= 2) {
            $hit = array_values(array_filter($nums, static fn (array $f): bool => str_contains((string) ($f['label'] ?? ''), $subject)));
            if (count($hit) === 1) {
                return $hit[0];
            }
        }
        $money = array_values(array_filter($nums, static fn (array $f): bool => preg_match('/金额|总价|总额|费用|价款/u', (string) ($f['label'] ?? '')) === 1));

        return count($money) === 1 ? $money[0] : (count($nums) === 1 ? $nums[0] : null);
    }

    private static function flow(Blueprint $bp, string $form): ?array
    {
        foreach ($bp->approvalFlows() as $f) {
            if ((string) ($f['__columnKey'] ?? '') === $form) {
                return $f;
            }
        }

        return null;
    }

    /** @return list<array> 所有审批步骤，含分支里的 */
    private static function nodes(array $flow): array
    {
        return array_values(array_filter(ChangeDiff::flat((array) ($flow['flow']['nodes'] ?? [])), static fn ($n): bool => ($n['type'] ?? '') === 'approval'));
    }

    private static function formName(Blueprint $bp, string $form): string
    {
        return (string) ($bp->findColumn($form)['name'] ?? $form);
    }

    /** @return list<int> */
    private static function ids(array $w): array
    {
        return array_map(static fn (AiGenMention $m): int => $m->user_id, $w['people']);
    }

    private static function names(array $w): string
    {
        return implode('、', array_map(static fn (AiGenMention $m): string => $m->name, $w['people']));
    }
}
