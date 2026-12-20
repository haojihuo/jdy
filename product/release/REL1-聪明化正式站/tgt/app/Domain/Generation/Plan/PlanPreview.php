<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Models\AiGenPlan;
use App\Models\AiGenProposal;

/**
 * 原型数据（契约 43 · 4.2）：把 PlanDiff 的结果包成前端直接画的 JSON。
 *
 * preview_json 里存「去掉 plan 段和 impact 结果」的部分；plan 段（状态、能不能点就这样做）读的时候现算。
 * 所有给客户看的文字都在这里或 PlanDiff 里拼，不出现 key、id、code、op 名（技术叫法只在 tech 里）。
 */
final class PlanPreview
{
    public const COVERAGE_NOTE = '可能还有平台里手工设置的关联未列出（流程结束自动生成的单据、手工加的报表、打印模板、审批设置），改完请到平台里看一眼。';

    /** 哈希、比较时去掉的易变键 */
    private const VOLATILE = ['impact', 'changed_since_previous', 'changed_since_view', 'badges', 'resolved', 'previous_choice', 'records', 'running'];

    /**
     * @param  array  $diff  PlanDiff::compute
     * @param  array  $refsBefore
     * @param  array  $refsAfter
     * @param  array<string, array>  $resolutions
     * @return array<string, mixed>
     */
    public static function build(array $diff, array $refsBefore, array $refsAfter, bool $published, AiGenProposal $proposal, array $resolutions = []): array
    {
        $names = [];
        foreach ($refsBefore['forms'] ?? [] as $k => $f) {
            $names[$k] = (string) $f['name'];
        }
        foreach ($refsAfter['forms'] ?? [] as $k => $f) {
            $names[$k] = (string) $f['name'];
        }
        $formName = static fn (string $k): string => $names[$k] ?? '';
        $fieldLabel = static function (string $form, string $fid) use ($diff): string {
            $find = static function (array $fields) use (&$find, $fid): ?string {
                foreach ($fields as $f) {
                    if (($f['ref'] ?? null) === $fid) {
                        return (string) $f['label'];
                    }
                    $hit = $find($f['children'] ?? []);
                    if ($hit !== null) {
                        return $hit;
                    }
                }

                return null;
            };

            return $find($diff['forms'][$form]['fields'] ?? []) ?? '';
        };

        $invalid = PlanInvalids::build($diff['invalid'], $formName, $fieldLabel, $resolutions);

        // 会失效项所在的单据可能是「只被引用」的灰卡（user 端没被改）：确保它出现并标上「要你定」
        foreach ($invalid as $item) {
            foreach ($diff['cards'] as &$card) {
                if ($card['form'] === $item['form'] && ! in_array('要你定', $card['badges'], true)) {
                    $card['badges'][] = '要你定';
                    if ($card['state'] === 'related') {
                        $card['state'] = 'changed';
                        $card['related_only'] = false;
                        $card['badges'] = array_values(array_diff($card['badges'], ['关联 · 不改']));
                        $card['counts']['invalid']++;
                        $card['lines'][] = '「'.$item['label'].'」会失效，要你定';
                        $diff['forms'][$item['form']]['state'] = 'changed';
                        $diff['forms'][$item['form']]['header_note'] = null;
                    }
                }
            }
            unset($card);
        }

        $counts = ['forms' => 0, 'items' => 0, 'add' => 0, 'change' => 0, 'delete' => 0, 'invalid' => count($invalid)];
        foreach ($diff['cards'] as $card) {
            if ($card['related_only']) {
                continue;
            }
            $counts['forms']++;
            foreach (['add', 'change', 'delete'] as $k) {
                $counts[$k] += $card['counts'][$k];
            }
        }
        $counts['items'] = $counts['add'] + $counts['change'] + $counts['delete'] + $counts['invalid'];

        $unresolved = array_values(array_unique([...($refsBefore['unresolved'] ?? []), ...($refsAfter['unresolved'] ?? [])], SORT_REGULAR));
        $coverage = $published
            ? ['blueprint' => 'read', 'platform_forms' => 'pending', 'doc_rules' => 'not_checked', 'manual_data_flows' => 'not_checked', 'manual_prints' => 'not_checked', 'manual_flows' => 'not_checked']
            : ['blueprint' => 'read', 'platform_forms' => 'not_applicable', 'doc_rules' => 'not_applicable', 'manual_data_flows' => 'not_applicable', 'manual_prints' => 'not_applicable', 'manual_flows' => 'not_applicable'];
        $coverage['unresolved'] = array_map(static fn (array $u): array => ['what' => (string) ($u['what'] ?? '')], $unresolved);
        $coverage['note'] = self::coverageNote($coverage);

        $losses = [];
        foreach ($diff['deleted'] as $d) {
            if ($d['moved'] ?? false) {
                // 复测 N3：认成「挪」的不是删掉。老数据搬不过去时照原型上的说法记一条，搬得过去就不算丢
                $move = self::itemOf($diff['forms'][$d['form']]['fields'] ?? [], (string) $d['field'])['move'] ?? null;
                if (is_array($move) && ! ($move['data']['auto'] ?? false)) {
                    $to = $formName((string) ($move['to_form'] ?? ''));
                    $losses[] = $formName($d['form']).'的「'.$d['label'].'」：挪到'.$to.'，'.(string) ($move['data']['text'] ?? '老数据不会自动搬过去');
                }

                continue;
            }
            $losses[] = $formName($d['form']).'的「'.$d['label'].'」：删掉后已填的内容不再显示';
        }
        foreach ($diff['cards'] as $card) {
            if ($card['is_removed']) {
                $losses[] = '整张「'.$card['name'].'」删掉，已有的数据不再显示';
            }
        }

        $newForms = [];
        foreach ($diff['cards'] as $card) {
            if ($card['is_new']) {
                $newForms[] = (string) $card['name'];
            }
        }
        [$gapLines, $gapLinks] = self::firstPhaseGaps($proposal, $refsAfter);

        return [
            'headline' => self::headline($diff['cards']),
            'counts' => $counts,
            'since_previous' => null,
            'invalid' => $invalid,
            'cards' => $diff['cards'],
            'folded_related' => $diff['folded_related'],
            'links' => [...$diff['links'], ...$gapLinks],
            'forms' => $diff['forms'],
            'order' => $diff['order'],
            'coverage' => $coverage,
            'losses' => array_values(array_unique($losses)),
            'unmet' => self::mergeUnmet(self::unmet($proposal, $newForms), $gapLines),
        ];
    }

    /** 客户亲口说的话（出卡时存的；老方案按原话 + 答案） */
    public static function said(AiGenProposal $proposal): string
    {
        $stored = $proposal->analysis_json['said'] ?? null;
        if (is_string($stored) && trim($stored) !== '') {
            return $stored;
        }

        return trim((string) $proposal->instruction."\n".implode("\n", array_map('strval', array_values($proposal->answers_json ?? []))));
    }

    /**
     * 客户要了、方案里却没做到的：搬老数据（第一期做不到，契约 43 · 12）；流程走完自动生成另一张单
     * （R2 起能做：方案里配上了就不算，没配上才进清单并画一条 status = unmet 的「还没配上」线）。
     *
     * @return array{0: list<string>, 1: list<array>}
     */
    private static function firstPhaseGaps(AiGenProposal $proposal, array $refsAfter): array
    {
        $said = self::said($proposal);
        $forms = [];
        foreach ($refsAfter['forms'] ?? [] as $key => $f) {
            if (in_array($f['node_type'] ?? '', ['form', 'flow_form'], true) && (string) ($f['name'] ?? '') !== '') {
                $forms[(string) $key] = (string) $f['name'];
            }
        }
        $lines = [];
        $links = [];
        // R2：方案里加了、但目标单据有必填项生成时填不了的规则：「还没配上：××单的『××』是必填，告诉我从哪带或填什么」
        $unready = [];
        foreach (is_array($refsAfter['doc_rules_unready'] ?? null) ? $refsAfter['doc_rules_unready'] : [] as $u) {
            $from = (string) ($u['source'] ?? '');
            $to = (string) ($u['target'] ?? '');
            $unready[$from.'|'.$to] = true;
            $lines[] = (string) $u['text'].'。';
            $links[] = [
                'id' => 'l_'.substr(sha1($from.'|'.$to.'|doc_rule'), 0, 8),
                'from' => $from,
                'to' => $to,
                'kind' => 'doc_rule',
                'label' => ($forms[$from] ?? $from).'自动生成'.($forms[$to] ?? $to).'还没配上',
                'status' => 'unmet',
                'fields' => [],
            ];
        }
        if ($said === '') {
            return [$lines, $links];
        }
        $after = Blueprint::fromArray(['columns' => array_map(static fn (string $k, string $n): array => ['key' => $k, 'name' => $n, 'node_type' => 'form'], array_keys($forms), array_values($forms))]);
        $kinds = array_values(array_intersect(CapabilityGaps::requested($said, array_values($forms)), [CapabilityGaps::AUTO_CREATE, CapabilityGaps::MIGRATE]));
        foreach ($kinds as $kind) {
            if ($kind !== CapabilityGaps::AUTO_CREATE) {
                $lines[] = CapabilityGaps::explain($kind, $after, $said);

                continue;
            }
            // R2：自动生成另一张单能做了（单据生成规则）。方案里真配上了，原型上就是一条普通的「自动生成」连线（PlanDiff 画），不再进「做不到」
            $clause = CapabilityGaps::clause($kind, $said, array_values($forms));
            [$from, $to] = $clause !== null ? \App\Domain\Generation\DocRules\DocRuleSaid::ends($clause, $forms) : [null, null];
            $configured = array_filter($refsAfter['edges'] ?? [], static fn (array $e): bool => ($e['kind'] ?? '') === 'doc_rule'
                && ($from === null || ($e['target']['form'] ?? null) === $from)
                && ($to === null || ($e['user']['form'] ?? null) === $to)) !== [];
            if ($configured || ($from !== null && $to !== null && isset($unready[$from.'|'.$to])) || ($unready !== [] && ($from === null || $to === null))) {
                continue;
            }
            $lines[] = CapabilityGaps::explain($kind, $after, $said);
            if ($from !== null && $to !== null) {
                $links[] = [
                    'id' => 'l_'.substr(sha1($from.'|'.$to.'|doc_rule'), 0, 8),
                    'from' => $from,
                    'to' => $to,
                    'kind' => 'doc_rule',
                    'label' => '「'.$clause.'」还没配上',
                    'status' => 'unmet',
                    'fields' => [],
                ];
            }
        }

        return [$lines, $links];
    }

    /** @param list<string> $stored @param list<string> $gaps */
    private static function mergeUnmet(array $stored, array $gaps): array
    {
        foreach ($gaps as $line) {
            // R2 还没配上的具体规则（缺哪几项必填）：比泛泛的「这次还没配上自动生成」具体，换掉它
            if (str_contains($line, '还没配上：')) {
                $stored = array_values(array_filter($stored, static fn (string $l): bool => ! str_contains($l, '这次还没配上自动生成')));
                $stored[] = $line;

                continue;
            }
            $marker = str_contains($line, '生成规则') ? '生成规则' : '老数据';
            $already = array_filter($stored, static fn (string $l): bool => str_contains($l, $marker));
            if ($already === []) {
                $stored[] = $line;
            }
        }

        return array_values(array_unique($stored));
    }

    public static function coverageNote(array $coverage): ?string
    {
        foreach (['blueprint', 'platform_forms', 'doc_rules', 'manual_data_flows', 'manual_prints', 'manual_flows'] as $k) {
            if (! in_array($coverage[$k] ?? 'not_applicable', ['read', 'not_applicable'], true)) {
                return self::COVERAGE_NOTE;
            }
        }

        return null;
    }

    /** sha1(cards+forms+links+invalid 的规范化 JSON，去掉易变键) */
    public static function hash(array $preview): string
    {
        return sha1(PlanDiff::canon(self::stable([
            'cards' => $preview['cards'] ?? [],
            'forms' => $preview['forms'] ?? [],
            'links' => $preview['links'] ?? [],
            'invalid' => $preview['invalid'] ?? [],
        ])));
    }

    /**
     * 第 2 版起：和上一版按单据逐张比，标「这版有变化」。summary 由程序按变化项拼，不让模型写。
     *
     * @return array<string, mixed> 改过标记的 preview
     */
    public static function withSincePrevious(array $preview, ?array $previous, int $previousVersion): array
    {
        if ($previous === null) {
            return $preview;
        }
        $forms = [];
        $items = [];
        $texts = [];
        $prevForms = $previous['forms'] ?? [];
        foreach ($preview['forms'] as $key => $page) {
            $old = $prevForms[$key] ?? null;
            if ($old !== null && PlanDiff::canon(self::stable($old)) === PlanDiff::canon(self::stable($page))) {
                continue;
            }
            $match = self::matchItems($old['fields'] ?? [], $page['fields'], self::estimatedPage($page));
            $lines = [];
            $preview['forms'][$key]['fields'] = self::mapFields($page['fields'], static function (array $f) use ($match, &$items, &$lines): array {
                $o = $match['pairs'][$f['id']] ?? null;
                $renamed = $match['renamed'][$f['id']] ?? null;
                if ($renamed !== null) {
                    $f['changed_since_previous'] = true;
                    $items[] = $f['id'];
                    $lines[] = '「'.$renamed.'」改名为「'.$f['label'].'」';
                } elseif ($o === null ? $f['status'] !== 'same' : self::itemCanon($o) !== self::itemCanon($f)) {
                    $f['changed_since_previous'] = true;
                    $items[] = $f['id'];
                    $lines[] = $f['text'] ?? ('「'.$f['label'].'」'.self::statusWord($f['status']));
                }

                return $f;
            });
            foreach ($match['gone'] as $g) {
                if (($g['status'] ?? 'same') !== 'same') {
                    $lines[] = '不再'.self::statusVerb((string) $g['status']).'「'.$g['label'].'」';
                }
            }
            if ($match['reordered']) {
                $lines[] = '调了填写项的顺序';
            }
            // 复测 N4：只是换了顺序、改了名的不算「加」；单据整页一样（只差编号）就不算这版有变化
            $rest = static fn (array $p): string => PlanDiff::canon(self::stable(array_diff_key($p, ['fields' => 1])));
            if ($old !== null && $lines === [] && $rest($old) === $rest($page)) {
                continue;
            }
            $forms[] = $key;
            $name = (string) $page['name'];
            $texts[] = $name.($lines !== [] ? '：'.implode('；', array_slice($lines, 0, 3)) : '有变化');
        }
        // 上一版有、这一版没了的单据
        foreach (array_diff(array_keys($prevForms), array_keys($preview['forms'])) as $gone) {
            $forms[] = $gone;
            $texts[] = (string) ($prevForms[$gone]['name'] ?? '').'这版不改了';
        }
        foreach ($preview['cards'] as &$card) {
            if (in_array($card['form'], $forms, true)) {
                $card['changed_since_previous'] = true;
                $card['badges'][] = '这版有变化';
            }
        }
        unset($card);

        $summary = $forms === []
            ? '比上一版：单据和填写项都没变。'
            : '比上一版：'.(count($forms) === 1 ? '只动了' : '动了').implode('；', $texts).'。';

        $preview['since_previous'] = ['previous_version' => $previousVersion, 'summary' => $summary, 'forms' => array_values($forms), 'items' => array_values(array_unique($items))];

        return $preview;
    }

    /**
     * 重算后和客户刚看过的不一样：标 changed_since_view。
     * 复测 N5：只标真的和刚才看到的不一样的项。刚才整页没画出来、这次也不改的（只是被引用才露出来的整页「不改」）不标。
     */
    public static function withChangedSinceView(array $preview, array $old): array
    {
        $oldForms = $old['forms'] ?? [];
        foreach ($preview['forms'] as $key => $page) {
            $o = $oldForms[$key] ?? null;
            if ($o !== null && PlanDiff::canon(self::stable($o)) === PlanDiff::canon(self::stable($page))) {
                continue;
            }
            $match = self::matchItems($o['fields'] ?? [], $page['fields'], self::estimatedPage($page));
            $hit = false;
            $seen = $o !== null;
            $preview['forms'][$key]['fields'] = self::mapFields($page['fields'], static function (array $f) use ($match, $seen, &$hit): array {
                $before = $match['pairs'][$f['id']] ?? null;
                // 刚才看过的单里多出来的项要标；刚才整页都没画出来、这次也不改的项不标
                $changed = isset($match['renamed'][$f['id']])
                    || ($before === null ? ($seen || $f['status'] !== 'same') : self::itemCanon($before) !== self::itemCanon($f));
                if ($changed) {
                    $f['changed_since_view'] = true;
                    $hit = true;
                }

                return $f;
            });
            $gone = array_filter($match['gone'], static fn (array $g): bool => ($g['status'] ?? 'same') !== 'same');
            if ($hit || $gone !== [] || ($o === null && ($page['state'] ?? '') !== 'related')) {
                foreach ($preview['cards'] as &$card) {
                    if ($card['form'] === $key) {
                        $card['changed_since_view'] = true;
                    }
                }
                unset($card);
            }
        }

        return $preview;
    }

    /** 原型里标了「看过之后有变化」的项数（回复里说的「有 N 处」照这个数） */
    public static function changedSinceViewCount(array $preview): int
    {
        $n = 0;
        foreach ($preview['forms'] ?? [] as $page) {
            foreach (self::flatFields($page['fields'] ?? []) as $f) {
                $n += ($f['changed_since_view'] ?? false) ? 1 : 0;
            }
        }

        return $n;
    }

    /** 新单据的预计填写项：编号按顺序排，前后两版同一项编号可能不同，要按名字对 */
    private static function estimatedPage(array $page): bool
    {
        if (($page['estimated'] ?? false) === true) {
            return true;
        }
        foreach (self::flatFields($page['fields'] ?? []) as $f) {
            if (($f['estimated'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * 两版同一张单的填写项配对。现有单据按编号；新单据的预计项按名字，名字对不上、同一位置同一种填法的算改名。
     *
     * @return array{pairs: array<string, array>, renamed: array<string, string>, gone: list<array>, reordered: bool}
     */
    private static function matchItems(array $oldFields, array $newFields, bool $byLabel): array
    {
        $old = self::flatFields($oldFields);
        $new = self::flatFields($newFields);
        $pairs = [];
        $usedOld = [];
        $renamed = [];
        if (! $byLabel) {
            $byId = [];
            foreach ($old as $i => $f) {
                $byId[$f['id']] = $i;
            }
            $order = [];
            foreach ($new as $f) {
                if (isset($byId[$f['id']])) {
                    $pairs[$f['id']] = $old[$byId[$f['id']]];
                    $usedOld[$byId[$f['id']]] = true;
                    $order[] = $byId[$f['id']];
                }
            }
        } else {
            $byLabelIdx = [];
            foreach ($old as $i => $f) {
                $byLabelIdx[(string) $f['label']][] = $i;
            }
            $order = [];
            foreach ($new as $f) {
                $label = (string) $f['label'];
                $i = ($byLabelIdx[$label] ?? []) === [] ? null : array_shift($byLabelIdx[$label]);
                if ($i !== null) {
                    $pairs[$f['id']] = $old[$i];
                    $usedOld[$i] = true;
                    $order[] = $i;
                }
            }
            foreach ($new as $j => $f) {
                if (isset($pairs[$f['id']]) || ! isset($old[$j]) || isset($usedOld[$j])) {
                    continue;
                }
                if (($old[$j]['type']['tech'] ?? null) === ($f['type']['tech'] ?? null)) {
                    $pairs[$f['id']] = $old[$j];
                    $usedOld[$j] = true;
                    $renamed[$f['id']] = (string) $old[$j]['label'];
                }
            }
        }
        $sorted = $order;
        sort($sorted);
        $reordered = $order !== $sorted;
        $gone = [];
        foreach ($old as $i => $f) {
            if (! isset($usedOld[$i])) {
                $gone[] = $f;
            }
        }

        return ['pairs' => $pairs, 'renamed' => $renamed, 'gone' => $gone, 'reordered' => $reordered];
    }

    /** 比一项前后是不是一样：编号、文字说明（含名字）不算 */
    private static function itemCanon(array $f): string
    {
        return PlanDiff::canon(self::stable(array_diff_key($f, ['children' => 1, 'id' => 1, 'ref' => 1, 'text' => 1])));
    }

    private static function statusVerb(string $status): string
    {
        return match ($status) {
            'add', 'moved_in' => '加',
            'delete', 'moved_out' => '删',
            default => '改',
        };
    }

    public static function stable(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        $out = [];
        foreach ($v as $k => $x) {
            if (is_string($k) && in_array($k, self::VOLATILE, true)) {
                continue;
            }
            $out[$k] = self::stable($x);
        }

        return $out;
    }

    /** 原型里 ref 为 $ref 的那一项；没有返回 [] */
    private static function itemOf(array $fields, string $ref): array
    {
        foreach (self::flatFields($fields) as $f) {
            if (($f['ref'] ?? null) === $ref) {
                return $f;
            }
        }

        return [];
    }

    /** @return list<array> */
    public static function flatFields(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $out[] = $f;
            foreach (self::flatFields($f['children'] ?? []) as $c) {
                $out[] = $c;
            }
        }

        return $out;
    }

    private static function mapFields(array $fields, callable $fn): array
    {
        foreach ($fields as $i => $f) {
            $f = $fn($f);
            if (isset($f['children'])) {
                $f['children'] = self::mapFields($f['children'], $fn);
            }
            $fields[$i] = $f;
        }

        return $fields;
    }

    private static function statusWord(string $status): string
    {
        return match ($status) {
            'same' => '不改了',
            'add' => '要加',
            'delete' => '要删',
            default => '有变化',
        };
    }

    private static function headline(array $cards): string
    {
        $active = [];
        $related = [];
        foreach ($cards as $c) {
            if ($c['related_only']) {
                $related[] = $c['name'];

                continue;
            }
            $active[] = match ($c['state']) {
                'new' => '新建的'.$c['name'],
                'removed' => '删掉的'.$c['name'],
                default => $c['name'],
            };
        }
        if ($active === []) {
            return '这版方案没有改到任何单据。';
        }
        $text = '这次会动 '.count($active).' 张：'.implode('、', $active);
        if ($related !== []) {
            $text .= '；'.implode('、', array_slice($related, 0, 3)).(count($related) > 3 ? ' 等 '.count($related).' 张' : '').'只被引用，不改';
        }

        return $text.'。';
    }

    /**
     * ProposalService 已算好写在方案分析里的「做不到」。
     * 老方案里「新建 X 单这条不会生效」是误报（新单据的填写项接着生成，试用 S1），去掉。
     *
     * @param  list<string>  $newForms  这版新建的单据名
     * @return list<string>
     */
    private static function unmet(AiGenProposal $proposal, array $newForms = []): array
    {
        $analysis = (string) ($proposal->analysis_json['analysis'] ?? '');
        $at = mb_strpos($analysis, '先说清楚，下面这些做不到或者这版方案里没有');
        if ($at === false) {
            return [];
        }
        $out = [];
        foreach (preg_split('/\n/u', mb_substr($analysis, $at)) ?: [] as $line) {
            if (! str_starts_with(trim($line), '- ')) {
                continue;
            }
            $line = trim(mb_substr(trim($line), 2));
            if (preg_match('/^「(.+)」这条同意后也不会生效/u', $line, $m) === 1) {
                foreach ($newForms as $name) {
                    if ($name !== '' && str_contains($m[1], $name)) {
                        continue 2;
                    }
                }
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * 对外的 plan 段（读的时候现算）。
     *
     * @return array<string, mixed>
     */
    public static function planSection(AiGenPlan $plan, AiGenProposal $proposal, array $preview, bool $published, bool $stale = false): array
    {
        $blocked = [];
        if ($plan->status === AiGenPlan::STATUS_EXPIRED) {
            $blocked[] = 'expired';
        }
        if ($plan->status === AiGenPlan::STATUS_DRAFT && ($preview['invalid'] ?? []) !== []) {
            $blocked[] = 'invalid';
        }
        $notice = match (true) {
            $plan->status === AiGenPlan::STATUS_EXPIRED && in_array($plan->expired_reason, [AiGenPlan::EXPIRED_OPS_UNAPPLIABLE, AiGenPlan::EXPIRED_BASE_CHANGED], true)
                => '系统在你看方案之后改过，这版方案对不上了，让我重新出一版',
            $plan->status === AiGenPlan::STATUS_EXPIRED && $plan->expired_reason === AiGenPlan::EXPIRED_TIMEOUT => '这版方案放得太久，已经过期了，让我按现在的系统重新出一版',
            $plan->status === AiGenPlan::STATUS_EXPIRED => '这版方案已经有新的一版了，请看最新的那份',
            $plan->status === AiGenPlan::STATUS_CONFIRMED => '这版方案已经执行过了',
            $plan->status === AiGenPlan::STATUS_ABANDONED => '这版方案已经放下了',
            $stale && self::changedSinceViewCount($preview) > 0 => '系统在你看方案之后改过，下面标出的 '.self::changedSinceViewCount($preview).' 处和刚才不一样了，请再看一眼',
            $stale => '系统在你看方案之后改过，这版方案要改的地方没变，原型已按现在的系统重画',
            default => '只是预览，系统还没改',
        };

        return [
            'id' => $plan->id,
            'proposal_id' => $proposal->id,
            'session_id' => $plan->session_id,
            'version' => $plan->version,
            'status' => $plan->status,
            'expired_reason' => $plan->expired_reason,
            'preview_version' => $plan->preview_version,
            'preview_hash' => $plan->preview_hash,
            'base_blueprint_id' => $plan->base_blueprint_id,
            'stale' => $stale,
            'published' => $published,
            'can_accept' => $plan->status === AiGenPlan::STATUS_DRAFT && $blocked === [],
            'blocked_by' => $blocked,
            'notice' => $notice,
            'sync_note' => $published ? '点「就这样做」改的是工作台里的新版本，正在用的系统要点「同步到系统」才变。' : null,
        ];
    }
}
