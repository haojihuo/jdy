<?php

namespace App\Domain\Generation\Publishing;

use App\Domain\Generation\Approver\ApproverFix;
use App\Domain\Generation\Approver\ApproverGap;
use App\Domain\Generation\Publishing\PublishFacts as F;
use App\Publish\PlanLimits;

/** 把发布事实说成人话。纯函数：同样的事实永远说同样的话，不调模型。 */
final class PublishReply
{
    /** 一句话现状 */
    public static function headline(array $f): string
    {
        return match ($f['state']) {
            F::ARCHIVED => '这套系统已经归档，不能再发布。',
            F::PUBLISHING => '正在发布，还没做完。',
            F::SYNCING => '系统已经在用，正在把改动同步过去。',
            F::NOT_BUILT => '还没到发布这一步：需求和目录确认完、表单生成好之后才能发布。',
            F::BUILDING => '还没发布：表单正在生成或检查，做完才能发布。',
            F::BLOCKED => $f['errors'] > 0 ? '还没发布：自检有 '.$f['errors'].' 处必须先改，改好才能发布。' : '还没发布：有内容没生成好，修好才能发布。',
            F::READY => '还没发布，已经可以发布了。',
            F::FAILED => '上一次发布没有成功，什么都没建出来，可以重新发布。',
            F::HALF => '系统建好了一部分，还没发布完。',
            F::PUBLISHED_GAP => '系统已经发布、可以用了，只差 '.(self::list($f['missing']) ?: '几张报表').'。',
            F::PUBLISHED => '系统已经发布，目前的内容都在系统里了。',
            F::PUBLISHED_DIRTY => '系统已经发布在用，但最近的改动还没同步过去，系统里还是改之前的样子。',
            F::SYNC_INCOMPLETE => '系统已经发布，但上次同步停在半路，要重试一次才能做完。',
            default => '',
        };
    }

    /**
     * @param  string  $ask  publish | why | what | status | hold
     */
    public static function answer(array $f, string $ask): string
    {
        $lines = [];
        if ($ask === PublishIntent::HOLD) {
            $lines[] = '好的，没有发布。发布只会在您自己点按钮的时候进行。';
        }
        $lines[] = self::headline($f);

        if ($f['state'] === F::HALF) {
            if ($f['built'] !== []) {
                $lines[] = '已建好：'.self::list($f['built'], 8).'。';
            }
            if ($f['missing'] !== []) {
                $lines[] = '还差：'.self::list($f['missing'], 8).'。';
            }
        }
        if (in_array($f['state'], [F::HALF, F::PUBLISHED_GAP], true)) {
            $lines = [...$lines, ...self::named($f), ...self::why($f)];
        }
        if ($f['errors'] > 0 && $f['state'] !== F::PUBLISHING) {
            if ($f['state'] !== F::BLOCKED) {
                $lines[] = '另外，自检有 '.$f['errors'].' 处必须先改：';
            }
            foreach ($f['first_errors'] as $message) {
                $lines[] = '- '.$message;
            }
            if ($f['errors'] > count($f['first_errors'])) {
                $lines[] = '- 还有 '.($f['errors'] - count($f['first_errors'])).' 处';
            }
        }
        if (($f['skippable'] ?? []) !== []) {
            $lines[] = '不想等的话可以先发布：'.self::list(array_column($f['skippable'], 'name'), 50).'先不建，别的照常，以后随时能补。';
        }
        if (($f['skipped'] ?? []) !== [] && in_array($f['state'], F::IN_USE, true)) {
            $lines[] = '发布时有 '.count($f['skipped']).' 样先没建：'.self::list(array_column($f['skipped'], 'name'), 50).'。想补就告诉我。';
        }
        if (($f['plan_short'] ?? []) !== [] && in_array($f['state'], [F::READY, F::FAILED, F::BLOCKED, F::HALF, F::PUBLISHED_DIRTY], true) && $ask !== PublishIntent::HOLD) {
            $maybe = array_values(array_filter($f['plan_short'], static fn (array $i): bool => $i['maybe'] ?? false));
            $sure = array_values(array_filter($f['plan_short'], static fn (array $i): bool => ! ($i['maybe'] ?? false)));
            if ($sure !== []) {
                $lines[] = '先说清楚：照现在的套餐，下面这些建不出来，其余的照常建、照常用：';
                $lines = [...$lines, ...PlanLimits::lines($sure)];
            }
            if ($maybe !== []) {
                $lines[] = '下面这些套餐里可能放不下，以发布时的结果为准，放不下的会逐条告诉您：';
                $lines = [...$lines, ...PlanLimits::lines($maybe)];
            }
            $lines[] = '可以先发布，升级后再补上，不用重做。';
        }
        if (($f['approver_gaps'] ?? []) !== [] && $ask !== PublishIntent::HOLD) {
            $lines[] = '没有审批人的步骤：'.self::list(array_map(ApproverGap::label(...), $f['approver_gaps'])).'。'.ApproverFix::howTo($f['approver_gaps']);
        }
        if ($f['sync_failed']) {
            $lines[] = '上一次同步没有成功，改动没有进到系统里。';
        }
        if ($f['checking'] && in_array($f['state'], [F::HALF, F::PUBLISHED_DIRTY], true)) {
            $lines[] = '最近的改动还在检查，检查完才能接着操作。';
        }
        if (($next = self::next($f, $ask)) !== '') {
            $lines[] = $next;
        }

        return implode("\n", array_values(array_filter($lines)));
    }

    /** @return list<string> 点名没建成的几项和各自的原因；同一个原因的合成一行 */
    private static function named(array $f): array
    {
        $by = [];
        $plan = false;
        foreach ($f['items'] as $item) {
            $name = (string) $item['name'];
            $plan = $plan || ($item['plan'] ?? false);
            $by[(string) $item['reason']][] = (string) $item['step_label'].($name !== '' ? '「'.$name.'」' : '');
        }
        $out = [];
        foreach ($by as $reason => $names) {
            $out[] = '- '.self::list(array_values(array_unique($names)), $plan ? 200 : 5).'：'.$reason;
        }

        return $out;
    }

    /** @return list<string> */
    private static function why(array $f): array
    {
        return match (true) {
            $f['cause'] === 'platform' && $f['streak'] >= F::STREAK_LIMIT => [
                '连着 '.$f['streak'].' 次都卡在同样的地方，是平台这边的故障，不是您的设计有问题。现在再点多半还是一样，请联系平台客服处理，好了再继续。',
            ],
            $f['cause'] === 'platform' => ['这是平台的临时故障，不是您的设计有问题。'],
            $f['cause'] === 'design' => ['有几项被平台退了回来，要先改一改；告诉我改哪一项就行。'],
            $f['cause'] === 'plan' => ['这几项是套餐限制，不是您的设计有问题；升级之后就能补上，不用重做。'],
            $f['cause'] === 'quota' => ['套餐的数据工厂额度用完了，升级套餐或删掉几条现有报表后再补。'],
            $f['cause'] === 'empty' => ['这些报表统计的单据里还没有数据，录几条之后再补。'],
            $f['cause'] === 'quota_empty' => ['一部分是数据工厂额度用完了，一部分是单据里还没有数据。'],
            default => [],
        };
    }

    private static function next(array $f, string $ask): string
    {
        $action = $f['actions'][0] ?? null;
        if ($action === null) {
            return match ($f['state']) {
                F::PUBLISHING, F::SYNCING, F::BUILDING => '等它做完再说，这一步不用您操作。',
                default => '',
            };
        }
        $button = '「'.$action['label'].'」';
        if ($ask === PublishIntent::HOLD) {
            return '';
        }

        return match ($action['key']) {
            'publish' => '发布要您自己点：下面的'.$button.'按钮。',
            'resume' => $f['cause'] === 'plan' ? '升级之后点下面的'.$button.'，已经建好的不会重复建。' : ($f['cause'] === 'platform' && $f['streak'] >= F::STREAK_LIMIT
                ? '故障排除后点下面的'.$button.'，已经建好的不会重复建。'
                : '点下面的'.$button.'接着做，已经建好的不会重复建。'),
            'sync' => ($f['cause'] ?? '') === 'plan' && $f['state'] === F::PUBLISHED_GAP ? '升级之后点下面的'.$button.'，已经建好的不会重复建。' : '同步要您自己点：下面的'.$button.'按钮。',
            'publish_skip' => '点下面的'.$button.'，或者让 AI 修一遍再发。',
            'fix' => '可以点下面的'.$button.'，也可以直接告诉我怎么改。',
            default => '',
        };
    }

    /** @param list<string> $items */
    private static function list(array $items, int $max = 6): string
    {
        $shown = array_slice($items, 0, $max);

        return implode('、', $shown).(count($items) > $max ? ' 等 '.count($items).' 项' : '');
    }
}
