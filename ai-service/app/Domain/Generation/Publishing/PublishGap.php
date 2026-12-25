<?php

namespace App\Domain\Generation\Publishing;

use App\Domain\Generation\ImportRunStatus;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Support\Text;

/**
 * 发布缺口：上一趟发布还差什么、为什么、能不能接着补。
 *
 * 原来写在 GenerationPresenter 里，只有页面用得到；E3 起对话也要按同一份记录回答，挪出来共用，口径不变。
 */
final class PublishGap
{
    /**
     * 系统已经发布了，但还差几张报表。
     *
     * 只有一种情况会这样：套餐的数据工厂额度打满，后面的报表和报表页没建成
     * （见 AiGenImportRun::blockedOnlyByQuota）。这时候系统本身是能用的，所以
     * 界面不该说「发布失败」，而该说清差多少、怎么补 —— 用户升级套餐之后按
     * 同一条运行记录续传一次就补齐了。
     *
     * 没有缺口就返回 null：前端少一个分支，也不会把「没缺」显示成「缺 0 张」。
     *
     * H2（2026-12-20）起也覆盖「带硬错误的部分发布」和「建了应用后中途停下」：
     * kind = soft / retryable / needs_fix / failed，外加 built（已建好）、missing（还差几项）、
     * items（逐条：名字 + 人话原因）、app_id。前端据此摆常驻提示和「继续发布」。
     *
     * @return array<string, mixed>|null
     */
    public static function of(AiGenSession $session): ?array
    {
        if (! $session->isStudio()) {
            return null;
        }

        $run = $session->importRuns()
            ->where('kind', AiGenImportRun::KIND_IMPORT)
            ->orderByDesc('id')
            ->first();

        if ($run === null) {
            return null;
        }

        // 导入之后又同步过：套餐挡下的以最近一次同步为准（每次同步都会把没建的重新试一遍）
        $sync = self::laterSync($session, $run);
        if ($sync !== null) {
            if (self::planItems($sync) !== []) {
                return self::planGap($sync, 'sync') + self::gapDetails($sync);
            }
            if ($run->blockedOnlySoftly() && $run->softReasons() === [AiGenImportRun::PLAN_LIMIT]) {
                return null;
            }
        }

        if ($run->blockedOnlySoftly()) {
            return self::softGap($run) + self::gapDetails($run);
        }

        // H2（2026-12-20）：带硬错误的部分成功、或建了应用之后停下的失败，以前一律
        // 返回 null —— 界面上既没有提示也没有入口，只剩一个像从没发布过的「发布到系统」。
        if ($run->partiallyBuilt()) {
            return self::hardGap($run) + self::gapDetails($run);
        }

        return null;
    }

    private static function laterSync(AiGenSession $session, AiGenImportRun $import): ?AiGenImportRun
    {
        return $session->importRuns()
            ->where('kind', AiGenImportRun::KIND_SYNC)
            ->where('status', ImportRunStatus::Succeeded->value)
            ->where('id', '>', $import->id)
            ->orderByDesc('id')
            ->first();
    }

    /** 最近一次成功的同步里，有没有被套餐挡下、升级后还能再补的 */
    public static function retryableBySync(AiGenSession $session): bool
    {
        return (self::of($session)['via'] ?? '') === 'sync';
    }

    /** @return list<array<string, mixed>> */
    private static function planItems(AiGenImportRun $run): array
    {
        return array_values(array_filter($run->classifiedErrors(), static fn (array $e): bool => ($e['remote_code'] ?? '') === AiGenImportRun::PLAN_LIMIT));
    }

    /**
     * 有几样被套餐挡下没建：逐条写明是哪一样、什么限制、升到哪一档能有。
     *
     * @return array<string, mixed>
     */
    private static function planGap(AiGenImportRun $run, string $via): array
    {
        $shortfall = $run->shortfall();
        $items = self::planItems($run);
        $other = count($run->classifiedErrors()) - count($items);

        return [
            'reason' => 'plan',
            'kind' => 'soft',
            'via' => $via,
            'missing_reports' => (int) ($shortfall['data_flows'] ?? 0),
            'missing_pages' => (int) ($shortfall['pages'] ?? 0),
            'resumable' => $via === 'sync' || $run->status->canResume(),
            'message' => '系统已经可以用了，但有 '.count($items).' 项因为套餐限制没有建：'
                .implode('；', array_map(static fn (array $e): string => Text::rtrim((string) $e['message'], '。'), $items)).'。'
                .($other > 0 ? '另外还有 '.$other.' 项报表没建成，原因见明细。' : '')
                .'升级之后回到这里就能补上，已经建好的不会重复建。',
        ];
    }

    /** @return array<string, mixed> 只差报表（额度 / 空表）的老口径，措辞与键不变 */
    private static function softGap(AiGenImportRun $run): array
    {
        if (self::planItems($run) !== []) {
            return self::planGap($run, 'import');
        }

        $shortfall = $run->shortfall();
        $reports = (int) ($shortfall['data_flows'] ?? 0);
        $pages = (int) ($shortfall['pages'] ?? 0);
        $gap = $reports.' 张报表'.($pages > 0 ? '和 '.$pages.' 个报表页' : '');

        $reasons = $run->softReasons();
        $quota = in_array(AiGenImportRun::QUOTA_EXCEEDED, $reasons, true);
        $empty = in_array(AiGenImportRun::SOURCE_EMPTY, $reasons, true);

        [$reason, $message] = match (true) {
            $quota && $empty => [
                'data_factory_mixed',
                '还差 '.$gap.'：一部分是套餐的数据工厂额度已用完，一部分是报表统计的表单里还没有数据。'
                .'系统其余部分已经可以用了，升级套餐、并在表单里录入几条数据之后，回到这里点「补齐报表」即可。',
            ],
            $empty => [
                'data_flow_source_empty',
                '还差 '.$gap.'：这些报表统计的表单里还没有任何数据，数据工厂发布时推不出输出列。'
                .'系统其余部分已经可以用了，在对应表单里录入几条数据之后，回到这里点「补齐报表」即可。',
            ],
            default => [
                'data_factory_quota',
                '套餐的数据工厂额度已用完，还差 '.$gap
                .'。系统其余部分已经可以用了，升级套餐或删掉几条现有数据流之后，回到这里点「补齐报表」即可。',
            ],
        };

        return [
            'reason' => $reason,
            'kind' => 'soft',
            'missing_reports' => $reports,
            'missing_pages' => $pages,
            'resumable' => $run->status->canResume(),
            'message' => $message,
        ];
    }

    /**
     * 有硬错误的部分发布：说清已建好什么、还差哪几项、为什么，给「继续发布」。
     *
     * 续传按同一条运行记录的 id_map 跳过已建对象（BlueprintImporter 每一步都先查
     * id_map），所以「继续发布」不会建出第二套表单。
     *
     * @return array<string, mixed>
     */
    private static function hardGap(AiGenImportRun $run): array
    {
        $shortfall = $run->shortfall();
        $reports = (int) ($shortfall['data_flows'] ?? 0);
        $pages = (int) ($shortfall['pages'] ?? 0);
        $errors = $run->classifiedErrors();
        $kinds = array_count_values(array_column($errors, 'kind'));
        $needsFix = array_values(array_filter(
            $errors,
            static fn (array $e): bool => $e['kind'] === \App\Publish\ImportFailure::KIND_NEEDS_FIX,
        ));
        $retryable = (int) ($kinds[\App\Publish\ImportFailure::KIND_RETRYABLE] ?? 0);
        $dependent = (int) ($kinds[\App\Publish\ImportFailure::KIND_DEPENDENT] ?? 0);
        $failedRun = $run->status === \App\Domain\Generation\ImportRunStatus::Failed;

        $why = [];
        if ($retryable > 0) {
            $why[] = self::serviceName($errors).'刚才出了临时故障（服务器没响应或报错），不是你的设计有问题';
        }
        if ($dependent > 0) {
            $why[] = '报表页是跟着它们的报表一起没建成的，报表补上它们就跟着补上';
        }
        if ($needsFix !== []) {
            $why[] = '有 '.count($needsFix).' 项被平台退了回来（'.mb_strimwidth(self::plainError($needsFix[0]), 0, 60, '…').'）';
        }
        if (($kinds[\App\Publish\ImportFailure::KIND_NOTICE] ?? 0) > 0) {
            $why[] = '有报表的定时刷新没配上';
        }

        $reason = match (true) {
            $failedRun => 'publish_stopped',
            $needsFix !== [] => 'needs_fix',
            default => 'downstream_unavailable',
        };
        $kind = $failedRun ? 'failed' : ($needsFix === [] ? 'retryable' : 'needs_fix');

        $next = $needsFix === []
            ? '过几分钟点「继续发布」：已经建好的不会重复建，只补还差的这几项。'
            : '可以先在左边对话里让 AI 调整这几项，再点「继续发布」；已经建好的不会重复建。';

        return [
            'reason' => $reason,
            'kind' => $kind,
            'missing_reports' => $reports,
            'missing_pages' => $pages,
            'resumable' => $run->status->canResume(),
            'message' => ($failedRun ? '发布中途停下了。' : '系统已经建好了一部分，还没发布完。')
                .($why !== [] ? '原因：'.implode('；', $why).'。' : '')
                .$next,
        ];
    }

    /**
     * 两种缺口共用的明细：已建好什么、还差哪几项（带名字）、建到了哪个应用。
     *
     * @return array<string, mixed>
     */
    private static function gapDetails(AiGenImportRun $run): array
    {
        $steps = (is_array($run->progress_json) ? $run->progress_json : [])['steps'] ?? [];
        $built = [];
        $missing = [];

        foreach (is_array($steps) ? $steps : [] as $step) {
            if (! is_array($step) || ! isset(self::GAP_UNITS[$step['key'] ?? ''])) {
                continue;
            }
            [$unit, $noun] = self::GAP_UNITS[$step['key']];
            $done = (int) ($step['done'] ?? 0);
            $left = (int) ($step['total'] ?? 0) - $done;

            if ($done > 0 && $step['key'] !== 'app') {
                $built[] = $done.' '.$unit.$noun;
            }
            if ($left > 0) {
                $missing[] = ['step' => (string) $step['key'], 'count' => $left, 'text' => $left.' '.$unit.$noun];
            }
        }

        // 同步没有分步进度，直接数没建的
        if ($missing === []) {
            foreach (array_count_values(array_column(self::planItems($run), 'step')) as $key => $left) {
                [$unit, $noun] = self::GAP_UNITS[$key] ?? ['项', '内容'];
                $missing[] = ['step' => (string) $key, 'count' => $left, 'text' => $left.' '.$unit.$noun];
            }
        }

        $names = self::blueprintNames($run);
        $items = [];

        foreach ($run->classifiedErrors() as $error) {
            $key = (string) ($error['object_key'] ?? '');
            $items[] = [
                'step' => (string) ($error['step'] ?? ''),
                'step_label' => self::GAP_UNITS[$error['step'] ?? ''][1] ?? '对象',
                'name' => $names[$key] ?? self::quotedName((string) ($error['message'] ?? ''))
                    // 打印模板、报表这类记的就是名字本身
                    ?? (preg_match('/\p{Han}/u', $key) === 1 ? $key : ''),
                'kind' => $error['kind'],
                'plan' => ($error['remote_code'] ?? '') === AiGenImportRun::PLAN_LIMIT,
                'reason' => self::plainError($error),
            ];
        }

        return [
            'app_id' => (int) $run->target_system_app_id > 0 ? (int) $run->target_system_app_id : null,
            'run_status' => $run->status->value,
            'built' => $built,
            'missing' => $missing,
            // 套餐挡下的一条都不能少，其余的列到 30 条
            'items' => array_slice($items, 0, max(30, count(self::planItems($run)))),
        ];
    }

    /** 进度步骤 → 量词 + 名词 */
    private const GAP_UNITS = [
        'app' => ['个', '应用'],
        'columns' => ['个', '栏目'],
        'definitions' => ['张', '表单'],
        'prints' => ['份', '打印模板'],
        'flows' => ['条', '流转'],
        'data_flows' => ['张', '报表'],
        'pages' => ['个', '看板/报表页'],
        'doc_rules' => ['条', '单据生成规则'],
    ];

    /** @return array<string, string> 蓝图里对象 key → 名字（栏目、报表、打印模板） */
    private static function blueprintNames(AiGenImportRun $run): array
    {
        $bp = $run->blueprint?->blueprint_json;
        if (! is_array($bp)) {
            return [];
        }
        $names = [];
        foreach (is_array($bp['columns'] ?? null) ? $bp['columns'] : [] as $c) {
            if (is_array($c) && isset($c['key'], $c['name'])) {
                $names[(string) $c['key']] = (string) $c['name'];
            }
        }
        foreach (is_array($bp['data_flows'] ?? null) ? $bp['data_flows'] : [] as $f) {
            if (! is_array($f) || ! isset($f['name'])) {
                continue;
            }
            foreach ([$f['pattern_code'] ?? null, $f['params']['definition']['code'] ?? null] as $code) {
                if (is_string($code) && $code !== '') {
                    $names[$code] = (string) $f['name'];
                }
            }
        }

        return $names;
    }

    private static function quotedName(string $message): ?string
    {
        return preg_match('/「([^」]{1,40})」/u', $message, $m) === 1 ? $m[1] : null;
    }

    /** 哪个服务出的故障：按失败所在步骤说，用户认得「数据工厂」，不认得 502 */
    private static function serviceName(array $errors): string
    {
        $steps = [];
        foreach ($errors as $e) {
            if ($e['kind'] === \App\Publish\ImportFailure::KIND_RETRYABLE) {
                $steps[(string) ($e['step'] ?? '')] = true;
            }
        }

        return match (true) {
            count($steps) === 1 && isset($steps['data_flows']) => '数据工厂服务',
            count($steps) === 1 && isset($steps['prints']) => '打印服务',
            count($steps) === 1 && isset($steps['flows']) => '流转（审批）服务',
            count($steps) === 1 && isset($steps['pages']) => '页面服务',
            default => '平台的后台服务',
        };
    }

    /** 一条失败的人话原因：不把 SQL、英文 500 原样摆给用户 */
    public static function plainError(array $error): string
    {
        $message = trim((string) ($error['message'] ?? ''));
        if (($error['remote_code'] ?? '') === AiGenImportRun::PLAN_LIMIT) {
            return preg_replace('/^.*?没有建：/u', '', $message) ?? $message;
        }

        return match ($error['kind'] ?? \App\Publish\ImportFailure::kindOf($error)) {
            \App\Publish\ImportFailure::KIND_RETRYABLE => '服务临时故障，稍后继续发布即可',
            \App\Publish\ImportFailure::KIND_DEPENDENT => '它的报表还没建成',
            default => preg_match('/SQLSTATE|Exception|Stack trace|\{.*\}/', $message) === 1 || $message === ''
                ? '平台没有接受，原因未说明'
                : mb_strimwidth($message, 0, 120, '…'),
        };
    }
}
