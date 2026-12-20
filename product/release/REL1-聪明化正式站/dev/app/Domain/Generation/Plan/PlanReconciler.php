<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\ExecutionReport;
use Illuminate\Support\Facades\Log;

/**
 * 执行后「和原型对账」（契约 43 · 6）：原型（期望）对「基准 vs 实际落地」重算一次的 PlanDiff（实际），逐项比。
 *
 * 绝不说「已按方案执行」：对不上的按单据说哪一处没做到；多改了原型里没有的也列出来并记日志（只记 id 和计数）。
 */
final class PlanReconciler
{
    /** 和原型卡片计数同一个口径（复测 N6）：加 / 改（含跟着变）/ 删 / 挪 */
    private const COUNTED = ['add', 'change', 'affected', 'delete', 'moved_in', 'moved_out'];

    /**
     * @param  array  $preview  计划里存的原型
     * @return array{audit: array<string, mixed>, text: string}
     */
    public static function reconcile(int $planId, array $preview, Blueprint $base, Blueprint $applied, bool $published): array
    {
        // 和原型同一个口径：源头删了的带值规则按落地后（流水线清掉）的样子比
        [$applied, $dead] = PlannedFields::withoutDeadCarries($applied, $base);
        $actual = PlanDiff::compute($base, $applied, ReferenceIndex::of($base), ReferenceIndex::of($applied), $published, [], $dead);
        $actualItems = self::items($actual['forms']);
        $expectedItems = self::items($preview['forms'] ?? []);
        $estimated = [];
        foreach ($preview['forms'] ?? [] as $key => $page) {
            if (($page['estimated'] ?? false) === true) {
                $estimated[] = $key;
            }
        }

        $byForm = [];
        $expectedTotal = 0;
        $matchedTotal = 0;
        foreach ($expectedItems as $id => $e) {
            $form = $e['form'];
            $byForm[$form] ??= ['form' => $form, 'name' => (string) ($preview['forms'][$form]['name'] ?? ''), 'expected' => 0, 'matched' => 0, 'missing' => [], 'extra' => []];
            // 新单据的填写项是预计的：只核单据建没建出来
            if (in_array($form, $estimated, true)) {
                continue;
            }
            $byForm[$form]['expected']++;
            $expectedTotal++;
            $got = $actualItems[$id]['status'] ?? null;
            // 「挪」到 B 单本来就有的那一项（改成在 B 单填）：那一项还在就算做到（带值规则落地后由流水线清掉）
            $keptExisting = $e['existing'] && in_array($e['ref'], array_map(static fn (array $f): string => (string) ($f['id'] ?? ''), $applied->fields($form)), true);
            // 复测 N1：改成什么也要对上。原型写「从门店档案里选」，落地后还挂着带值规则（实际仍是「从巡检单带出」）不能打 ✓
            $sameShape = $e['status'] !== 'change' || $e['type'] === '' || ($actualItems[$id]['type'] ?? '') === $e['type'];
            if (($got !== null && self::norm($got) === self::norm($e['status']) && $sameShape) || $keptExisting) {
                $byForm[$form]['matched']++;
                $matchedTotal++;

                continue;
            }
            $byForm[$form]['missing'][] = $got !== null && self::norm($got) === self::norm($e['status'])
                ? ['item' => $id, 'text' => '原型里的「'.$e['label'].'」要改成「'.$e['type'].'」，实际是「'.($actualItems[$id]['type'] ?? '').'」', 'reason' => '改得不一样']
                : ['item' => $id, 'text' => '原型里的「'.$e['label'].'」这次没'.self::verb($e['status']), 'reason' => $got === null ? '没有对应的改动' : '实际是「'.self::norm($got).'」'];
        }
        foreach ($estimated as $form) {
            $byForm[$form] ??= ['form' => $form, 'name' => (string) ($preview['forms'][$form]['name'] ?? ''), 'expected' => 0, 'matched' => 0, 'missing' => [], 'extra' => []];
            // 按项数算（复测 N6）：原型上画了几项预计的就算几处；单据建出来了就都算到（填写项接着由流水线补）
            $n = max(1, count(array_filter($expectedItems, static fn (array $e): bool => $e['form'] === $form)));
            $byForm[$form]['expected'] += $n;
            $expectedTotal += $n;
            if (isset($actual['forms'][$form]) && $actual['forms'][$form]['state'] === 'new') {
                $byForm[$form]['matched'] += $n;
                $matchedTotal += $n;
            } else {
                $byForm[$form]['missing'][] = ['item' => $form, 'text' => '原型里的新单据「'.$byForm[$form]['name'].'」这次没建出来', 'reason' => '没有对应的改动'];
            }
        }

        $extra = [];
        foreach ($actualItems as $id => $a) {
            if (isset($expectedItems[$id]) || in_array($a['form'], $estimated, true)) {
                continue;
            }
            $line = ['item' => $id, 'text' => (string) ($actual['forms'][$a['form']]['name'] ?? '').'的「'.$a['label'].'」也'.self::done($a['status'])];
            $extra[] = $line;
            if (isset($byForm[$a['form']])) {
                $byForm[$a['form']]['extra'][] = $line;
            }
        }
        if ($extra !== []) {
            Log::warning('ai.plan.extra_change', ['plan_id' => $planId, 'count' => count($extra)]);
        }

        $audit = [
            'plan_id' => $planId,
            'expected' => $expectedTotal,
            'matched' => $matchedTotal,
            'by_form' => array_values($byForm),
            'extra' => $extra,
            'estimated_forms' => $estimated,
            // 原型「做不到」清单里的（第一期做不到的自动生成、搬老数据等）：执行后照样没做到（试用 M1）
            'unmet' => array_values(array_filter(array_map('strval', is_array($preview['unmet'] ?? null) ? $preview['unmet'] : []), static fn (string $l): bool => trim($l) !== '')),
        ];

        return ['audit' => $audit, 'text' => self::text($audit, $published)];
    }

    /** 把对账段插到 ExecutionReport 正文之后、撤回提示之前 */
    public static function insertInto(string $reply, string $text): string
    {
        if ($text === '') {
            return $reply;
        }
        $at = mb_strpos($reply, ExecutionReport::UNDO_HINT);
        if ($at === false) {
            return rtrim($reply)."\n\n".$text;
        }

        return rtrim(mb_substr($reply, 0, $at))."\n\n".$text."\n\n".mb_substr($reply, $at);
    }

    /** @param string $reply 已经写好的回复：「没做到的」里说过的不再重复，只指过去 */
    public static function text(array $audit, bool $published, string $reply = ''): string
    {
        $lines = [];
        $forms = $audit['by_form'];
        $unmet = is_array($audit['unmet'] ?? null) ? $audit['unmet'] : [];
        if ($audit['expected'] > 0 && $audit['matched'] === $audit['expected'] && $unmet !== []) {
            // 有做不到的就不能说「都改好了 ✓」
            $lines[] = '和原型对账：原型里画出来的 '.$audit['expected'].' 处改好了，但还有 '.count($unmet).' 件这版做不到、没有改。';
            foreach ($forms as $f) {
                $lines[] = $f['name'].'：'.$f['expected'].' 处 ✓';
            }
        } elseif ($audit['expected'] > 0 && $audit['matched'] === $audit['expected']) {
            $lines[] = '和原型对账：'.count($forms).' 张单据、原型里的 '.$audit['expected'].' 处都改好了 ✓';
            foreach ($forms as $f) {
                $lines[] = $f['name'].'：'.$f['expected'].' 处 ✓';
            }
        } else {
            $lines[] = '和原型对账：原型里的 '.$audit['expected'].' 处，这次改好了 '.$audit['matched'].' 处。';
            foreach ($forms as $f) {
                if ($f['missing'] === []) {
                    $lines[] = $f['name'].'：'.$f['expected'].' 处 ✓';

                    continue;
                }
                foreach ($f['missing'] as $m) {
                    $lines[] = $f['name'].'：'.$m['text'];
                }
            }
        }
        if ($audit['extra'] !== []) {
            $lines[] = '另外多改了原型里没有的：'.implode('；', array_slice(array_column($audit['extra'], 'text'), 0, 5));
        }
        $notSaid = array_values(array_filter($unmet, static fn (string $l): bool => $reply === '' || ! str_contains($reply, $l)));
        foreach ($notSaid as $l) {
            $lines[] = '没做到：'.$l;
        }
        if ($unmet !== [] && $notSaid === []) {
            $lines[] = '没做到的 '.count($unmet).' 件见上面「没做到的」。';
        }
        foreach ($audit['estimated_forms'] as $key) {
            foreach ($forms as $f) {
                if ($f['form'] === $key) {
                    $lines[] = $f['name'].'是新的，填写项按预计搭，搭好后可能多几项或少几项。';
                }
            }
        }
        if ($published) {
            $lines[] = '正在用的系统还没变，点「同步到系统」才会更新。';
        }

        return implode("\n", $lines);
    }

    /** @return array<string, array{form: string, label: string, status: string, ref: string, existing: bool, type: string}> */
    private static function items(array $forms): array
    {
        $out = [];
        foreach ($forms as $key => $page) {
            if (($page['state'] ?? '') === 'related') {
                continue;
            }
            foreach (PlanPreview::flatFields($page['fields'] ?? []) as $f) {
                if (in_array($f['status'], self::COUNTED, true)) {
                    $out[$f['id']] = ['form' => (string) $key, 'label' => (string) $f['label'], 'status' => (string) $f['status'],
                        'ref' => (string) ($f['ref'] ?? ''), 'existing' => $f['status'] === 'moved_in' && (bool) ($f['move']['existing'] ?? false),
                        'type' => (string) ($f['type']['plain'] ?? '')];
                }
            }
        }

        return $out;
    }

    private static function norm(string $s): string
    {
        return match ($s) {
            'moved_in' => 'add',
            'moved_out' => 'delete',
            default => $s,
        };
    }

    private static function verb(string $s): string
    {
        return match (self::norm($s)) {
            'add' => '加上',
            'delete' => '删掉',
            default => '改成',
        };
    }

    private static function done(string $s): string
    {
        return match (self::norm($s)) {
            'add' => '加了',
            'delete' => '删了',
            default => '改了',
        };
    }
}
