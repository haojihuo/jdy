<?php

namespace App\Domain\Composer;

use App\Domain\Attachments\AttachmentService;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\ExtWords;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\StudioCaps;
use App\Http\Presenters\GenerationPresenter;
use App\Http\Support\SessionOwner;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use App\Models\AiTool;
use Throwable;
use Transliterator;

/** 「/」菜单：把 config/composer_menu.php 的清单按这个人、这个会话现在的情况筛好。只读，不改任何东西。 */
class CapabilityMenu
{
    /** 清单里 needs 能写的条件 */
    public const CHECKS = ['write', 'can_say', 'has_forms', 'has_issues', 'publishable', 'attachments', 'speech', 'unfinished', 'guide'];

    public function __construct(
        private readonly StudioCaps $caps,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
        private readonly SessionExpert $experts,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * @param  array<string, mixed>  $apps  AiAccessControl 算好的应用权限（ACL 关着的环境为空）
     * @return array{groups: list<array<string, mixed>>}
     */
    public function for(AiGenSession $session, int $userId, ?string $role, array $apps, string $client): array
    {
        $facts = $this->facts($session, $userId, $role, $apps);
        $groups = [];
        foreach ((array) config('composer_menu.groups', []) as $g) {
            if (! self::on($g, $client)) {
                continue;
            }
            [$items, $note] = match ($g['source'] ?? 'list') {
                'experts' => $this->experts($session, $facts),
                'tools' => $this->tools($session, $userId, $role, $client),
                default => [$this->listed((array) ($g['items'] ?? []), $facts, $client), null],
            };
            if ($items !== []) {
                $groups[] = ['key' => $g['key'], 'title' => ExtWords::of((string) $g['title']), 'hint' => ($h = $note ?? ($g['hint'] ?? null)) === null ? null : ExtWords::of((string) $h), 'items' => array_map(self::searchable(...), $items)];
            }
        }

        return ['groups' => $groups];
    }

    /**
     * 还没有会话时（手机端第一页）：只给清单里标了 start 的动作，和选主专家。
     *
     * @return array{groups: list<array<string, mixed>>}
     */
    public function forStart(int $companyId, int $userId, ?string $role, string $client): array
    {
        $write = ! config('atomic.acl_enabled', true) || \App\Acl\AclService::allows((string) $role, 'write') ? null : '您只有查看权限，不能新建、修改或发布';
        $unfinished = $this->unfinished(null, $companyId, $userId);
        $facts = ['write' => $write, 'can_say' => null, 'speech' => $this->speech($companyId), 'unfinished' => $unfinished === null ? '没有没做完的系统' : null, '#unfinished' => $unfinished];
        $groups = [];
        foreach ((array) config('composer_menu.groups', []) as $g) {
            if (! self::on($g, $client)) {
                continue;
            }
            $items = match ($g['source'] ?? 'list') {
                'experts' => $this->activeExperts($companyId)->map(static fn (AiExpert $e): array => self::expert($e, 'lead', $write))->all(),
                'tools' => [],
                default => $this->listed(array_values(array_filter((array) ($g['items'] ?? []), static fn (array $i): bool => (bool) ($i['start'] ?? false))), $facts, $client),
            };
            if ($items !== []) {
                $groups[] = ['key' => $g['key'], 'title' => $g['title'], 'hint' => $g['hint'] ?? null, 'items' => array_map(self::searchable(...), $items)];
            }
        }

        return ['groups' => $groups];
    }

    // ---------- 条件 ----------

    /**
     * 每个条件：null = 满足，字符串 = 不满足的原因。
     *
     * @return array<string, mixed>
     */
    private function facts(AiGenSession $session, int $userId, ?string $role, array $apps): array
    {
        $acl = (bool) config('atomic.acl_enabled', true);
        $write = ! $acl || \App\Acl\AclService::allows((string) $role, 'write');
        $phase = $session->phaseOrDerived();
        $busy = $session->status->isBusy();
        $record = $this->blueprints->latestRecord($session);
        $bp = $record === null ? null : $this->blueprints->latest($session);
        $precheck = $bp === null ? [] : $this->presenter->precheck($bp);
        $row = $this->presenter->session($session);
        $gap = is_array($row['publish_gap'] ?? null) ? $row['publish_gap'] : null;
        $attach = $this->attachments->capabilities((int) $session->company_id);
        $unfinished = $this->unfinished($session, (int) $session->company_id, $userId);

        return [
            'write' => $write ? null : '您只有查看权限，不能新建、修改或发布',
            'can_say' => $phase === SessionPhase::Archived ? '这个会话已经归档，只能看' : null,
            'has_forms' => $bp !== null && $bp->formColumns() !== [] ? null : '还没有表单，先说说要做什么系统',
            'has_issues' => ($precheck['issues'] ?? []) !== [] ? null : (($precheck['ran'] ?? false) ? '自检没有发现问题' : '系统生成好以后才会自检'),
            'publishable' => match (true) {
                $busy => 'AI 正在干活，等这一步完成再发布',
                $gap !== null, $phase === SessionPhase::Ready => null,
                $phase === SessionPhase::Published => ($row['has_unpublished_changes'] ?? false) ? null : '已经发布，没有新的改动',
                $phase === SessionPhase::NeedsFix => '自检还有必须改的地方，改好才能发布',
                default => '系统还没有生成好',
            },
            'attachments' => $attach['enabled'] ? null : (string) ($attach['disabled_reason'] ?? '现在不能上传附件'),
            'speech' => $this->speech((int) $session->company_id),
            'unfinished' => $unfinished === null ? '没有没做完的系统' : null,
            'guide' => ($apps['guide'] ?? false) === true ? null : '没有教程权限',
            '#unfinished' => $unfinished,
            '#expert_busy' => $busy ? 'AI 正在干活，等这一步完成再选' : null,
        ];
    }

    private function speech(int $companyId): ?string
    {
        try {
            $s = app(\App\Speech\SpeechService::class)->status($companyId);

            return match (true) {
                ! ($s['configured'] ?? false) => '语音输入还没有开通',
                ! ($s['consent_ok'] ?? false) => ExtWords::of('企业还没有授权语音识别，请管理员在「AI 小工具 → 外部 AI 授权」里开启'),
                (bool) ($s['quota']['exhausted'] ?? false) => '套餐里的语音时长用完了',
                default => null,
            };
        } catch (Throwable) {
            return '语音输入暂时用不了';
        }
    }

    /** 自己最近一个还没发布的会话（不含当前这个、不含空白的） */
    private function unfinished(?AiGenSession $session, int $companyId, int $userId): ?AiGenSession
    {
        return SessionOwner::scope(AiGenSession::query(), $userId)
            ->where('company_id', $companyId)->when($session !== null, static fn ($q) => $q->whereKeyNot($session->id))
            ->where('mode', SessionMode::Studio)->whereNull('published_blueprint_id')->whereNull('target_system_app_id')
            ->where('intent_text', '<>', '')
            ->where(static fn ($q) => $q->whereNull('phase')->orWhere('phase', '<>', SessionPhase::Archived->value))
            ->orderByDesc('updated_at')->first();
    }

    // ---------- 条目 ----------

    private function listed(array $items, array $facts, string $client): array
    {
        $out = [];
        foreach ($items as $i) {
            if (! self::on($i, $client)) {
                continue;
            }
            $reason = null;
            foreach ((array) ($i['needs'] ?? []) as $need) {
                $reason ??= $facts[$need] ?? null;
            }
            if ($reason !== null && ($i['hide'] ?? false)) {
                continue;
            }
            if ($i['id'] === 'resume' && $facts['#unfinished'] !== null) {
                $s = $facts['#unfinished'];
                $i['action']['session_id'] = (int) $s->id;
                $i['desc'] = '「'.mb_substr(trim((string) ($s->system_name ?: $s->title ?: $s->intent_text)), 0, 24).'」';
            }
            $out[] = self::item($i['id'], $i['title'], (string) ($i['desc'] ?? ''), $i['action'], $reason, $i['cost'] ?? null, (string) ($i['keywords'] ?? ''));
        }

        return $out;
    }

    /** @return array{0: list<array>, 1: ?string} */
    private function experts(AiGenSession $session, array $facts): array
    {
        $team = ExpertTeam::present($session);
        $lead = $team['lead']['expert_id'] ?? null;
        $members = array_column($team['members'], 'expert_id');
        $locked = $this->experts->isLocked($session);
        $full = count($members) >= ExpertTeam::MAX_MEMBERS;
        $out = [];
        foreach ($this->activeExperts((int) $session->company_id) as $e) {
            $joined = $e->id === $lead || in_array($e->id, $members, true);
            $reason = $facts['write'] ?? $facts['#expert_busy'] ?? match (true) {
                $joined => $e->id === $lead ? '已经是主专家' : '已经在参与',
                $locked && $full => '最多请 '.ExpertTeam::MAX_MEMBERS.' 位专家一起参与',
                default => null,
            };
            // 目录确认前：换主专家；确认后只能加人（和「参与专家」页同一条规矩）
            $out[] = self::expert($e, $locked ? 'join' : 'lead', $reason);
        }

        return [$out, $locked ? '目录已经确认，主专家不能换；选了是请这位专家加入，后面的修改会参考他的行业经验。不扣点。' : null];
    }

    /** @return array{0: list<array>, 1: ?string} */
    private function tools(AiGenSession $session, int $userId, ?string $role, string $client): array
    {
        $caps = $this->caps->aiTools((int) $session->company_id, $userId, $role);
        // 总开关、对话开关都开着，又有搭建权限：最前面多一项「做一个新扩展」（只在电脑上：手机有自己的入口）
        $new = $client === 'pc' && $caps['can_create'] && (bool) config('extensions.enabled', false) && (bool) config('extensions.chat', false)
            ? [self::item('ext_new', '做一个新扩展', '说清楚要识别什么、填到哪，AI 帮您做出来', ['type' => 'ext_build'], null, '按用量扣点', '识别 新建 小工具 拍照')] : [];
        if (! $caps['available']) {
            return [$new, null];
        }
        // 能挂到表单上的：企业共享、已发布（与 StudioCaps / ToolCatalog 同一口径）
        $tools = AiTool::query()->where('company_id', $session->company_id)->where('status', AiTool::STATUS_PUBLISHED)
            ->where('visibility', AiTool::VISIBILITY_COMPANY)->where('version', '>', 0)->orderByDesc('updated_at')->limit(200)->get(['id', 'name', 'description']);

        return [[...$new, ...$tools->map(static fn (AiTool $t): array => self::item('tool_'.$t->id, $t->name, (string) $t->description, ['type' => 'tool', 'tool_id' => (int) $t->id], null, '填表的人用的时候才扣点', ''))->all()], null];
    }

    private function activeExperts(int $companyId): \Illuminate\Support\Collection
    {
        return AiExpert::query()->visibleTo($companyId)->where('status', AiExpert::STATUS_ACTIVE)->orderBy('sort_order')->orderBy('id')->get()->toBase();
    }

    private static function expert(AiExpert $e, string $mode, ?string $reason): array
    {
        return self::item('expert_'.$e->id, $e->name, (string) $e->description, ['type' => 'expert', 'expert_id' => (int) $e->id, 'name' => $e->name, 'mode' => $mode], $reason, null, (string) $e->domain);
    }

    private static function item(string $id, string $title, string $desc, array $action, ?string $reason, ?string $cost, string $keywords): array
    {
        return ['id' => $id, 'title' => $title, 'desc' => mb_substr(trim($desc), 0, 80), 'action' => $action, 'enabled' => $reason === null, 'reason' => $reason, 'cost' => $cost, 'keywords' => $keywords];
    }

    /** 带上拼音全拼和首字母，打 zj / zhuanjia 都能找到。服务器没有 intl 时只按汉字找 */
    private static function searchable(array $item): array
    {
        static $latin = null;
        $latin ??= class_exists(Transliterator::class) ? (Transliterator::create('Han-Latin; Latin-ASCII; Lower()') ?? false) : false;
        $item['pinyin'] = $item['initials'] = '';
        if ($latin !== false) {
            $spaced = trim((string) preg_replace('/[^a-z0-9]+/', ' ', (string) $latin->transliterate((string) preg_replace('/(\p{Han})/u', ' $1 ', $item['title']))));
            $item['pinyin'] = str_replace(' ', '', $spaced);
            $item['initials'] = implode('', array_map(static fn (string $w): string => $w[0] ?? '', array_filter(explode(' ', $spaced), static fn (string $w): bool => $w !== '')));
        }

        return $item;
    }

    private static function on(array $x, string $client): bool
    {
        return ! isset($x['clients']) || in_array($client, (array) $x['clients'], true);
    }
}
