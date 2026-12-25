<?php

namespace App\Publish;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;
use App\Support\Billing\BillingClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 发布时被「套餐」挡下的报表、数据流、单据生成规则：认出来，说清是哪一样、什么限制、升到哪一档能有。
 *
 * 只认下面列出的几个计量项 / 功能。点数不足、没权限、别的付费功能被拒，一律不归这里，照旧当失败处理。
 */
final class PlanLimits
{
    /** 计量项 => [量词, 名称] */
    private const METERS = [
        'max_reports' => ['张', '报表'],
        'max_docgen_rules' => ['条', '单据生成规则'],
        'data_factory_cards' => ['张', '数据工厂报表'],
    ];

    /** 功能 => 名称 */
    private const FEATURES = [
        'f_docgen' => '自动生成单据',
        'f_docgen_custom' => '自己新建单据生成规则',
        'f_data_factory' => '数据工厂报表',
    ];

    private const EDITIONS = ['FREE' => '免费版', 'BASIC' => '基础版', 'PRO' => '专业版', 'FLAGSHIP' => '高阶版'];

    private const NEXT = ['FREE' => 'BASIC', 'BASIC' => 'PRO', 'PRO' => 'FLAGSHIP'];

    /** 挡下它的是不是套餐；是就换成「没建，原因是……」，不是返回 null */
    public static function refusal(ImportFailure $e, string $what, int $companyId): ?ImportFailure
    {
        $meter = (string) ($e->data['meter'] ?? '');
        $feature = (string) ($e->data['feature'] ?? '');
        $to = is_string($e->data['upgrade_to'] ?? null) ? $e->data['upgrade_to'] : '';
        $why = match (true) {
            $e->httpStatus === 402 && $e->remoteCode === 'QUOTA_EXCEEDED' && isset(self::METERS[$meter]) => self::full($companyId, $meter, $e->data['limit'] ?? null, $to),
            $e->httpStatus === 403 && $e->remoteCode === 'FEATURE_NOT_IN_PLAN' && isset(self::FEATURES[$feature]) => self::off($companyId, $feature, $to),
            default => null,
        };

        return $why === null ? null : self::skipped($e->step, $e->objectKey, $what, $why, $e->httpStatus);
    }

    public static function skipped(string $step, string $key, string $what, string $why, int $status = 0): ImportFailure
    {
        return new ImportFailure($step, $key, $what.'没有建：'.$why, $status, ImportFailure::PLAN_LIMIT);
    }

    /** 这家企业现在能不能自己新建单据生成规则；不能返回原因。问不到时放行（同 PlanGate） */
    public static function rulesOff(int $companyId, int $userId = 0): ?string
    {
        try {
            app(BillingClient::class)->feature($companyId, 'f_docgen_custom', $userId);

            return null;
        } catch (\App\Support\Billing\BillingDenied $e) {
            return self::off($companyId, 'f_docgen_custom', (string) ($e->data()['upgrade_to'] ?? ''));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 照现在的套餐，这套设计里哪几样会建不出来。只读权益快照，不问别的服务；问不到就当没有。
     * 顺序和发布时一致，所以「先到的有、后到的没有」对得上。
     *
     * @param  array<string, mixed>  $idMap  已经建好的不算
     * @return list<array{kind: string, name: string, reason: string, maybe?: bool}>
     */
    public static function forecast(Blueprint $bp, int $companyId, array $idMap = []): array
    {
        try {
            return self::predict($bp, $companyId, $idMap);
        } catch (Throwable $e) {
            // 预告只是提前说一声：算不出来就不说，不能让页面打不开、发布不了
            Log::warning('ai.plan_forecast.failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }
    }

    /** @param array<string, mixed> $idMap @return list<array{kind: string, name: string, reason: string, maybe?: bool}> */
    private static function predict(Blueprint $bp, int $companyId, array $idMap): array
    {
        $billing = app(BillingClient::class);
        $snap = $billing->entitlements($companyId);
        if ($snap === null || $billing->limit($companyId, '') === -1.0) {
            return [];
        }

        $names = [];
        foreach ($bp->columns() as $c) {
            $names[(string) ($c['key'] ?? '')] = (string) ($c['name'] ?? '');
        }
        $has = static fn (string $kind, string $key): bool => (is_array($e = $idMap[$kind][$key] ?? null) ? (int) ($e['id'] ?? 0) : (int) $e) > 0;
        $out = [];
        $cut = static function (string $kind, array $items, ?string $why) use (&$out): void {
            foreach ($why === null ? [] : $items as $name) {
                $out[] = ['kind' => $kind, 'name' => $name, 'reason' => $why];
            }
        };
        // 还放得下几样。用量查不到时按「全空着」算，只用来找出「怎么都放不下」的那些；其余的由 $unsure 说「可能不够」
        $left = static function (string $meter) use ($snap): ?int {
            $m = is_array($snap['meters'][$meter] ?? null) ? $snap['meters'][$meter] : [];

            return ! is_numeric($m['limit'] ?? null) || $m['limit'] < 0 || ($m['enforce'] ?? true) === false ? null : max(0, (int) $m['limit'] - (is_numeric($m['used'] ?? null) ? (int) $m['used'] : 0));
        };
        // 已经用了多少查不到：不能当成 0，放得进上限的也只能说「可能不够」
        $unsure = static function (string $kind, array $items, string $meter) use (&$out, $snap, $companyId): void {
            $m = is_array($snap['meters'][$meter] ?? null) ? $snap['meters'][$meter] : [];
            $limit = $m['limit'] ?? null;
            if (! is_numeric($limit) || $limit <= 0 || ($m['enforce'] ?? true) === false || is_numeric($m['used'] ?? null)) {
                return;
            }
            [$unit, $noun] = self::METERS[$meter];
            foreach (array_slice($items, 0, (int) $limit) as $name) {
                $out[] = ['kind' => $kind, 'name' => $name, 'maybe' => true, 'reason' => self::edition($companyId).'最多 '.(int) $limit.' '.$unit.$noun.'，用量暂时查不到，可能不够'];
            }
        };
        $off = static fn (string $f): bool => isset($snap['features'][$f]) && (int) $snap['features'][$f] !== 1;
        $limit = static fn (string $meter): mixed => $snap['meters'][$meter]['limit'] ?? null;
        $to = static fn (string $meter): string => (string) ($snap['meters'][$meter]['upgrade_to'] ?? '');

        // 数据工厂报表
        $flows = [];
        foreach ($bp->dataFlows() as $f) {
            $code = (string) ($f['pattern_code'] ?? '');
            if ($code !== '' && ! $has('data_flows', $code)) {
                $flows[$code] = '「'.($f['name'] ?? $code).'」';
            }
        }
        $free = $off('f_data_factory') ? 0 : $left('data_factory_cards');
        $noFlow = $free === null ? [] : array_slice($flows, $free, null, true);
        $cut('data_flow', array_values($noFlow), $off('f_data_factory') ? self::off($companyId, 'f_data_factory') : self::full($companyId, 'data_factory_cards', $limit('data_factory_cards'), $to('data_factory_cards')));

        if ($noFlow === [] || ! $off('f_data_factory')) {
            $unsure('data_flow', array_values($flows), 'data_factory_cards');
        }

        // 看板、报表页（还没生成时按目录里的栏目数）
        $pages = [];
        $listed = [...$bp->dashboards(), ...$bp->aggregatePages()];
        foreach ($listed as $p) {
            $key = (string) ($p['__columnKey'] ?? '');
            if ($key !== '' && ! $has('pages', $key) && ! isset($noFlow[(string) ($p['pattern_code'] ?? '')])) {
                $pages[] = '「'.(($names[$key] ?? '') ?: ($p['name'] ?? $key)).'」';
            }
        }
        if ($listed === [] && $bp->forms() === []) {
            foreach ($bp->columns() as $c) {
                if (in_array($c['node_type'] ?? '', ['dashboard', 'aggregate'], true) && ! $has('pages', (string) ($c['key'] ?? ''))) {
                    $pages[] = '「'.($c['name'] ?? '').'」';
                }
            }
        }
        $free = $left('max_reports');
        $cut('page', $free === null ? [] : array_slice($pages, $free), self::full($companyId, 'max_reports', $limit('max_reports'), $to('max_reports')));
        $unsure('page', $pages, 'max_reports');

        // 单据生成规则
        $rules = [];
        foreach (DocRules::ready($bp) as $r) {
            if (! $has('doc_rules', (string) ($r['key'] ?? ''))) {
                $rules[] = self::ruleName($bp, $r);
            }
        }
        $free = $off('f_docgen_custom') ? 0 : $left('max_docgen_rules');
        $cut('doc_rule', $free === null ? [] : array_slice($rules, $free), $off('f_docgen_custom') ? self::off($companyId, 'f_docgen_custom') : self::full($companyId, 'max_docgen_rules', $limit('max_docgen_rules'), $to('max_docgen_rules')));
        if (! $off('f_docgen_custom')) {
            $unsure('doc_rule', $rules, 'max_docgen_rules');
        }

        return $out;
    }

    /** @param array<string, mixed> $rule */
    public static function ruleName(Blueprint $bp, array $rule): string
    {
        $form = static fn (string $k): string => (string) ($bp->findColumn((string) ($rule[$k] ?? ''))['name'] ?? '');

        return '「'.((string) ($rule['name'] ?? '') ?: $form('source').' → '.$form('target')).'」';
    }

    /** @param list<array{kind: string, name: string, reason: string}> $items @return list<string> 同一个原因合成一行 */
    public static function lines(array $items): array
    {
        $by = [];
        foreach ($items as $i) {
            $by[$i['reason']][] = (['data_flow' => '报表', 'page' => '看板/报表页', 'doc_rule' => '单据生成规则'][$i['kind']] ?? '').$i['name'];
        }
        $out = [];
        foreach ($by as $why => $names) {
            $out[] = '- '.implode('、', $names).'：'.$why;
        }

        return $out;
    }

    private static function full(int $companyId, string $meter, mixed $limit, string $to = ''): string
    {
        [$unit, $noun] = self::METERS[$meter];

        return self::edition($companyId).(is_numeric($limit) && $limit > 0 ? '最多 '.(int) $limit.' '.$unit.$noun.'，已经用满了' : '没有'.$noun.'的额度').self::upgrade($companyId, $to);
    }

    private static function off(int $companyId, string $feature, string $to = ''): string
    {
        return self::edition($companyId).'不包含「'.self::FEATURES[$feature].'」'.self::upgrade($companyId, $to);
    }

    private static function code(int $companyId): string
    {
        try {
            return strtoupper((string) (app(BillingClient::class)->entitlements($companyId)['edition'] ?? ''));
        } catch (Throwable) {
            return '';
        }
    }

    private static function edition(int $companyId): string
    {
        return self::EDITIONS[self::code($companyId)] ?? '当前套餐';
    }

    private static function upgrade(int $companyId, string $to): string
    {
        $to = self::EDITIONS[strtoupper($to)] ?? self::EDITIONS[self::NEXT[self::code($companyId)] ?? ''] ?? '';

        return $to !== '' ? '，升级到'.$to.'就能补上' : '，升级套餐后能补上';
    }
}
