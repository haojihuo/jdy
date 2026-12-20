<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Turn\TurnContext;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;
use WeakMap;

/**
 * 一次生成背后的专家团队：一位主专家 + 最多四位子专家。
 *
 * 团队存在 routing_json.team 里；会话上的 expert_id / expert_pack_version 仍然是主专家，
 * 老会话没有 team 这个键，读出来就是「只有主专家」，走的代码路径和以前完全一样。
 *
 * 谁负责哪一块只有这里说了算：{@see forForm()} 给字段阶段用，{@see forModule()} 给目录阶段用。
 *
 * 只读、不抛异常打断生成；改团队在 {@see SessionExpert}。
 */
final class ExpertTeam
{
    public const ROLE_LEAD = 'lead';

    public const ROLE_MEMBER = 'member';

    public const MAX_MEMBERS = 4;

    /** 人设带进单张表单提示词的上限 */
    private const PERSONA_CHARS = 600;

    private const GLOSSARY_TERMS = 10;

    /** 同一份会话对象上的缓存：字段阶段要对几十张表单逐张问，不能每次都重读几百 KB 的知识包 */
    private static ?WeakMap $cache = null;

    // ---------- 团队 ----------

    /**
     * 这次生成的专家，主专家在前。查不到的（被删、不再可见）直接略过。
     *
     * @return array<int, array{expert_id: int, name: string, code: string, version: int|null, role: string, scope: string, reason: string, persona: string, expert: AiExpert}>
     */
    public static function roster(AiGenSession $session): array
    {
        if (! $session->isStudio()) {
            return [];
        }

        $raw = self::rawMembers($session);
        $signature = md5((string) json_encode([$session->expert_id, $session->expert_pack_version, $raw]));

        self::$cache ??= new WeakMap;
        $cached = self::$cache[$session] ?? null;

        if ($cached !== null && $cached['signature'] === $signature) {
            return $cached['roster'];
        }

        $roster = [];

        if ($session->expert_id !== null && ($lead = $session->expert) !== null) {
            $roster[] = self::entry($lead, $session->expert_pack_version, self::ROLE_LEAD, '', (string) ($session->routing_json['reason'] ?? ''));
        }

        if ($raw !== []) {
            // 每次都重新过一遍可见范围：团队是存下来的 JSON，不能只信写入那一刻的检查
            $experts = AiExpert::query()
                ->visibleTo((int) $session->company_id)
                ->whereKey(array_column($raw, 'expert_id'))
                ->get()
                ->keyBy('id');

            foreach (array_slice($raw, 0, self::MAX_MEMBERS) as $member) {
                $expert = $experts->get($member['expert_id']);

                if ($expert !== null && $expert->id !== $session->expert_id) {
                    $roster[] = self::entry($expert, $member['version'], self::ROLE_MEMBER, $member['scope'], $member['reason']);
                }
            }
        }

        self::$cache[$session] = ['signature' => $signature, 'roster' => $roster, 'packs' => []];

        return $roster;
    }

    /** 有没有子专家。没有时一切照单专家的老路走 */
    public static function hasMembers(AiGenSession $session): bool
    {
        return self::members($session) !== [];
    }

    /** @return array<int, array<string, mixed>> 只含子专家 */
    public static function members(AiGenSession $session): array
    {
        return array_values(array_filter(self::roster($session), static fn (array $e): bool => $e['role'] === self::ROLE_MEMBER));
    }

    /** @return array<string, mixed>|null */
    public static function lead(AiGenSession $session): ?array
    {
        $first = self::roster($session)[0] ?? null;

        return $first !== null && $first['role'] === self::ROLE_LEAD ? $first : null;
    }

    /**
     * 对外的团队结构（契约 30 · 2.8）。
     *
     * @return array{lead: array{expert_id: int, name: string, version: int|null}|null, members: array<int, array{expert_id: int, name: string, version: int|null, scope: string, reason: string}>}
     */
    public static function present(AiGenSession $session): array
    {
        $lead = self::lead($session);

        return [
            'lead' => $lead === null ? null : ['expert_id' => $lead['expert_id'], 'name' => $lead['name'], 'version' => $lead['version']],
            'members' => array_map(static fn (array $m): array => [
                'expert_id' => $m['expert_id'],
                'name' => $m['name'],
                'version' => $m['version'],
                'scope' => $m['scope'],
                'reason' => $m['reason'],
            ], self::members($session)),
        ];
    }

    // ---------- 知识 ----------

    /**
     * 整支团队的知识包。没有子专家时就是主专家那一份，原样返回。
     *
     * @param  Blueprint|null  $blueprint  手上有就传进来，省一次查库
     */
    public static function pack(AiGenSession $session, ?Blueprint $blueprint = null): KnowledgePack
    {
        $roster = self::roster($session);

        if ($roster === []) {
            return KnowledgePack::empty();
        }

        if (! self::hasMembers($session)) {
            return $roster[0]['expert']->knowledgePack($roster[0]['version']);
        }

        $blueprint ??= app(BlueprintRepository::class)->latest($session);

        return self::composed($session, $roster, $blueprint->modules() === [] ? [] : $blueprint->selectedModuleKeys());
    }

    /** 需求澄清用的那份：模块还没勾，不能按上一轮的勾选去裁 */
    public static function clarifyPack(AiGenSession $session): KnowledgePack
    {
        $roster = self::roster($session);

        return self::hasMembers($session) ? self::composed($session, $roster, []) : self::pack($session);
    }

    /**
     * 某张表单归哪位专家，以及他对这张表单的全部要求。字段 / 打印等逐表单的阶段用。
     *
     * 返回结构见 product/studio-handoff/B4.md。没有专家（通用模式、老向导）返回 null，照原样生成。
     *
     * @return array{
     *     expert_id: int, name: string, code: string, role: string, persona: string,
     *     module_key: string, module_name: string, purpose: string,
     *     baseline_fields: array<int, array<string, mixed>>,
     *     approval_hint: string, print_hint: string,
     *     shared_forms: array<int, array{key: string, name: string}>,
     *     glossary: array<int, array{term: string, explain: string}>,
     *     prompt: string
     * }|null
     */
    public static function forForm(AiGenSession $session, string $columnKey, ?Blueprint $blueprint = null): ?array
    {
        try {
            return self::resolveForm($session, $columnKey, $blueprint);
        } catch (Throwable $e) {
            Log::warning('ai.expert_team.for_form_failed', ['session_id' => $session->id, 'form' => $columnKey, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
    }

    /**
     * 某个模块归哪位专家。
     *
     * @return array<string, mixed>|null roster() 里的一项
     */
    public static function forModule(AiGenSession $session, string $moduleKey, ?Blueprint $blueprint = null): ?array
    {
        $roster = self::roster($session);

        if (! self::hasMembers($session)) {
            return $roster[0] ?? null;
        }

        $blueprint ??= app(BlueprintRepository::class)->latest($session);

        foreach ($blueprint->modules() as $module) {
            if ((string) ($module['key'] ?? '') === $moduleKey && ($expert = self::find($roster, $module['expert_id'] ?? null)) !== null) {
                return $expert;
            }
        }

        return self::find($roster, self::pack($session, $blueprint)->module($moduleKey)['expert_id'] ?? null) ?? self::lead($session);
    }

    /**
     * 对话里要加新东西时，把相关专家的蓝本摘要给模型（改系统、出方案的提示词用）。
     *
     * 子专家的清单只给「话里提到的」那几位；要加东西时另给「第一期没放、可以继续加的内容」。
     * 后面总是跟一段平台能力说明（PlatformFacts::block：这句话相关的资料库条目 + 做不到时怎么说），
     * 改系统、出方案都要据此判断能不能做、做不到时给什么替代办法（product/41 · 5.4）。
     */
    public static function chatKnowledge(AiGenSession $session, string $text, int $maxChars = 3000): string
    {
        $team = self::teamKnowledge($session, $text, $maxChars);
        $facts = PlatformFacts::block($text);

        return trim($team."\n\n".$facts);
    }

    /** 专家蓝本那一部分（不含平台能力说明）。都不沾就是空串 */
    public static function teamKnowledge(AiGenSession $session, string $text, int $maxChars = 3000): string
    {
        try {
            // 第一期没放的内容，主专家、子专家、通用模式的都在这里
            $later = OutlinePhase::chatText(app(BlueprintRepository::class)->latest($session), $text);
            $blocks = $later === '' ? [] : [$later];

            foreach (self::members($session) as $member) {
                if (! self::mentions($member['expert'], $text)) {
                    continue;
                }

                $lines = ['【'.$member['name'].'给的蓝本】涉及这一块时，表单照这份清单建，名称可以按客户的说法微调：'];
                $pack = $member['expert']->knowledgePack($member['version']);

                foreach ($pack->modules() as $module) {
                    $names = array_map(
                        static fn (array $f): string => ($f['name'] ?? '').(FormConcept::isFlow($f) ? '（带审批）' : ''),
                        $pack->moduleForms($module),
                    );
                    $lines[] = '- '.($module['name'] ?? '').'：'.implode('、', $names);
                }

                $blocks[] = implode("\n", $lines);
            }

            return mb_substr(implode("\n\n", $blocks), 0, $maxChars);
        } catch (Throwable $e) {
            Log::warning('ai.expert_team.chat_knowledge_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return '';
        }
    }

    /** 这句话有没有说到这位专家管的事（只看他的关键词，不调模型） */
    public static function mentions(AiExpert $expert, string $text): bool
    {
        $hints = is_array($expert->routing_hints_json) ? $expert->routing_hints_json : [];
        $words = array_merge((array) ($hints['keywords'] ?? []), (array) ($hints['system_types'] ?? []), [$expert->name]);

        foreach ($words as $word) {
            $word = is_string($word) ? trim($word) : '';

            if (mb_strlen($word) >= 2 && mb_stripos($text, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    // ---------- 过程 ----------

    /** 报一声「××专家智能体正在工作」。没有回合在跑就什么都不做 */
    public static function announce(AiGenSession $session, int $expertId, string $scope, string $state = 'working'): void
    {
        $turn = TurnContext::current();
        $expert = self::find(self::roster($session), $expertId);

        if ($turn === null || $expert === null || ! method_exists($turn, 'agent')) {
            return;
        }

        $turn->agent($expert['expert_id'], $expert['name'], $expert['role'], $scope, $state);
    }

    // ---------- 内部 ----------

    private static function resolveForm(AiGenSession $session, string $columnKey, ?Blueprint $blueprint): ?array
    {
        $roster = self::roster($session);

        if ($roster === []) {
            return null;
        }

        $blueprint ??= app(BlueprintRepository::class)->latest($session);
        $column = $blueprint->findColumn($columnKey) ?? [];
        $name = (string) ($column['name'] ?? '');
        $moduleKey = (string) ($column['module'] ?? '');

        $pack = self::pack($session, $blueprint);
        $form = $pack->formByKeyOrName($columnKey, $name);

        // 目录里记了归属就认它；没记（对话里新加的表单、老蓝图）再按蓝本和所属模块推
        $expert = self::find($roster, $column['expert_id'] ?? null)
            ?? self::find($roster, $form['expert_id'] ?? null)
            ?? self::forModule($session, $moduleKey, $blueprint);

        // 只请了子专家、而这张表单不归他们管：照通用方式生成
        if ($expert === null) {
            return null;
        }

        $moduleName = '';

        foreach ($blueprint->modules() as $module) {
            if ((string) ($module['key'] ?? '') === $moduleKey) {
                $moduleName = (string) ($module['name'] ?? '');
            }
        }

        $fields = is_array($form['fields'] ?? null) ? array_values(array_filter($form['fields'], 'is_array')) : [];
        $shared = self::sharedFor($blueprint, $pack, $columnKey);

        // 蓝本里的 key 到目录里可能已经改了，关联要指向真实存在的那张
        $byPackKey = array_column($shared, 'key', 'pack_key');

        foreach ($fields as $i => $field) {
            if (! isset($field['target_form_key'])) {
                continue;
            }

            $target = $byPackKey[$field['target_form_key']]
                ?? self::columnKeyOf($blueprint, (string) $field['target_form_key'], (string) ($field['target_form_name'] ?? $pack->form((string) $field['target_form_key'])['name'] ?? ''));

            // 那张表这一期没建：先用文字填，不能指向一张没有的表
            if ($target === null) {
                unset($fields[$i]['target_form_key'], $fields[$i]['target_form_name']);
                $fields[$i]['type'] = 'input_text';

                continue;
            }

            $fields[$i]['target_form_key'] = $target;
        }

        $shared = array_map(static fn (array $s): array => ['key' => $s['key'], 'name' => $s['name']], $shared);
        $glossary = self::glossaryFor($pack, $expert['expert_id'], $name.' '.$moduleName.' '.json_encode($fields, JSON_UNESCAPED_UNICODE));
        $persona = mb_substr($expert['persona'], 0, self::PERSONA_CHARS);

        return [
            'expert_id' => $expert['expert_id'],
            'name' => $expert['name'],
            'code' => $expert['code'],
            'role' => $expert['role'],
            'persona' => $persona,
            'module_key' => $moduleKey,
            'module_name' => $moduleName,
            'purpose' => (string) ($form['purpose'] ?? ''),
            'baseline_fields' => $fields,
            'approval_hint' => (string) ($form['approval_hint'] ?? ''),
            'print_hint' => (string) ($form['print_hint'] ?? ''),
            'shared_forms' => $shared,
            'glossary' => $glossary,
            'prompt' => self::formPrompt($expert, $persona, $shared, $glossary),
        ];
    }

    private static function columnKeyOf(Blueprint $blueprint, string $packKey, string $name): ?string
    {
        if ($blueprint->isFormColumn($packKey)) {
            return $packKey;
        }

        foreach ($blueprint->formColumns() as $column) {
            if (FormConcept::same($column, ['name' => $name])) {
                return (string) $column['key'];
            }
        }

        return null;
    }

    /**
     * 几位专家共用、而且目录里确实有的表单（不含自己）。
     *
     * @return array<int, array{key: string, name: string, pack_key: string}>
     */
    private static function sharedFor(Blueprint $blueprint, KnowledgePack $pack, string $selfKey): array
    {
        $found = [];
        $recorded = is_array($blueprint->get('shared_forms')) ? $blueprint->get('shared_forms') : [];

        foreach (array_merge($pack->sharedForms(), $recorded) as $target) {
            $key = (string) ($target['key'] ?? '');

            foreach ($blueprint->formColumns() as $column) {
                $columnKey = (string) ($column['key'] ?? '');

                if ($columnKey === $key || FormConcept::same($column, ['name' => $target['name'] ?? ''])) {
                    if ($columnKey !== $selfKey) {
                        $found[$columnKey] ??= ['key' => $columnKey, 'name' => (string) ($column['name'] ?? ''), 'pack_key' => $key];
                    }

                    break;
                }
            }
        }

        return array_values($found);
    }

    /** @return array<int, array{term: string, explain: string}> 只给这张表单真的会碰到的术语 */
    private static function glossaryFor(KnowledgePack $pack, int $expertId, string $haystack): array
    {
        $terms = [];

        foreach ($pack->glossary() as $item) {
            $term = trim((string) ($item['term'] ?? ''));

            if ($term === '' || mb_stripos($haystack, $term) === false || (isset($item['expert_id']) && (int) $item['expert_id'] !== $expertId)) {
                continue;
            }

            $terms[] = ['term' => $term, 'explain' => mb_substr((string) ($item['explain'] ?? ''), 0, 120)];

            if (count($terms) >= self::GLOSSARY_TERMS) {
                break;
            }
        }

        return $terms;
    }

    private static function formPrompt(array $expert, string $persona, array $shared, array $glossary): string
    {
        $parts = ['【这张表单由「'.$expert['name'].'」负责】'.($persona !== '' ? "\n".$persona : '')];

        if ($shared !== []) {
            $lines = ['【整套系统共用的资料表】下面这些表单只有一张，各个模块都用它。本表单要填到它们时，用 select_data 关联过去，'
                .'不要写成文本框，也不要把对方的字段重复建一遍：'];

            foreach ($shared as $form) {
                $lines[] = '- '.$form['name'].'（'.$form['key'].'）';
            }

            $parts[] = implode("\n", $lines);
        }

        if ($glossary !== []) {
            $parts[] = "【行业术语】\n".implode("\n", array_map(static fn (array $t): string => '- '.$t['term'].'：'.$t['explain'], $glossary));
        }

        return implode("\n\n", $parts);
    }

    /** @param array<int, array<string, mixed>> $roster */
    private static function composed(AiGenSession $session, array $roster, array $selected): KnowledgePack
    {
        $key = implode(',', $selected);
        $cached = self::$cache[$session];

        if (! isset($cached['packs'][$key])) {
            // 只留最近一份：勾选一变，旧的就再也用不上了
            $cached['packs'] = [$key => TeamPackComposer::compose(array_map(static fn (array $e): array => [
                'expert_id' => $e['expert_id'],
                'name' => $e['name'],
                'role' => $e['role'],
                'pack' => $e['expert']->knowledgePack($e['version']),
            ], $roster), $selected)];
            self::$cache[$session] = $cached;
        }

        return $cached['packs'][$key];
    }

    /** @return array<int, array{expert_id: int, version: int|null, scope: string, reason: string}> */
    private static function rawMembers(AiGenSession $session): array
    {
        $team = is_array($session->routing_json) ? ($session->routing_json['team'] ?? null) : null;
        $members = [];

        foreach (is_array($team['members'] ?? null) ? $team['members'] : [] as $member) {
            $id = is_array($member) ? (int) ($member['expert_id'] ?? 0) : 0;

            if ($id > 0 && ! isset($members[$id])) {
                $members[$id] = [
                    'expert_id' => $id,
                    'version' => isset($member['version']) ? (int) $member['version'] : null,
                    'scope' => (string) ($member['scope'] ?? ''),
                    'reason' => (string) ($member['reason'] ?? ''),
                ];
            }
        }

        return array_values($members);
    }

    /** @return array<string, mixed> */
    private static function entry(AiExpert $expert, ?int $version, string $role, string $scope, string $reason): array
    {
        return [
            'expert_id' => (int) $expert->id,
            'name' => (string) $expert->name,
            'code' => (string) $expert->code,
            'version' => $version,
            'role' => $role,
            'scope' => $scope,
            'reason' => $reason,
            'persona' => trim((string) $expert->persona),
            'expert' => $expert,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<string, mixed>|null
     */
    private static function find(array $roster, mixed $expertId): ?array
    {
        foreach ($roster as $expert) {
            if ($expertId !== null && $expert['expert_id'] === (int) $expertId) {
                return $expert;
            }
        }

        return null;
    }
}
